<?php

use App\Contracts\HostResolver;
use App\Exceptions\Http\OutboundUrlRefused;
use App\Services\Webhooks\WebhookDeliveries;
use App\Services\Webhooks\WebhookEventRecorder;
use App\Services\Webhooks\WebhookSender;
use App\Support\Http\DnsHostResolver;
use App\Support\Http\OutboundUrlGuard;
use Tests\Support\Webhooks\FakeHostResolver;

/*
|--------------------------------------------------------------------------
| The outbound address guard
|--------------------------------------------------------------------------
| A webhook endpoint is an address a member typed that the server then calls.
| The guard is what keeps that from reaching the server's own network. Every
| name here resolves from a table (FakeHostResolver); nothing touches DNS.
*/

beforeEach(function () {
    config(['app.url' => 'https://ledger.example.com', 'app.trusted_hosts' => ['books.example.org']]);

    $this->dns = fakeWebhookDns([
        'public.example.net' => ['93.184.216.34'],
        'dual.example.net' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        'internal.example.net' => ['10.1.2.3'],
        'mixed.example.net' => ['93.184.216.34', '10.1.2.3'],
        'loop6.example.net' => ['::1'],
        'mapped.example.net' => ['::ffff:10.0.0.5'],
        'metadata.example.net' => ['169.254.169.254'],
        'self.example.net' => ['203.0.114.10'],
        'selfmapped.example.net' => ['::ffff:203.0.114.10'],
        'azure.example.net' => ['168.63.129.16'],
        'alibaba.example.net' => ['100.100.100.200'],
        'imds6.example.net' => ['fd00:ec2::254'],
        'eks6.example.net' => ['fd00:ec2::23'],
        'localhost' => ['127.0.0.1'],
        'intranet' => ['192.168.1.20'],
        'garbage.example.net' => ['not-an-address'],
    ]);

    // This server's own public address, as its network interface reports it.
    $this->guard = new OutboundUrlGuard(app(HostResolver::class), fn (): array => ['203.0.114.10', 'fe80::1']);
});

function guardRefusal(OutboundUrlGuard $guard, string $url): ?string
{
    try {
        $guard->resolve($url);
    } catch (OutboundUrlRefused $refused) {
        return $refused->reason;
    }

    return null;
}

it('accepts an https address on the public internet and says where to connect', function () {
    $target = $this->guard->resolve('https://public.example.net/hooks/lineledger?x=1');

    expect($target->url)->toBe('https://public.example.net/hooks/lineledger?x=1')
        ->and($target->scheme)->toBe('https')
        ->and($target->host)->toBe('public.example.net')
        ->and($target->port)->toBe(443)
        ->and($target->addresses)->toBe(['93.184.216.34'])
        ->and($target->pinnedOptions()['curl'][CURLOPT_RESOLVE])->toBe(['public.example.net:443:93.184.216.34']);
});

it('pins every checked address under the host exactly as it is called, with IPv6 in brackets and the port from the address', function () {
    $target = $this->guard->resolve('https://DUAL.example.net:8443/hook');

    // curl looks a pinned host up by the host as written in the address it is
    // given, so the two must be the same string.
    expect($target->host)->toBe('dual.example.net')
        ->and($target->url)->toBe('https://dual.example.net:8443/hook')
        ->and(parse_url($target->url, PHP_URL_HOST))->toBe($target->host)
        ->and($target->pinnedOptions()['curl'][CURLOPT_RESOLVE])
        ->toBe(['dual.example.net:8443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]']);
});

