<?php

namespace Tests;

use App\Contracts\HostResolver;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Fortify\Features;
use Laravel\Passport\Passport;
use Tests\Support\Webhooks\FakeHostResolver;

abstract class TestCase extends BaseTestCase
{
    /**
     * Whether Passport's signing keys have been ensured for this test process.
     */
    private static bool $passportKeysEnsured = false;

    protected function setUp(): void
    {
        parent::setUp();

        // No test looks a real host name up: the outbound address guard gets
        // an empty table, which a test fills with fakeWebhookDns().
        $this->app->instance(HostResolver::class, new FakeHostResolver);

        $this->ensurePassportKeys();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * The MCP server authenticates staff users through the Passport-backed `api`
     * guard, so resolving that guard builds a resource-server CryptKey from
     * storage/oauth-public.key. Those keys are gitignored and generated
     * per-environment, so a fresh checkout (CI or a new clone) has none and every
     * MCP test would throw "Invalid key supplied". Generate them once per test
     * process when absent so the suite is self-contained.
     *
     * Under `--parallel` every worker gets here at once on a fresh checkout, and
     * two of them writing their own pair can leave a private key that does not
     * match the public one. The lock lets one worker write the pair while the
     * others wait, so none reads a key that is still being written. It is
     * taken once per process.
     */
    private function ensurePassportKeys(): void
    {
        if (self::$passportKeysEnsured) {
            return;
        }

        self::$passportKeysEnsured = true;

        $lock = fopen(storage_path('framework/testing/passport-keys.lock'), 'c');
        flock($lock, LOCK_EX);

        try {
            if (! file_exists(Passport::keyPath('oauth-private.key'))) {
                Artisan::call('passport:keys', ['--no-interaction' => true]);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
