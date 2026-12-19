<?php

namespace App\Support\Http;

use App\Contracts\HostResolver;
use App\Exceptions\Http\OutboundUrlRefused;
use Closure;

/**
 * Decides whether the app may call an address a member typed, and at which IP
 * addresses. A webhook endpoint is the first such address in the app, so this
 * is what stands between a member and the server's own network (server-side
 * request forgery): the metadata service of a cloud host, a database port on
 * localhost, an admin page on the office LAN.
 *
 * The same check runs when the address is saved and again each time it is
 * called. The caller calls {@see OutboundTarget::$url}, the address rebuilt
 * here in the one form this class and curl read the same way, and connects
 * only to the addresses returned ({@see OutboundTarget::pinnedOptions()}), so
 * a name can't be pointed somewhere else after it was checked.
 *
 * Refused, in order:
 *  - anything but https:// (http:// too when webhooks.allow_http is on);
 *  - an address with a user name or password in it;
 *  - a host written with a dot at the end, or a port of zero: forms curl and
 *    this class could read differently;
 *  - this installation's own host (APP_URL and TRUSTED_HOSTS), on any port;
 *  - `localhost`, names without a dot, and names that are numbers in disguise;
 *  - a name that doesn't resolve;
 *  - a host any of whose addresses is loopback, private, carrier-grade NAT,
 *    link-local, unspecified, multicast or reserved, in IPv4, IPv6 or IPv4
 *    carried inside IPv6, is a cloud metadata service, or is one of this
 *    server's own addresses.
 *
 * webhooks.allow_private_addresses lets loopback, private, carrier-grade NAT
 * and the server's own addresses through, for an install on a private network.
 * Link-local, the metadata services, multicast and reserved never pass.
 *
 * A name that doesn't resolve and one that resolves somewhere it may not go
 * get the same message, so the answer doesn't say which names exist on the
 * server's network.
 */
final class OutboundUrlGuard
{
    public const string REASON_MALFORMED = 'malformed';

    public const string REASON_SCHEME = 'scheme';

    public const string REASON_CREDENTIALS = 'credentials';

    public const string REASON_OWN_HOST = 'own-host';

    public const string REASON_UNRESOLVED = 'unresolved';

    public const string REASON_BLOCKED = 'blocked';

    private const int MAX_LENGTH = 2048;

    /** The kinds of address webhooks.allow_private_addresses lets through. */
    private const array OVERRIDABLE = ['loopback', 'private', 'shared', 'local'];

    /**
     * Where cloud hosts serve instance metadata and credentials. Never called,
     * whatever the switches say: several sit in ranges the private-address
     * switch opens (Alibaba's in carrier-grade NAT, every IPv6 one in
     * unique-local space), and Azure's is in public space.
     *
     * @var list<string>
     */
    private const array METADATA_ADDRESSES = [
        '169.254.169.254',  // AWS, Azure, Google, DigitalOcean, OpenStack and most others
        '169.254.170.2',    // AWS ECS task credentials
        '100.100.100.200',  // Alibaba Cloud
        '168.63.129.16',    // Azure platform (wire server)
        '192.0.0.192',      // Oracle Cloud
        'fd00:ec2::254',    // AWS over IPv6
        'fd20:ce::254',     // Google Cloud over IPv6

        // AWS EKS Pod Identity credentials (169.254.170.23 over IPv4)
        // https://docs.aws.amazon.com/eks/latest/userguide/pod-identities.html#pod-id-considerations
        'fd00:ec2::23',
        // Oracle Cloud, from a server with only IPv6
        // https://docs.oracle.com/en-us/iaas/Content/Compute/Tasks/gettingmetadata.htm
        'fd00:c1::a9fe:a9fe',
        // Scaleway (169.254.42.42 over IPv4)
        // https://www.scaleway.com/en/docs/instances/how-to/use-cloud-init/
        'fd00:42::42',
    ];

    /**
     * IPv4 ranges that are not the public internet (RFC 6890), by kind.
     *
     * @var array<string, string>
     */
    private const array IPV4_RANGES = [
        '0.0.0.0/8' => 'unspecified',
        '10.0.0.0/8' => 'private',
        '100.64.0.0/10' => 'shared',
        '127.0.0.0/8' => 'loopback',
        '169.254.0.0/16' => 'link-local',
        '172.16.0.0/12' => 'private',
        '192.0.0.0/24' => 'reserved',
        '192.0.2.0/24' => 'reserved',
        '192.88.99.0/24' => 'reserved',
        '192.168.0.0/16' => 'private',
        '198.18.0.0/15' => 'reserved',
        '198.51.100.0/24' => 'reserved',
        '203.0.113.0/24' => 'reserved',
        '224.0.0.0/4' => 'multicast',
        '240.0.0.0/4' => 'reserved',
    ];

