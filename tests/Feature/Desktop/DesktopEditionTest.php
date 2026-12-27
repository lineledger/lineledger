<?php

use App\Http\Controllers\Desktop\PasswordRecoveryController;
use App\Models\Company;
use App\Models\User;
use App\Providers\NativeAppServiceProvider;
use App\Support\Desktop\DatabaseCopy;
use App\Support\Desktop\DesktopSessions;
use App\Support\Desktop\RecoveryCodes;
use App\Support\Desktop\UpdateState;
use App\Support\MailSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Native\Desktop\Events\AutoUpdater;

/*
| The desktop edition decides its routes and sign-in features while it boots,
| so these run on an application booted as one. Its database is always SQLite.
*/

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The desktop edition runs on SQLite only.');
    }

    $_ENV['LINELEDGER_DESKTOP'] = $_SERVER['LINELEDGER_DESKTOP'] = 'true';
    $this->refreshApplication();
    Artisan::call('migrate:fresh');

    $this->folder = sys_get_temp_dir().'/lineledger-desktop-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->folder);

    $this->owner = User::factory()->create(['email' => 'owner@example.com', 'site_admin' => true, 'email_verified_at' => now()]);
    $this->company = Company::factory()->create();
    actAsCompanyOwner($this->company, $this->owner);
    auth()->logout();

    // The app as a new version finds it: its data folder set, and a migration the books don't have.
    $this->newVersion = function (string $body = ''): void {
        $_ENV['NATIVEPHP_USER_DATA_PATH'] = $_SERVER['NATIVEPHP_USER_DATA_PATH'] = $this->folder;
        DB::statement('VACUUM INTO ?', ["{$this->folder}/books.sqlite"]);
        $this->refreshApplication();
        config(['database.connections.sqlite.database' => "{$this->folder}/books.sqlite", 'nativephp-internal.api_url' => 'http://native.test/api/']);
        DB::purge('sqlite');

        File::ensureDirectoryExists("{$this->folder}/migrations");
        File::put("{$this->folder}/migrations/2099_01_01_000000_new_version.php", '<?php return new class extends Illuminate\Database\Migrations\Migration { public function up(): void { Illuminate\Support\Facades\DB::table("users")->update(["name" => "Upgraded"]); '.$body.' } };');
        app('migrator')->path("{$this->folder}/migrations");
    };
});

afterEach(function () {
    unset($_ENV['LINELEDGER_DESKTOP'], $_SERVER['LINELEDGER_DESKTOP'], $_ENV['NATIVEPHP_USER_DATA_PATH'], $_SERVER['NATIVEPHP_USER_DATA_PATH']);
    File::deleteDirectory($this->folder ?? '');
});

it('signs in with an email address and password only', function () {
    $this->get(route('login'))->assertOk()
        ->assertSee('data-test="login-button"', false)
        ->assertDontSee('passkey', false)
        ->assertDontSee('Remember me');

    foreach (['passkey.login', 'passkey.store', 'two-factor.login', 'two-factor.enable', 'password.email', 'password.reset'] as $route) {
        expect(Route::has($route))->toBeFalse($route);
    }
});

it('does not ask for the two-factor authentication it does not have', function () {
    $this->company->update(['require_two_factor' => true]);
    RecoveryCodes::save($this->owner, RecoveryCodes::generate());
    $this->actingAs($this->owner);

    expect($this->company->awaitsTwoFactorFrom($this->owner))->toBeFalse();
    $this->withSession(['auth.password_confirmed_at' => time()])->get('/admin')->assertOk();
    $this->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))->assertOk()
        ->assertSee('data-test="recovery-code-section"', false)
        ->assertDontSee('Two-factor authentication')
        ->assertDontSee('No passkeys yet');
});