it('hands back the address in the one form it is called', function (string $typed, string $called) {
    expect($this->guard->resolve($typed)->url)->toBe($called);
})->with([
    'upper case' => ['HTTPS://PUBLIC.Example.NET/Hook?Token=AbC', 'https://public.example.net/Hook?Token=AbC'],
    'the default port' => ['https://public.example.net:443/hook', 'https://public.example.net/hook'],
    'a port with leading zeros' => ['https://public.example.net:00443/hook', 'https://public.example.net/hook'],
    'an empty port' => ['https://public.example.net:/hook', 'https://public.example.net/hook'],
    'another port' => ['https://public.example.net:8443/hook', 'https://public.example.net:8443/hook'],
    'no path' => ['https://public.example.net', 'https://public.example.net/'],
    'a fragment that looks like a host' => ['https://public.example.net/hook#@127.0.0.1/', 'https://public.example.net/hook'],
    'a query that looks like a host' => ['https://public.example.net/?@127.0.0.1/', 'https://public.example.net/?@127.0.0.1/'],
    'spaces around it' => ['  https://public.example.net/hook  ', 'https://public.example.net/hook'],
    'an IPv6 address' => ['https://[2606:2800:220:1:248:1893:25C8:1946]:8443/hook', 'https://[2606:2800:220:1:248:1893:25c8:1946]:8443/hook'],
]);

it('refuses a host written with a dot at the end, which curl would look up for itself', function (string $url) {
    // curl keeps the pinned addresses under the host exactly as written. A
    // name pinned as "example.net" and called as "example.net." misses the
    // pin, and curl then resolves it again, to wherever DNS says by then.
    expect(guardRefusal($this->guard, $url))->toBe(OutboundUrlGuard::REASON_MALFORMED);
})->with([
    'https://public.example.net./hook',
    'https://public.example.net../hook',
    'https://PUBLIC.example.net.:8443/hook',
    'https://localhost./hook',
    'https://foo.localhost./hook',
    'https://127.0.0.1./hook',
    'https://ledger.example.com./hook',
]);

it('adds a check of the address curl really connected to, as the last line of defence', function () {
    $target = $this->guard->resolve('https://dual.example.net/hook');
    $check = $target->pinnedOptions()['curl'][CURLOPT_PREREQFUNCTION];

    expect($check(null, '93.184.216.34'))->toBe(CURL_PREREQFUNC_OK)
        // However the address is written.
        ->and($check(null, '2606:2800:0220:0001:0248:1893:25c8:1946'))->toBe(CURL_PREREQFUNC_OK)
        ->and($check(null, '127.0.0.1'))->toBe(CURL_PREREQFUNC_ABORT)
        ->and($check(null, '::1'))->toBe(CURL_PREREQFUNC_ABORT)
        ->and($check(null, '169.254.169.254'))->toBe(CURL_PREREQFUNC_ABORT)
        ->and($check(null, 'not an address'))->toBe(CURL_PREREQFUNC_ABORT);
});

it('gives an IP address no name to pin, only the connection check', function () {
    $options = $this->guard->resolve('https://[2606:2800:220:1:248:1893:25c8:1946]/hook')->pinnedOptions()['curl'];

    expect($options)->not->toHaveKey(CURLOPT_RESOLVE)
        ->and($options)->toHaveKey(CURLOPT_PREREQFUNCTION)
        ->and($options[CURLOPT_PREREQFUNCTION](null, '2606:2800:220:1:248:1893:25c8:1946'))->toBe(CURL_PREREQFUNC_OK);
});

it('accepts a public address', function (string $url) {
    expect(guardRefusal($this->guard, $url))->toBeNull();
})->with([
    'a name' => 'https://public.example.net/hook',
    'a name with IPv4 and IPv6' => 'https://dual.example.net/hook',
    'a public IPv4 literal' => 'https://93.184.216.34/hook',
    'a public IPv6 literal' => 'https://[2606:2800:220:1:248:1893:25c8:1946]/hook',
    'a public IPv4 carried in IPv6' => 'https://[::ffff:93.184.216.34]/hook',
    'a public IPv4 behind NAT64' => 'https://[64:ff9b::5db8:d822]/hook',
    'just outside 172.16/12' => 'https://172.32.0.1/hook',
    'just outside 100.64/10' => 'https://100.128.0.1/hook',
]);