    /**
     * IPv6 ranges that are not the public internet, by kind. Anything outside
     * global unicast (2000::/3) that isn't listed is reserved as well.
     *
     * @var array<string, string>
     */
    private const array IPV6_RANGES = [
        '::/128' => 'unspecified',
        '::1/128' => 'loopback',
        '2001::/23' => 'reserved',
        '2001:db8::/32' => 'reserved',
        '2002::/16' => 'reserved',
        '3fff::/20' => 'reserved',
        'fc00::/7' => 'private',
        'fe80::/10' => 'link-local',
        'ff00::/8' => 'multicast',
    ];

    /** @var list<string>|null this server's own addresses, in binary form */
    private ?array $localAddresses = null;

    /**
     * @param  (Closure(): list<string>)|null  $localAddressSource  this server's own IP addresses; the network interfaces when null
     */
    public function __construct(
        private readonly HostResolver $resolver,
        private readonly ?Closure $localAddressSource = null,
    ) {}

    /**
     * Check the address and say where to connect.
     *
     * @throws OutboundUrlRefused
     */
    public function resolve(string $url): OutboundTarget
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw $this->malformed();
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($parts === false || $scheme === '' || $host === '') {
            throw $this->malformed();
        }

        if ($scheme !== 'https' && ! ($scheme === 'http' && $this->allowsHttp())) {
            throw new OutboundUrlRefused(self::REASON_SCHEME, __('The address must start with https://.'));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new OutboundUrlRefused(self::REASON_CREDENTIALS, __('Leave the user name and password out of the address.'));
        }

        $host = self::normaliseHost($host) ?? throw $this->malformed();
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = (int) ($parts['port'] ?? $defaultPort);

        // parse_url() has already refused a port past 65535; zero is what it
        // makes of a port that isn't a number.
        if ($port < 1) {
            throw $this->malformed();
        }

        if (in_array($host, TrustedHosts::hosts(), true)) {
            throw new OutboundUrlRefused(self::REASON_OWN_HOST, __('That is this site\'s own address. Enter the address of the system that should receive the events.'));
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->lookUp($host);

        foreach ($addresses as $address) {
            $kind = $this->kindOf($address);

            if ($kind !== null && ! ($this->allowsPrivate() && in_array($kind, self::OVERRIDABLE, true))) {
                throw $this->blocked($host);
            }
        }

        // The address as it is called: rebuilt from the parts that were checked,
        // so there is one reading of it and nothing left over (upper case, a
        // leading zero in the port, a fragment) for curl to take another way.
        $canonical = $scheme.'://'
            .(str_contains($host, ':') ? "[{$host}]" : $host)
            .($port === $defaultPort ? '' : ':'.$port)
            .($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');

        return new OutboundTarget($canonical, $scheme, $host, $port, $addresses);
    }

    /**
     * What kind of non-public address this is ('metadata', 'loopback',
     * 'private', 'shared', 'link-local', 'unspecified', 'multicast',
     * 'reserved', or 'local' for one of this server's own), or null for a
     * public one. An IPv4 address carried inside IPv6 is judged as the IPv4
     * address it reaches.
     */
    public function kindOf(string $address): ?string
    {
        $binary = @inet_pton($address);

        if ($binary === false) {
            return 'reserved';
        }

        $carried = strlen($binary) === 16 ? self::carriedV4($binary) : null;

        foreach (array_filter([$binary, $carried]) as $form) {
            if (in_array($form, self::metadataAddresses(), true)) {
                return 'metadata';
            }
        }

        $kind = strlen($binary) === 4 ? self::kindOfV4($binary) : self::kindOfV6($binary);

        if ($kind !== null) {
            return $kind;
        }

        foreach (array_filter([$binary, $carried]) as $form) {
            if (in_array($form, $this->localAddresses(), true)) {
                return 'local';
            }
        }

        return null;
    }

    /**
     * The addresses a name resolves to, once the name itself has passed.
     *
     * @return list<string>
     */
    private function lookUp(string $host): array
    {
        // "localhost" and its subdomains are loopback by definition, and a name
        // without a dot can only be found on the server's own network.
        $internalName = $host === 'localhost' || str_ends_with($host, '.localhost') || ! str_contains($host, '.');

        if ($internalName && ! $this->allowsPrivate()) {
            throw $this->blocked($host);
        }

        $addresses = array_values(array_filter(
            $this->resolver->resolve($host),
            fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false,
        ));

        if ($addresses === []) {
            throw $this->notCallable(self::REASON_UNRESOLVED, $host);
        }

        return $addresses;
    }

    /**
     * The host as it will be compared and resolved: an IP address without its
     * brackets, or a plain DNS name. Null when it is neither. A name whose last
     * label is a number ("2130706433", "127.1", "0x7f.0.0.1") is an IPv4 address
     * in a form some resolvers accept, and never a real name.
     *
     * A host ending in a dot ("example.com.") is refused rather than tidied:
     * curl looks its pinned addresses up by the host exactly as written, so a
     * name pinned without the dot and called with it is resolved again by curl
     * itself, to wherever its DNS then says.
     */
    private static function normaliseHost(string $host): ?string
    {
        if (str_starts_with($host, '[')) {
            $address = substr($host, 1, -1);

            return str_ends_with($host, ']') && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? $address : null;
        }

        if (str_ends_with($host, '.')) {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }

        if (strlen($host) > 253 || preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host) !== 1) {
            return null;
        }

        $lastLabel = substr($host, (int) strrpos('.'.$host, '.'));

        return preg_match('/^(\d+|0x[0-9a-f]*)$/', $lastLabel) === 1 ? null : $host;
    }