it('ignores a remember-me cookie', function () {
    $this->post(route('login.store'), ['email' => 'owner@example.com', 'password' => 'password', 'remember' => 'on']);
    $this->assertAuthenticated();
    $cookie = auth()->guard('web')->getRecallerName();
    $value = $this->owner->id.'|'.$this->owner->fresh()->remember_token.'|'.$this->owner->password;

    $this->flushSession();
    auth()->forgetGuards();
    $this->withCookie($cookie, $value)->get(route('profile.edit'))->assertRedirect(route('login'));
});

it('ends every session, and leaves the folder itself alone', function () {
    config(['session.driver' => 'file', 'session.files' => $this->folder]);
    file_put_contents("{$this->folder}/abc", 'x');
    file_put_contents("{$this->folder}/.gitignore", '*');

    DesktopSessions::endAll();

    expect(is_file("{$this->folder}/abc"))->toBeFalse()->and(is_file("{$this->folder}/.gitignore"))->toBeTrue();
});

it('signs out when the window was closed but not when it was only minimized', function (array $windows, bool $signedOut) {
    config(['session.driver' => 'file', 'session.files' => $this->folder, 'nativephp-internal.api_url' => 'http://native.test/api/']);
    file_put_contents("{$this->folder}/abc", 'x');
    Http::fake(['native.test/api/window/all' => Http::response($windows), 'native.test/*' => Http::response('OK')]);

    (new NativeAppServiceProvider)->boot();

    expect(is_file("{$this->folder}/abc"))->toBe(! $signedOut);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'window/open'));
})->with([
    'nothing open' => [[], true],
    'only a print window open' => [[['id' => 'print-1']], true],
    'minimized' => [[['id' => 'main']], false],
]);

it('has somebody without a recovery code save one before anything else', function () {
    $this->actingAs($this->owner);
    $dashboard = route('dashboard', $this->company);

    $this->get($dashboard)->assertRedirect(route('desktop.recovery-code'));
    $this->get(route('desktop.recovery-code'))->assertOk();

    $page = Livewire::test('pages::desktop.recovery-code');
    $code = $page->get('code');
    $page->call('save')->assertHasErrors('saved');
    expect(RecoveryCodes::existsFor($this->owner))->toBeFalse();

    $page->set('saved', true)->call('save')->assertHasNoErrors()->assertRedirect();
    expect(RecoveryCodes::userFor($code)?->is($this->owner))->toBeTrue();
    $this->get($dashboard)->assertOk();
});

it('shows the code to somebody who has just registered and has no organization', function () {
    $this->actingAs(User::factory()->create(['email_verified_at' => now()]));

    $this->get(route('desktop.recovery-code'))->assertOk()->assertSee('data-test="recovery-code"', false);
});

it('asks for the password before replacing a code', function () {
    RecoveryCodes::save($this->owner, $old = RecoveryCodes::generate());
    $page = Livewire::actingAs($this->owner)->test('pages::desktop.recovery-code')->set('saved', true);

    $page->set('password', 'wrong')->call('save')->assertHasErrors('password');
    expect(RecoveryCodes::userFor($old))->not->toBeNull();

    $page->set('password', 'password')->call('save')->assertHasNoErrors();
    expect(RecoveryCodes::userFor($old))->toBeNull()
        ->and(RecoveryCodes::userFor($page->get('code'))?->is($this->owner))->toBeTrue();
});

it('resets a lost password with the code, once', function () {
    RecoveryCodes::save($this->owner, $code = RecoveryCodes::generate());
    $password = 'a-New-long-passw0rd!';
    $send = fn (string $code, string $password, ?string $confirm = null) => $this->from(route('password.request'))
        ->post(route('desktop.password.recover'), ['code' => $code, 'password' => $password, 'password_confirmation' => $confirm ?? $password]);

    $this->get(route('password.request'))->assertOk()->assertSee('Recovery code');
    $send('AAAA-BBBB-CCCC-DDDD-EEEE', $password)->assertSessionHasErrors('code');
    $send($code, $password, 'something else')->assertSessionHasErrors('password');
    expect(Hash::check('password', $this->owner->fresh()->password))->toBeTrue();

    // Typed the way people type it.
    $send(strtolower(str_replace('-', ' ', $code)), $password)->assertRedirect(route('login'))->assertSessionHasNoErrors();
    expect(Hash::check($password, $this->owner->fresh()->password))->toBeTrue();
    $this->get(route('login'))->assertSee('owner@example.com');

    $send($code, 'another-Long-passw0rd!')->assertSessionHasErrors('code');
    $this->post(route('login.store'), ['email' => 'owner@example.com', 'password' => $password]);
    $this->assertAuthenticatedAs($this->owner);
    $this->get(route('dashboard', $this->company))->assertRedirect(route('desktop.recovery-code'));
});