it('refuses an address that is not the public internet', function (string $url, string $reason = OutboundUrlGuard::REASON_BLOCKED) {
    expect(guardRefusal($this->guard, $url))->toBe($reason);
})->with([
    // IPv4 literals
    'loopback' => ['https://127.0.0.1/hook'],
    'loopback, elsewhere in 127/8' => ['https://127.8.9.10/hook'],
    'private 10/8' => ['https://10.0.0.1/hook'],
    'private 172.16/12' => ['https://172.16.5.4/hook'],
    'private 172.31' => ['https://172.31.255.255/hook'],
    'private 192.168/16' => ['https://192.168.1.1:8443/hook'],
    'link-local' => ['https://169.254.10.10/hook'],
    'the cloud metadata address' => ['https://169.254.169.254/latest/meta-data/'],
    'carrier-grade NAT' => ['https://100.64.0.1/hook'],
    'carrier-grade NAT, top of the range' => ['https://100.127.255.255/hook'],
    'unspecified' => ['https://0.0.0.0/hook'],
    'this network' => ['https://0.1.2.3/hook'],
    'multicast' => ['https://224.0.0.1/hook'],
    'broadcast' => ['https://255.255.255.255/hook'],
    'reserved 240/4' => ['https://240.0.0.1/hook'],
    'documentation range' => ['https://192.0.2.10/hook'],
    'benchmarking range' => ['https://198.18.0.1/hook'],
    // IPv6 literals
    'IPv6 loopback' => ['https://[::1]/hook'],
    'IPv6 unspecified' => ['https://[::]/hook'],
    'IPv6 unique local' => ['https://[fd12:3456:789a::1]/hook'],
    'IPv6 link-local' => ['https://[fe80::1]/hook'],
    'IPv6 multicast' => ['https://[ff02::1]/hook'],
    'IPv6 documentation' => ['https://[2001:db8::1]/hook'],
    'IPv6 6to4' => ['https://[2002:7f00:1::1]/hook'],
    'IPv6 Teredo' => ['https://[2001:0:4136:e378:8000:63bf:3fff:fdd2]/hook'],
    'IPv6 site-local' => ['https://[fec0::1]/hook'],
    'IPv6 outside global unicast' => ['https://[4000::1]/hook'],
    // IPv4 carried inside IPv6
    'IPv4-mapped loopback' => ['https://[::ffff:127.0.0.1]/hook'],
    'IPv4-mapped private, in hex' => ['https://[::ffff:a00:1]/hook'],
    'IPv4-mapped metadata' => ['https://[::ffff:169.254.169.254]/hook'],
    'IPv4-compatible loopback' => ['https://[::127.0.0.1]/hook'],
    'NAT64 to a private address' => ['https://[64:ff9b::a00:1]/hook'],
    // names
    'localhost' => ['https://localhost/hook'],
    'a subdomain of localhost' => ['https://app.localhost/hook'],
    'a name with no dot' => ['https://intranet/hook'],
    'a name that resolves to a private address' => ['https://internal.example.net/hook'],
    'a name with one private address among public ones' => ['https://mixed.example.net/hook'],
    'a name that resolves to IPv6 loopback' => ['https://loop6.example.net/hook'],
    'a name that resolves to a mapped private address' => ['https://mapped.example.net/hook'],
    'a name that resolves to the metadata address' => ['https://metadata.example.net/hook'],
    'a name that resolves to this server\'s own public address' => ['https://self.example.net/hook'],
    'this server\'s own public address' => ['https://203.0.114.10/hook'],
    'this server\'s own address carried in IPv6' => ['https://[::ffff:203.0.114.10]/hook'],
    'this server\'s own address carried in IPv6, in hex' => ['https://[::ffff:cb00:720a]/hook'],
    'this server\'s own address behind NAT64' => ['https://[64:ff9b::cb00:720a]/hook'],
    'a name that resolves to this server\'s own address carried in IPv6' => ['https://selfmapped.example.net/hook'],
    // cloud metadata services that sit outside link-local space
    'the Azure platform address, which is in public space' => ['https://168.63.129.16/hook'],
    'a name that resolves to the Azure platform address' => ['https://azure.example.net/hook'],
    'the Azure platform address carried in IPv6' => ['https://[::ffff:168.63.129.16]/hook'],
    'the Alibaba metadata address' => ['https://100.100.100.200/latest/meta-data/'],
    'the AWS metadata address over IPv6' => ['https://[fd00:ec2::254]/latest/meta-data/'],
    'the Google metadata address over IPv6' => ['https://[fd20:ce::254]/computeMetadata/v1/'],
    'the AWS EKS credentials address over IPv6' => ['https://[fd00:ec2::23]/v1/credentials'],
    'the Oracle metadata address over IPv6' => ['https://[fd00:c1::a9fe:a9fe]/opc/v2/instance/'],
    'the Scaleway metadata address over IPv6' => ['https://[fd00:42::42]/conf'],
    'the Oracle metadata address' => ['https://192.0.0.192/opc/v2/'],
    'the AWS container credentials address' => ['https://169.254.170.2/v2/credentials'],
    'a name that does not resolve' => ['https://nowhere.example.net/hook', OutboundUrlGuard::REASON_UNRESOLVED],
    'a name whose answer is not an address' => ['https://garbage.example.net/hook', OutboundUrlGuard::REASON_UNRESOLVED],
    // numbers dressed up as names, which some resolvers read as IPv4
    'a decimal IPv4' => ['https://2130706433/hook', OutboundUrlGuard::REASON_MALFORMED],
    'a short IPv4' => ['https://127.1/hook', OutboundUrlGuard::REASON_MALFORMED],
    'a hexadecimal IPv4' => ['https://0x7f.0.0.1/hook', OutboundUrlGuard::REASON_MALFORMED],
    'an IPv4 with leading zeros' => ['https://127.000.000.001/hook', OutboundUrlGuard::REASON_MALFORMED],
    'port zero' => ['https://public.example.net:0/hook', OutboundUrlGuard::REASON_MALFORMED],
    'a port that is not a number' => ['https://public.example.net:0x1bb/hook', OutboundUrlGuard::REASON_MALFORMED],
    'a port past the last one' => ['https://public.example.net:65536/hook', OutboundUrlGuard::REASON_MALFORMED],
    'an octal IPv4' => ['https://0177.0.0.01/hook', OutboundUrlGuard::REASON_MALFORMED],
    // the shape of the address
    'http' => ['http://public.example.net/hook', OutboundUrlGuard::REASON_SCHEME],
    'another scheme' => ['ftp://public.example.net/hook', OutboundUrlGuard::REASON_SCHEME],
    'gopher' => ['gopher://public.example.net:70/_x', OutboundUrlGuard::REASON_SCHEME],
    'no scheme' => ['public.example.net/hook', OutboundUrlGuard::REASON_MALFORMED],
    'nothing' => ['', OutboundUrlGuard::REASON_MALFORMED],
    'a space in it' => ['https://public.example.net/ho ok', OutboundUrlGuard::REASON_MALFORMED],
    'a line break in it' => ["https://public.example.net/hook\r\nHost: 127.0.0.1", OutboundUrlGuard::REASON_MALFORMED],
    'a backslash in it' => ['https://public.example.net\\@127.0.0.1/hook', OutboundUrlGuard::REASON_MALFORMED],
    'an underscore in the host' => ['https://bad_host.example.net/hook', OutboundUrlGuard::REASON_MALFORMED],
    'an IPv6 zone' => ['https://[fe80::1%25eth0]/hook', OutboundUrlGuard::REASON_MALFORMED],
    'a user name and password' => ['https://user:secret@public.example.net/hook', OutboundUrlGuard::REASON_CREDENTIALS],
    'a user name' => ['https://user@public.example.net/hook', OutboundUrlGuard::REASON_CREDENTIALS],
    'credentials hiding the real host' => ['https://public.example.net@127.0.0.1/hook', OutboundUrlGuard::REASON_CREDENTIALS],
    // this installation itself
    'the site\'s own host' => ['https://ledger.example.com/api/v1/invoices', OutboundUrlGuard::REASON_OWN_HOST],
    'the site\'s own host on another port' => ['https://LEDGER.example.com:8443/hook', OutboundUrlGuard::REASON_OWN_HOST],
    'another host the site answers on' => ['https://books.example.org/hook', OutboundUrlGuard::REASON_OWN_HOST],
]);

