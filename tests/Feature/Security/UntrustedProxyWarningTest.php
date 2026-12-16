<?php

use App\Models\User;
use App\Support\Http\CanonicalUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;

/*
|--------------------------------------------------------------------------
| A proxy missing from TRUSTED_PROXIES is named in the log
|--------------------------------------------------------------------------
| Its X-Forwarded-Proto is ignored, so signed links give a 403 with nothing to
| say why. The warning names the address to add. It never trusts it.
*/

beforeEach(function () {
    config(['app.url' => 'https://books.example.com', 'trustedproxy.proxies' => []]);

    Route::get('/__proxy-probe', fn (): array => ['secure' => request()->isSecure()]);

    $this->logger = Mockery::mock(LoggerInterface::class);
});

it('names the untrusted proxy, in the app log and on stderr, once an hour', function () {
    Log::shouldReceive('stack')->twice()->with([config('logging.default'), 'stderr'])->andReturn($this->logger);
    $this->logger->shouldReceive('warning')->twice()
        ->withArgs(fn (string $message): bool => str_contains($message, '172.18.0.1') && str_contains($message, 'TRUSTED_PROXIES'));

    $visit = fn () => $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])
        ->get('/__proxy-probe', ['X-Forwarded-Proto' => 'https'])
        ->assertExactJson(['secure' => false]);

    $visit();
    $visit();

    $this->travel(61)->minutes();
    $visit();
});

it('stays quiet when there is nothing to fix', function (string $appUrl, array $proxies, array $headers) {
    config(['app.url' => $appUrl, 'trustedproxy.proxies' => $proxies]);
    Log::shouldReceive('stack')->never();

    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])->get('/__proxy-probe', $headers)->assertOk();
})->with([
    'the proxy is trusted' => ['https://books.example.com', ['172.16.0.0/12'], ['X-Forwarded-Proto' => 'https']],
    'the proxy is trusted and reports http' => ['https://books.example.com', ['172.16.0.0/12'], ['X-Forwarded-Proto' => 'http']],
    'no proxy' => ['https://books.example.com', [], []],
    'the visitor used http' => ['https://books.example.com', [], ['X-Forwarded-Proto' => 'http']],
    'a plain HTTP install' => ['http://192.168.1.50:8080', [], ['X-Forwarded-Proto' => 'https']],
]);

it('still serves the page when the warning cannot be written', function () {
    Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('cache down'));

    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])
        ->get('/__proxy-probe', ['X-Forwarded-Proto' => 'https'])
        ->assertOk();
});

it('warns about the case it exists for: a verification link that gives a 403 until the proxy is trusted', function () {
    Log::shouldReceive('stack')->once()->andReturn($this->logger);
    $this->logger->shouldReceive('warning')->once();

    $user = User::factory()->unverified()->create();
    $link = CanonicalUrl::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->getKey(),
        'hash' => sha1($user->getEmailForVerification()),
    ]);

    // What the proxy forwards: the original host and path, over plain HTTP.
    $forwarded = str_replace('https://', 'http://', $link);
    $follow = fn () => $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])
        ->get($forwarded, ['X-Forwarded-Proto' => 'https']);

    $follow()->assertForbidden();
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();

    config(['trustedproxy.proxies' => ['172.16.0.0/12']]);

    $follow()->assertRedirect();
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});