it('limits guesses at a recovery code', function () {
    foreach (range(1, 6) as $try) {
        $this->post(route('desktop.password.recover'), ['code' => 'X'])->assertRedirect();
    }

    $this->post(route('desktop.password.recover'), ['code' => 'X'])->assertTooManyRequests();
});

it('says so when the build has no update feed', function () {
    config(['desktop.update_url' => null]);

    Livewire::actingAs($this->owner)->test('pages::settings.about')
        ->assertSeeHtml('data-test="desktop-updates-off"')
        ->assertDontSeeHtml('data-test="about-how-to-update"')
        ->assertDontSeeHtml('data-test="about-releases"');
    Livewire::test('pages::desktop.updates')->call('check')->assertNotFound();
});

it('checks, downloads, copies the books and installs', function () {
    // A real file: VACUUM INTO has nothing to copy inside a test's transaction.
    config([
        'desktop.update_url' => 'https://updates.example.com', 'desktop.data_path' => $this->folder,
        'nativephp-internal.api_url' => 'http://native.test/api/',
    ]);
    Http::fake(['native.test/*' => Http::response('OK')]);
    $sent = fn (string $path) => Http::assertSent(fn ($request) => str_ends_with($request->url(), "auto-updater/{$path}"));
    $page = Livewire::actingAs($this->owner)->test('pages::desktop.updates');

    $page->call('check')->assertSee('Checking for updates');
    $sent('check-for-updates');

    event(new AutoUpdater\UpdateAvailable('9.9.9', [], '2027-01-01'));
    $page->call('$refresh')->assertSee('Version 9.9.9 is available')->call('download');
    $sent('download-update');

    event(new AutoUpdater\DownloadProgress(100, 1, 42, 42.4, 10));
    $page->call('$refresh')->assertSee('Downloading version 9.9.9: 42%');

    event(new AutoUpdater\UpdateDownloaded('/tmp/x.zip', '9.9.9', [], '2027-01-01'));
    $page->call('$refresh')->assertSee('Version 9.9.9 is ready to install')->call('install')->assertHasNoErrors();
    $sent('quit-and-install');

    $copies = File::glob("{$this->folder}/before-update/*.sqlite");
    expect($copies)->toHaveCount(1);
    $copy = new PDO('sqlite:'.$copies[0]);
    expect((int) $copy->query('select count(*) from users')->fetchColumn())->toBe(User::count());
});

it('installs nothing when the books cannot be copied', function () {
    config(['desktop.update_url' => 'https://updates.example.com', 'desktop.data_path' => null, 'nativephp-internal.api_url' => 'http://native.test/api/']);
    Http::fake();
    UpdateState::set(UpdateState::READY, '9.9.9');

    Livewire::actingAs($this->owner)->test('pages::desktop.updates')->call('install')->assertHasErrors('update')
        ->assertSee('is ready to install');
    Http::assertNothingSent();
});

it('lets only the site admin update, and only in order', function () {
    config(['desktop.update_url' => 'https://updates.example.com']);
    Http::fake();

    Livewire::actingAs($this->owner)->test('pages::desktop.updates')->call('install')->assertStatus(409);
    Livewire::actingAs(User::factory()->create())->test('pages::desktop.updates')->call('check')->assertForbidden();
    Http::assertNothingSent();
});