it('refuses an address longer than 2,048 characters', function () {
    expect(guardRefusal($this->guard, 'https://public.example.net/'.str_repeat('a', 2048)))->toBe(OutboundUrlGuard::REASON_MALFORMED);
});

it('accepts http only when the installation allows it', function () {
    config(['webhooks.allow_http' => true]);

    $target = $this->guard->resolve('http://public.example.net/hook');

    expect($target->port)->toBe(80)
        // http being allowed opens nothing else.
        ->and(guardRefusal($this->guard, 'http://127.0.0.1/hook'))->toBe(OutboundUrlGuard::REASON_BLOCKED)
        ->and(guardRefusal($this->guard, 'ftp://public.example.net/hook'))->toBe(OutboundUrlGuard::REASON_SCHEME);
});

it('lets private, loopback, carrier-grade NAT and its own addresses through when the operator allows private addresses', function (string $url) {
    expect(guardRefusal($this->guard, $url))->toBe(OutboundUrlGuard::REASON_BLOCKED);

    config(['webhooks.allow_private_addresses' => true]);

    expect(guardRefusal($this->guard, $url))->toBeNull();
})->with([
    'https://127.0.0.1:8146/hook',
    'https://10.0.0.1/hook',
    'https://192.168.1.1/hook',
    'https://100.64.0.1/hook',
    'https://[::1]/hook',
    'https://[fd12:3456:789a::1]/hook',
    'https://[::ffff:10.0.0.5]/hook',
    'https://localhost/hook',
    'https://intranet/hook',
    'https://internal.example.net/hook',
    'https://203.0.114.10/hook',
    'https://[::ffff:203.0.114.10]/hook',
    'https://selfmapped.example.net/hook',
]);

