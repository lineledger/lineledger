<?php

use App\Jobs\SendPaymentRemindersForCompany;
use App\Models\SiteSetting;
use App\Models\User;
use App\Notifications\Admin\QueuedMailTestNotification;
use App\Notifications\Sales\InvoiceSharedNotification;
use App\Support\Mail\CustomerMailSender;
use App\Support\Mail\MailQueueHealth;
use App\Support\MailSettings;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * A one-click install boots with SMTP selected and no host. Mail must not break
 * anything in that state, the first account must still get in, and the site
 * admin sets mail up from /admin/mail instead of editing the environment.
 */
beforeEach(function () {
    Cache::forget('site_settings');
});

function withoutMailServer(): void
{
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '', 'mail.mailers.smtp.url' => null]);
}

function mailSettingsAdmin(): User
{
    return User::factory()->siteAdmin()->withTwoFactor()->create(['email' => 'admin@example.com']);
}

function registerFirstUser(): void
{
    test()->post(route('register.store'), [
        'name' => 'First User',
        'email' => 'first@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ])->assertSessionHasNoErrors();
}

it('treats SMTP with no host as not configured, and a real mailer as configured', function () {
    expect(MailSettings::configured())->toBeTrue(); // the suite's array mailer

    withoutMailServer();

    expect(MailSettings::configured())->toBeFalse();
});

it('writes mail to the log instead of failing when there is no mail server', function () {
    withoutMailServer();
    app()->forgetInstance('mail.manager');

    Mail::raw('hello', fn ($message) => $message->to('someone@example.com'));

    expect(config('mail.default'))->toBe('log')
        ->and(MailSettings::configured())->toBeFalse();
});

it('lets the first account in without verifying when there is no mail server', function () {
    withoutMailServer();

    registerFirstUser();

    $user = User::where('email', 'first@example.com')->sole();
    expect($user->site_admin)->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeTrue();
});

it('still makes the first account verify when mail works', function () {
    registerFirstUser();

    expect(User::where('email', 'first@example.com')->sole()->hasVerifiedEmail())->toBeFalse();
});

it('makes later accounts verify even without a mail server', function () {
    User::factory()->create();
    withoutMailServer();

    test()->post(route('register.store'), [
        'name' => 'Second User',
        'email' => 'second@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ])->assertSessionHasNoErrors();

    expect(User::where('email', 'second@example.com')->sole()->hasVerifiedEmail())->toBeFalse();
});

it('saves SMTP settings from /admin/mail, with the password encrypted at rest', function () {
    withoutMailServer();
    $this->actingAs(mailSettingsAdmin());

    Livewire::test('pages::admin.mail')
        ->set('host', 'smtp.postmarkapp.com')
        ->set('port', '587')
        ->set('username', 'token')
        ->set('password', 's3cret-pass')
        ->set('fromAddress', 'books@example.com')
        ->set('fromName', 'Acme Books')
        ->call('save')
        ->assertHasNoErrors();

    expect(MailSettings::saved())->toMatchArray([
        'host' => 'smtp.postmarkapp.com',
        'port' => 587,
        'username' => 'token',
        'password' => 's3cret-pass',
        'from_address' => 'books@example.com',
        'from_name' => 'Acme Books',
    ])->and(MailSettings::configured())->toBeTrue();

    $raw = SiteSetting::query()->where('key', 'mail')->value('value');
    expect($raw['password'])->not->toBe('s3cret-pass');

    MailSettings::apply();
    expect(config('mail.default'))->toBe('smtp')
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.postmarkapp.com')
        ->and(config('mail.from.address'))->toBe('books@example.com');
});

it('keeps the saved password when the field is left blank', function () {
    $this->actingAs(mailSettingsAdmin());
    MailSettings::save([
        'host' => 'smtp.example.com', 'port' => 587, 'username' => 'u', 'password' => 'original',
        'from_address' => 'books@example.com', 'from_name' => 'Books',
    ]);

    Livewire::test('pages::admin.mail')
        ->assertSet('password', '')
        ->set('host', 'smtp2.example.com')
        ->call('save')
        ->assertHasNoErrors();

    expect(MailSettings::saved()['password'])->toBe('original')
        ->and(MailSettings::saved()['host'])->toBe('smtp2.example.com');
});

it('validates the settings', function () {
    $this->actingAs(mailSettingsAdmin());

    Livewire::test('pages::admin.mail')
        ->set('host', '')
        ->set('port', '70000')
        ->set('fromAddress', 'not-an-email')
        ->call('save')
        ->assertHasErrors(['host', 'port', 'fromAddress']);

    expect(MailSettings::saved())->toBeNull();
});

it('sends a test email to the signed-in admin', function () {
    $this->actingAs(mailSettingsAdmin());

    Livewire::test('pages::admin.mail')->call('sendTest');

    $sent = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($sent)->toHaveCount(1)
        ->and($sent->first()->getEnvelope()->getRecipients()[0]->getAddress())->toBe('admin@example.com');
});

it('does not pretend to send a test email when there is no mail server', function () {
    withoutMailServer();
    Mail::fake();
    $this->actingAs(mailSettingsAdmin());

    Livewire::test('pages::admin.mail')->call('sendTest');

    Mail::assertNothingOutgoing();
});

it('removes saved settings', function () {
    $this->actingAs(mailSettingsAdmin());
    MailSettings::save([
        'host' => 'smtp.example.com', 'port' => 587, 'username' => null, 'password' => null,
        'from_address' => 'books@example.com', 'from_name' => 'Books',
    ]);

    Livewire::test('pages::admin.mail')->call('forget')->assertRedirect(route('admin.mail'));

    expect(MailSettings::saved())->toBeNull();
});

it('hides /admin/mail from anyone but a site admin', function () {
    $this->actingAs(User::factory()->withTwoFactor()->create())
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.mail'))
        ->assertNotFound();
});

it('shows site admins a banner until mail is set up', function () {
    $admin = mailSettingsAdmin();
    $member = User::factory()->withTwoFactor()->create();
    withoutMailServer();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('data-test="mail-not-configured-banner"', false)
        ->assertSee('data-test="mail-banner-set-up"', false);

    $this->actingAs($member)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee('data-test="mail-not-configured-banner"', false);

    MailSettings::save([
        'host' => 'smtp.example.com', 'port' => 587, 'username' => null, 'password' => null,
        'from_address' => 'books@example.com', 'from_name' => 'Books',
    ]);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.dashboard'))
        ->assertDontSee('data-test="mail-not-configured-banner"', false);
});

it('sends a site admin without two-factor authentication to turn it on before setting up email', function () {
    // The site admin area, /admin/mail included, needs 2FA (EnsureSiteAdmin), so
    // the banner points at that step instead of a link that bounces.
    $admin = User::factory()->siteAdmin()->create();
    withoutMailServer();

    $this->actingAs($admin)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('data-test="mail-banner-enable-2fa"', false)
        ->assertSee(route('security.edit'), false)
        ->assertDontSee('data-test="mail-banner-set-up"', false);
});

/*
 * Invoices and statements are queued and were sent From a made-up no-reply@ on
 * the configured domain, so the direct test passed while an SMTP login that owns
 * one mailbox refused every invoice in the worker, and the page that sent it
 * still said "sent". Customer mail now uses the configured address, and
 * /admin/mail tests the queued path and shows what is stuck or failing.
 */
it('sends customer mail from the configured address unless a no-reply address is set', function () {
    config(['mail.from.address' => 'books@example.com', 'mail.no_reply_address' => null]);
    expect(CustomerMailSender::fromAddress())->toBe('books@example.com');

    config(['mail.no_reply_address' => '  ']);
    expect(CustomerMailSender::fromAddress())->toBe('books@example.com');

    config(['mail.no_reply_address' => 'no-reply@example.com']);
    expect(CustomerMailSender::fromAddress())->toBe('no-reply@example.com');
});

it('sends customer mail from the address saved at /admin/mail, over an environment no-reply address', function () {
    config(['mail.no_reply_address' => 'no-reply@platform.test']);
    MailSettings::save([
        'host' => 'smtp.example.com', 'port' => 587, 'username' => 'books@example.com', 'password' => 'x',
        'from_address' => 'books@example.com', 'from_name' => 'Books',
    ]);

    MailSettings::apply();

    expect(CustomerMailSender::fromAddress())->toBe('books@example.com');
});

it('queues a test email from the customer-mail address', function () {
    Notification::fake();
    config(['mail.from.address' => 'books@example.com', 'mail.no_reply_address' => null]);
    $this->actingAs(mailSettingsAdmin());

    Livewire::test('pages::admin.mail')->call('sendQueuedTest');

    Notification::assertSentOnDemand(
        QueuedMailTestNotification::class,
        function (QueuedMailTestNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
            return $notifiable->routeNotificationFor('mail') === 'admin@example.com'
                && $notification->toMail($notifiable)->from[0] === 'books@example.com';
        },
    );
    expect(new QueuedMailTestNotification)->toBeInstanceOf(ShouldQueue::class);
});

it('does not queue a test email when there is no mail server', function () {
    Notification::fake();
    withoutMailServer();
    $this->actingAs(mailSettingsAdmin());

    Livewire::test('pages::admin.mail')->call('sendQueuedTest');

    Notification::assertNothingSent();
});

function queueMailJob(int $secondsAgo, ?int $reservedAt = null, string $queue = 'default'): void
{
    DB::table('jobs')->insert([
        'queue' => $queue,
        'payload' => '{}',
        'attempts' => 0,
        'reserved_at' => $reservedAt,
        'available_at' => now()->subSeconds($secondsAgo)->getTimestamp(),
        'created_at' => now()->subSeconds($secondsAgo)->getTimestamp(),
    ]);
}

it('warns when queued mail is waiting with no worker to send it', function () {
    config(['queue.default' => 'database']);
    $this->actingAs(mailSettingsAdmin());

    queueMailJob(30); // just queued: a worker may be about to take it
    queueMailJob(MailQueueHealth::STUCK_AFTER_SECONDS + 60, reservedAt: now()->getTimestamp()); // a worker has it
    queueMailJob(MailQueueHealth::STUCK_AFTER_SECONDS + 60, queue: 'heavy'); // not the mail queue

    expect(MailQueueHealth::stuckJobCount())->toBe(0);
    Livewire::test('pages::admin.mail')->assertDontSeeHtml('data-test="mail-queue-stuck"');

    queueMailJob(MailQueueHealth::STUCK_AFTER_SECONDS + 60);

    expect(MailQueueHealth::stuckJobCount())->toBe(1);
    Livewire::test('pages::admin.mail')->assertSeeHtml('data-test="mail-queue-stuck"');
});

it('cannot tell whether mail is stuck on a queue that is not the database', function () {
    config(['queue.default' => 'sync']);

    expect(MailQueueHealth::stuckJobCount())->toBeNull();
});

function failQueuedJob(string $displayName, string $error, ?CarbonInterface $at = null): void
{
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode(['displayName' => $displayName]),
        'exception' => $error."\n#0 /app/vendor/stack.php(1): trace",
        'failed_at' => ($at ?? now())->toDateTimeString(),
    ]);
}

it('lists emails that failed in the worker, with the error', function () {
    $this->actingAs(mailSettingsAdmin());

    Livewire::test('pages::admin.mail')->assertDontSeeHtml('data-test="mail-queue-failures"');

    failQueuedJob(InvoiceSharedNotification::class, 'Symfony\Component\Mailer\Exception\TransportException: 553 5.7.1 Sender address rejected: not owned by user');
    failQueuedJob(SendPaymentRemindersForCompany::class, 'RuntimeException: not a mail job');
    failQueuedJob(InvoiceSharedNotification::class, 'TransportException: too old', now()->subDays(2));

    $failures = MailQueueHealth::recentMailFailures();

    expect($failures)->toHaveCount(1)
        ->and($failures[0]['job'])->toBe('InvoiceSharedNotification')
        ->and($failures[0]['error'])->toContain('553 5.7.1 Sender address rejected')
        ->and($failures[0]['error'])->not->toContain('#0');

    Livewire::test('pages::admin.mail')
        ->assertSeeHtml('data-test="mail-queue-failures"')
        ->assertSee('Sender address rejected');
});