it('stops waiting for an updater that went quiet', function () {
    UpdateState::set(UpdateState::DOWNLOADING, '9.9.9', 10);
    $this->travel(3)->minutes();

    expect(UpdateState::get()['status'])->toBe(UpdateState::FAILED);
});

it('keeps the newest three copies', function () {
    config(['desktop.data_path' => $this->folder]);

    foreach (range(1, 5) as $minute) {
        $this->travel(1)->minutes();
        $last = DatabaseCopy::make();
    }

    // Until the books are upgraded, every copy stays.
    expect(File::glob("{$this->folder}/before-update/*.sqlite"))->toHaveCount(5);
    DatabaseCopy::prune();

    expect(File::glob("{$this->folder}/before-update/*.sqlite"))->toHaveCount(3)->toContain($last);
});

it('copies the books before a new version upgrades them', function () {
    ($this->newVersion)();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);

    $copies = File::glob("{$this->folder}/before-update/*.sqlite");
    expect($copies)->toHaveCount(1)->and(User::where('name', 'Upgraded')->count())->toBe(1);
    $copy = new PDO('sqlite:'.$copies[0]);
    expect($copy->query('select name from users')->fetchColumn())->toBe($this->owner->name)
        ->and($copy->query('pragma integrity_check')->fetchColumn())->toBe('ok');

    // Nothing to upgrade, nothing to copy.
    Artisan::call('migrate', ['--force' => true]);
    expect(File::glob("{$this->folder}/before-update/*.sqlite"))->toHaveCount(1);
});

it('does not open books a newer version has used', function (string $ran, bool $opens) {
    config(['nativephp-internal.api_url' => 'http://native.test/api/']);
    DB::table('migrations')->insert(['migration' => $ran, 'batch' => 99]);
    Http::fake(['native.test/api/window/all' => Http::response([]), 'native.test/*' => Http::response(['result' => 0])]);

    (new NativeAppServiceProvider)->boot();

    $sent = fn (string $path) => Http::recorded(fn ($request) => str_ends_with($request->url(), $path))->isNotEmpty();
    expect($sent('window/open'))->toBe($opens)->and($sent('app/quit'))->toBe(! $opens)->and($sent('alert/message'))->toBe(! $opens);
})->with([
    'from a newer version' => ['2999_01_01_000000_add_something_new', false],
    'one we have since dropped' => ['2020_01_01_000000_dropped_since', true],
]);

it('upgrades nothing when the books cannot be copied, and does not open them', function () {
    ($this->newVersion)();
    File::put("{$this->folder}/before-update", 'in the way');

    expect(fn () => Artisan::call('migrate', ['--force' => true]))->toThrow(ErrorException::class)
        ->and(User::where('name', 'Upgraded')->exists())->toBeFalse();

    Http::fake(['native.test/*' => Http::response(['result' => 0])]);
    (new NativeAppServiceProvider)->boot();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'alert/message') && str_contains($request['message'], 'couldn’t upgrade your books'));
    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'app/quit'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'window/open'));
});

it('keeps the first copy while an upgrade keeps failing', function () {
    ($this->newVersion)('throw new RuntimeException("broken");');

    foreach (range(1, 5) as $launch) {
        $this->travel(1)->minutes();
        expect(fn () => Artisan::call('migrate', ['--force' => true]))->toThrow(RuntimeException::class);
        $first ??= File::glob("{$this->folder}/before-update/*.sqlite")[0];
    }

    expect($first)->toBeFile();
});

it('copies nothing on a new install', function () {
    $_ENV['NATIVEPHP_USER_DATA_PATH'] = $_SERVER['NATIVEPHP_USER_DATA_PATH'] = $this->folder;
    $this->refreshApplication();
    Artisan::call('migrate:fresh');

    expect("{$this->folder}/before-update")->not->toBeDirectory();
});