it('still refuses link-local, metadata, multicast, reserved and its own host when private addresses are allowed', function (string $url, string $reason = OutboundUrlGuard::REASON_BLOCKED) {
    config(['webhooks.allow_private_addresses' => true, 'webhooks.allow_http' => true]);

    expect(guardRefusal($this->guard, $url))->toBe($reason);
})->with([
    ['http://169.254.169.254/latest/meta-data/'],
    ['https://metadata.example.net/hook'],
    ['https://[fe80::1]/hook'],
    ['https://[::ffff:169.254.169.254]/hook'],
    ['https://0.0.0.0/hook'],
    ['https://224.0.0.1/hook'],
    ['https://240.0.0.1/hook'],
    ['https://[ff02::1]/hook'],
    ['https://[2001:db8::1]/hook'],
    ['https://ledger.example.com/hook', OutboundUrlGuard::REASON_OWN_HOST],
    ['https://user:pw@10.0.0.1/hook', OutboundUrlGuard::REASON_CREDENTIALS],
    ['https://localhost./hook', OutboundUrlGuard::REASON_MALFORMED],
    // The metadata services, wherever their addresses sit: two of these are in
    // ranges the switch opens, and one is in public space.
    ['http://100.100.100.200/latest/meta-data/'],
    ['https://alibaba.example.net/hook'],
    ['https://[fd00:ec2::254]/latest/meta-data/'],
    ['https://imds6.example.net/hook'],
    ['https://[fd20:ce::254]/computeMetadata/v1/'],
    ['http://[fd00:ec2::23]/v1/credentials'],
    ['http://[fd00:c1::a9fe:a9fe]/opc/v2/instance/'],
    ['http://[fd00:42::42]/user_data'],
    ['https://eks6.example.net/hook'],
    ['http://168.63.129.16/machine'],
    ['https://azure.example.net/hook'],
    ['https://[::ffff:100.100.100.200]/hook'],
    ['https://192.0.0.192/opc/v2/'],
    ['http://169.254.170.2/v2/credentials'],
]);