    private static function kindOfV4(string $binary): ?string
    {
        foreach (self::IPV4_RANGES as $range => $kind) {
            if (self::inRange($binary, $range)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * The IPv4 address an IPv6 address carries and reaches: ::ffff:a.b.c.d
     * (IPv4-mapped) and 64:ff9b::a.b.c.d (NAT64). Null for any other.
     */
    private static function carriedV4(string $binary): ?string
    {
        return self::inRange($binary, '::ffff:0:0/96') || self::inRange($binary, '64:ff9b::/96')
            ? substr($binary, 12)
            : null;
    }

    private static function kindOfV6(string $binary): ?string
    {
        $carried = self::carriedV4($binary);

        if ($carried !== null) {
            return self::kindOfV4($carried);
        }

        foreach (self::IPV6_RANGES as $range => $kind) {
            if (self::inRange($binary, $range)) {
                return $kind;
            }
        }

        return self::inRange($binary, '2000::/3') ? null : 'reserved';
    }

    /**
     * Whether a binary address falls inside a CIDR range of the same family.
     */
    private static function inRange(string $binary, string $range): bool
    {
        [$network, $bits] = explode('/', $range);
        $network = (string) inet_pton($network);
        $bits = (int) $bits;

        if (strlen($network) !== strlen($binary)) {
            return false;
        }

        $bytes = intdiv($bits, 8);

        if (strncmp($binary, $network, $bytes) !== 0) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = 0xFF << (8 - $rest) & 0xFF;

        return (ord($binary[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /**
     * @return list<string> the metadata addresses, in binary form
     */
    private static function metadataAddresses(): array
    {
        static $binary = null;

        return $binary ??= array_map(fn (string $address): string => (string) inet_pton($address), self::METADATA_ADDRESSES);
    }

    /**
     * This server's own addresses, in binary form: a name that resolves to one
     * of them reaches whatever listens on this machine, public address or not.
     *
     * @return list<string>
     */
    private function localAddresses(): array
    {
        if ($this->localAddresses !== null) {
            return $this->localAddresses;
        }

        $addresses = [];

        if ($this->localAddressSource !== null) {
            $addresses = ($this->localAddressSource)();
        } elseif (function_exists('net_get_interfaces')) {
            foreach (@net_get_interfaces() ?: [] as $interface) {
                foreach ($interface['unicast'] ?? [] as $unicast) {
                    $addresses[] = $unicast['address'] ?? null;
                }
            }
        }

        $binary = [];

        foreach ($addresses as $address) {
            $packed = is_string($address) ? @inet_pton($address) : false;

            if ($packed !== false) {
                $binary[] = $packed;
            }
        }

        return $this->localAddresses = $binary;
    }

    private function allowsHttp(): bool
    {
        return (bool) config('webhooks.allow_http', false);
    }

    private function allowsPrivate(): bool
    {
        return (bool) config('webhooks.allow_private_addresses', false);
    }

    private function malformed(): OutboundUrlRefused
    {
        return new OutboundUrlRefused(self::REASON_MALFORMED, __('Enter a full web address, such as https://example.com/webhooks.'));
    }

    private function blocked(string $host): OutboundUrlRefused
    {
        return $this->notCallable(self::REASON_BLOCKED, $host);
    }

    /**
     * One message whether the host doesn't resolve or resolves somewhere it
     * may not go: telling them apart would tell whoever can save an endpoint
     * which names exist on the server's own network.
     */
    private function notCallable(string $reason, string $host): OutboundUrlRefused
    {
        return new OutboundUrlRefused($reason, __('Webhooks can\'t be sent to :host. Enter an address that can be reached on the public internet.', ['host' => $host]));
    }
}