it('shows how to update by hand and where the books are', function () {
    config(['desktop.update_url' => null, 'desktop.data_path' => $this->folder, 'nativephp-internal.api_url' => 'http://native.test/api/']);
    Http::fake(['native.test/*' => Http::response(['result' => ''])]);

    Livewire::actingAs($this->owner)->test('pages::desktop.updates')
        ->assertSeeHtml('data-test="desktop-update-steps"')
        ->assertSee($this->folder)
        ->call('openDownloadPage')
        ->call('showDataFolder');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'shell/open-external') && $request['url'] === config('desktop.download_url'));
    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'shell/open-item') && $request['path'] === $this->folder);
});

it('keeps the key and the caches in the data folder, one cache folder to a build', function () {
    File::ensureDirectoryExists("{$this->folder}/bootstrap/cache/older");
    File::put("{$this->folder}/bootstrap/cache/older/config.php", '<?php return [];');
    $run = fn () => Process::env(['NATIVEPHP_RUNNING' => 'true', 'NATIVEPHP_USER_DATA_PATH' => $this->folder, 'APP_KEY' => ''])
        ->run([PHP_BINARY, '-r', 'require '.var_export(base_path('desktop/runtime.php'), true).'; echo json_encode([getenv("APP_KEY"), getenv("APP_CONFIG_CACHE"), getenv("APP_ROUTES_CACHE")]);'])->throw()->output();

    [$key, $config, $routes] = json_decode($first = $run(), true);

    expect($key)->toBe(File::get("{$this->folder}/app.key"))
        ->and($config)->toStartWith("{$this->folder}/bootstrap/cache/")
        ->and(dirname($routes))->toBe(dirname($config))
        ->and(substr(sprintf('%o', fileperms(dirname($config))), -4))->toBe('0700')
        ->and("{$this->folder}/bootstrap/cache/older")->not->toBeDirectory()
        ->and($run())->toBe($first);
})->skipOnWindows();

it('lets a new person in without confirming an email address', function () {
    // The packaged app's own mail settings.
    $settings = Dotenv\Dotenv::parse(File::get(base_path('desktop/app.env')));
    config(['mail.default' => $settings['MAIL_MAILER'], 'mail.mailers.smtp.host' => $settings['MAIL_HOST']]);
    expect(MailSettings::configured())->toBeFalse();
    User::query()->delete();
    Notification::fake();

    $this->post(route('register.store'), [
        'name' => 'New Person', 'email' => 'new@example.com', 'terms' => '1',
        'password' => 'A long test passphrase, 42', 'password_confirmation' => 'A long test passphrase, 42',
    ])->assertSessionHasNoErrors();

    $user = User::firstWhere('email', 'new@example.com');
    $this->assertAuthenticatedAs($user);
    expect($user->site_admin)->toBeTrue()->and($user->hasVerifiedEmail())->toBeTrue();
    Notification::assertNothingSent();

    // An account made before this was fixed, or whose address changed, gets in too.
    $user->forceFill(['email_verified_at' => null])->save();
    RecoveryCodes::save($user, RecoveryCodes::generate());
    actAsCompanyOwner($this->company, $user);
    $this->get(route('profile.edit'))->assertOk();
    $this->get(route('dashboard', $this->company))->assertOk()
        ->assertSeeHtml('data-test="mail-banner-set-up"')
        ->assertDontSeeHtml('data-test="mail-banner-enable-2fa"');
    $this->withSession(['auth.password_confirmed_at' => time()])->get(route('admin.mail'))->assertOk();
});

it('exists only on the desktop', function () {
    unset($_ENV['LINELEDGER_DESKTOP'], $_SERVER['LINELEDGER_DESKTOP']);
    $this->refreshApplication();
    Artisan::call('migrate:fresh');

    expect(Route::has('desktop.recovery-code'))->toBeFalse()
        ->and(Route::has('passkey.login'))->toBeTrue()
        ->and(Route::getRoutes()->getByName('password.request')->getControllerClass())->not->toBe(PasswordRecoveryController::class)
        ->and(Schema::hasTable('desktop_recovery_codes'))->toBeFalse();
    $this->get(route('login'))->assertOk()->assertSee('Remember me');
});