it('never looks a name up when the address is refused on sight', function () {
    foreach (['http://public.example.net/', 'https://user:pw@public.example.net/', 'https://ledger.example.com/', 'https://localhost/', 'https://10.0.0.1/', 'https://public.example.net./'] as $url) {
        guardRefusal($this->guard, $url);
    }

    expect($this->dns->lookups)->toBe([]);
});

it('says why in words a person can act on', function (string $url, string $message) {
    expect(fn () => $this->guard->resolve($url))->toThrow(OutboundUrlRefused::class, $message);
})->with([
    ['http://public.example.net/hook', 'The address must start with https://.'],
    ['https://10.0.0.1/hook', 'Webhooks can\'t be sent to 10.0.0.1. Enter an address that can be reached on the public internet.'],
    ['https://user:pw@public.example.net/hook', 'Leave the user name and password out of the address.'],
    ['https://ledger.example.com/hook', 'That is this site\'s own address. Enter the address of the system that should receive the events.'],
    ['not a url', 'Enter a full web address, such as https://example.com/webhooks.'],
    ['https://public.example.net./hook', 'Enter a full web address, such as https://example.com/webhooks.'],
]);

it('says the same thing for a name that is not there and a name on the server\'s own network', function () {
    $message = fn (string $host): string => rescue(fn () => $this->guard->resolve("https://{$host}/hook"), fn (OutboundUrlRefused $refused) => $refused->getMessage(), report: false);

    // Otherwise whoever may save an endpoint could map the names that exist inside.
    expect(str_replace('internal.example.net', 'HOST', $message('internal.example.net')))
        ->toBe(str_replace('nowhere.example.net', 'HOST', $message('nowhere.example.net')))
        ->toBe('Webhooks can\'t be sent to HOST. Enter an address that can be reached on the public internet.');
});

it('is given a table of names inside tests', function () {
    expect(app(HostResolver::class))->toBeInstanceOf(FakeHostResolver::class);
});

it('is wired to the real resolver in production, and the container can build everything that sends', function () {
    // Tests\TestCase swaps the resolver for a table; take that away and this is
    // the container a deployment runs. Nothing is looked up here.
    app()->forgetInstance(HostResolver::class);

    expect(app(HostResolver::class))->toBeInstanceOf(DnsHostResolver::class)
        ->and(app(OutboundUrlGuard::class))->toBeInstanceOf(OutboundUrlGuard::class)
        ->and(app(WebhookSender::class))->toBeInstanceOf(WebhookSender::class)
        ->and(app(WebhookDeliveries::class))->toBeInstanceOf(WebhookDeliveries::class)
        ->and(app(WebhookEventRecorder::class))->toBeInstanceOf(WebhookEventRecorder::class)
        // The guard the container builds refuses on sight without resolving anything.
        ->and(guardRefusal(app(OutboundUrlGuard::class), 'https://127.0.0.1/hook'))->toBe(OutboundUrlGuard::REASON_BLOCKED)
        ->and(guardRefusal(app(OutboundUrlGuard::class), 'https://169.254.169.254/hook'))->toBe(OutboundUrlGuard::REASON_BLOCKED);
});
