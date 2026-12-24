<?php

namespace App\Providers;

use App\Contracts\CompanyAccess;
use App\Contracts\HostResolver;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\SensitiveFeature;
use App\Exceptions\Access\CompanyReadOnlyException;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Http\Middleware\AddRateLimitHeaders;
use App\Http\Middleware\EnforceTwoFactor;
use App\Http\Middleware\EnsureCompanyMembership;
use App\Http\Middleware\EnsureConnectLinkEnabled;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsurePortalAudience;
use App\Http\Middleware\EnsureSectionAccess;
use App\Http\Middleware\EnsureSectionEnabled;
use App\Http\Middleware\EnsureSiteAdmin;
use App\Http\Middleware\EnsureSsoEnabled;
use App\Http\Middleware\EnsureWebhooksEnabled;
use App\Http\Middleware\RequireTwoFactorForFeature;
use App\Http\Middleware\ResolvePortalCompany;
use App\Listeners\Security\SecurityLogListener;
use App\Listeners\Security\SendEmailVerificationWhenRequired;
use App\Livewire\Hooks\BindCurrentCompanyHook;
use App\Livewire\Permissions\MethodPermissionGate;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Observers\Audit\AuditableObserver;
use App\Observers\CompanyObserver;
use App\Services\Access\PermissionResolver;
use App\Services\Currency\ExchangeRateDriver;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\FrankfurterProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\SuggestedNumbers;
use App\Services\Webhooks\WebhookEventRecorder;
use App\Support\Access\CurrentViewer;
use App\Support\Access\DefaultCompanyAccess;
use App\Support\Api\Batch\BatchOperationRequest;
use App\Support\Api\OrganizationWriteLock;
use App\Support\CurrentCompany;
use App\Support\Database\OrganizationTurn;
use App\Support\Http\CanonicalUrl;
use App\Support\Http\DnsHostResolver;
use App\Support\MailSettings;
use App\Support\Translation\SentenceTranslator;
use App\Support\Validation\CappedListValidator;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Routing\Events\Routing;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator as BaseTranslator;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\Validation\Rules\Password;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Passport;
use Livewire\Component;
use Livewire\ComponentHookRegistry;
use Livewire\Livewire;
use Stripe\StripeClient;
use Throwable;

use function Livewire\before;
use function Livewire\on;

class AppServiceProvider extends ServiceProvider
{
    /** Connect-code exchanges allowed per minute from one address. */
    public const int CONNECT_TOKEN_PER_MINUTE = 10;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Must register the Livewire component hook before Livewire's service
        // provider boots — which calls ComponentHookRegistry::boot() to wire
        // event listeners for the hooks registered up to that point.
        // Registering it in our boot() would be too late: Livewire's boot()
        // typically runs first (auto-discovered packages boot before app
        // providers), so the registry would already be wired without our hook.
        ComponentHookRegistry::register(BindCurrentCompanyHook::class);

        $this->app->bind(ExchangeRateProvider::class, function (): ExchangeRateProvider {
            return ExchangeRateDriver::fetches()
                ? new FrankfurterProvider(config('services.exchange_rates.base_url'))
                : new NullExchangeRateProvider;
        });

        $this->app->singleton(StripeClient::class, function (): StripeClient {
            return new StripeClient((string) config('services.stripe.secret'));
        });

        // One period, not two, after a name that ends in one ("Demo Company Inc.").
        $this->app->extend('translator', function (BaseTranslator $translator): SentenceTranslator {
            $sentences = new SentenceTranslator($translator->getLoader(), $translator->getLocale());
            $sentences->setFallback($translator->getFallback());

            return $sentences;
        });

        // Whether an organization is read-only. It must be singletonIf, not a
        // plain bind: discovered package providers register BEFORE the app's
        // providers, so a hosting package that binds its own CompanyAccess has
        // already done so by now, and a plain bind here would replace it.
        $this->app->singletonIf(CompanyAccess::class, DefaultCompanyAccess::class);

        // Laravel emails the verification link on Registered through this
        // listener, which it resolves from the container by class name. Ours
        // skips it while REQUIRE_EMAIL_VERIFICATION=false.
        $this->app->bind(SendEmailVerificationNotification::class, SendEmailVerificationWhenRequired::class);

        // Who may do what, resolved once per request (and per queued job).
        $this->app->scoped(PermissionResolver::class);

        // Webhook events noticed during one request or job, held until it ends.
        $this->app->scoped(WebhookEventRecorder::class);

        // Whether saves take turns right now, and what to check once one has its own.
        $this->app->scoped(OrganizationTurn::class);

        // The number a form suggested for what this request is saving.
        $this->app->scoped(SuggestedNumbers::class);

        // How the outbound address guard looks a host name up. singletonIf so a
        // test's table of names, bound first, is the one used.
        $this->app->singletonIf(HostResolver::class, DnsHostResolver::class);

        // Every Livewire method call is checked against what the method
        // declares it needs (#[Requires] / #[RequiresSave]) before any other
        // hook runs — ahead of the edit-lock guard and the method itself.
        // `before` listeners run first whatever the registration order.
        before('call', function (Component $component, string $method, mixed $params): void {
            app(MethodPermissionGate::class)->authorize($component, $method, is_array($params) ? $params : []);
        });

        // A feature kept behind two-factor authentication, or a write to a
        // read-only organization, refused inside a Livewire method or hook:
        // tell the person why with a toast instead of an error page.
        on('exception', function (mixed $target, Throwable $e, callable $stopPropagation): void {
            if (! $target instanceof Component
                || ! ($e instanceof TwoFactorRequiredException || $e instanceof CompanyReadOnlyException)) {
                return;
            }

            Flux::toast(variant: 'danger', text: $e->clientSafeMessage());

            $stopPropagation();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureEmailLinks();
        $this->configureRateLimiting();
        $this->configureRouteBindings();
        $this->configurePassport();
        $this->configurePermissionDirectives();

        // Livewire's update endpoint does not run a page's route middleware: it
        // re-runs only the "persistent" ones, against the page route recorded in
        // each component's checksummed snapshot. So every gate that authorizes a
        // page must be listed, or updates skip it, including a snapshot replayed
        // after the user lost access:
        //  - the tenant gates: membership and minimum role, the section kill
        //    switch, section access and the company's 2FA policy;
        //  - the portals: the portal company must be bound before the customer
        //    guard (persistent by default) resolves the session's Contact (see
        //    bootstrap/app.php), then the audience is checked;
        //  - the site-admin portal;
        //  - a confirmed email address, where the page asks for one;
        //  - single sign-on being switched on, for its admin page.
        // BindCurrentCompanyHook then checks the company each component carries.
        Livewire::addPersistentMiddleware([
            ResolvePortalCompany::class,
            EnsurePortalAudience::class,
            EnsureCompanyMembership::class,
            EnsureSectionEnabled::class,
            EnsureSectionAccess::class,
            EnforceTwoFactor::class,
            EnsureSiteAdmin::class,
            EnsureEmailIsVerified::class,
            EnsureSsoEnabled::class,
            EnsureConnectLinkEnabled::class,
            EnsureWebhooksEnabled::class,
        ]);

        // Mail views escape what they print for HTML only; this escapes it for
        // Markdown too, so a name or message someone typed can't become a link
        // or an image in mail this site sends in its own or a company's name.
        Markdown::withSecuredEncoding();

        Company::observe(CompanyObserver::class);

        // A queue worker is one process for every organization's jobs. Laravel
        // resets scoped instances between them, not `current_company`, so start
        // each job with none bound: a job that leaves one behind can never lend
        // it to the next. `looping` runs only in a worker, so a job dispatched
        // synchronously from a request keeps the request's organization.
        Queue::looping(function (): void {
            CurrentCompany::forget();
        });

        // Webhook events wait in memory until the unit of work that caused them
        // is over, then become deliveries: when a request or a console command
        // terminates (after the response has gone out), and after each queued job,
        // finished or failed, since a worker never terminates.
        $this->app->terminating(static fn () => WebhookEventRecorder::flushPending());
        Queue::after(static fn () => WebhookEventRecorder::flushPending());
        Queue::exceptionOccurred(static fn () => WebhookEventRecorder::flushPending());

        // A changed membership, role or role permission changes what members
        // may do: drop anything resolved earlier in this request.
        foreach ([Membership::class, MembershipRole::class, Role::class, RolePermission::class] as $model) {
            $model::saved(fn () => app(PermissionResolver::class)->flush());
            $model::deleted(fn () => app(PermissionResolver::class)->flush());
        }

        // Each request starts from the database as it stands. In production a
        // request is its own process anyway; this covers anything that keeps
        // the container across requests (tests, long-running servers) and
        // changes made with a bulk query, which fires no model events.
        Event::listen(Routing::class, fn () => app(PermissionResolver::class)->flush());

        foreach (array_keys(AuditableObserver::ACTIONS) as $modelClass) {
            $modelClass::observe(AuditableObserver::class);
        }

        // A subscriber has no handle() method, so discovery doesn't find it. A
        // class in app/Listeners that has one, such as NotifyNewDeviceLogin, is
        // registered by discovery; an Event::listen() here would run it twice.
        Event::subscribe(SecurityLogListener::class);

        // Writes of one organization take turns: every outermost transaction
        // begins by locking its row for that. While an API request writes the
        // first does it, and at any other time the second.
        Event::listen(TransactionBeginning::class, OrganizationWriteLock::begin(...));
        Event::listen(TransactionBeginning::class, static fn (TransactionBeginning $event) => app(OrganizationTurn::class)->begin($event));
        Event::listen(ConnectionEstablished::class, static fn (ConnectionEstablished $event) => OrganizationTurn::watch($event->connection));
        array_map(OrganizationTurn::watch(...), DB::getConnections());

        // Platform-level (cross-tenant) authorization for the site admin portal.
        // Used for menu visibility and Blade @can; route access is additionally
        // enforced (with a 2FA nudge) by the EnsureSiteAdmin middleware.
        Gate::define('access-site-admin', fn (User $user): bool => $user->site_admin);

        // Mail settings saved in /admin/mail win over MAIL_*; with neither, mail
        // goes to the log instead of failing. Applied when something first sends.
        $this->callAfterResolving('mail.manager', fn () => MailSettings::apply());

        // Every validator refuses a list over its own max before it writes out
        // the rules for each item in it. See CappedListValidator.
        $this->callAfterResolving('validator', fn (ValidationFactory $factory) => $factory->resolver(
            fn (Translator $translator, array $data, array $rules, array $messages, array $attributes): CappedListValidator => new CappedListValidator($translator, $data, $rules, $messages, $attributes),
        ));
    }

    /**
     * Resolve the journal entry {entry} route parameter by either its numeric id
     * (how the app links internally) or its human-facing entry number (what users
     * see in reports/exports, e.g. "JE-007748"). The lookup stays tenant-scoped:
     * the CompanyScope adds `company_id = current` as a top-level AND, and the
     * id/entry_no alternatives are grouped so they cannot escape it.
     */
    protected function configureRouteBindings(): void
    {
        Route::bind('entry', function (string $value): JournalEntry {
            return JournalEntry::query()
                ->where(function ($query) use ($value): void {
                    $query->where('entry_no', $value);

                    if (is_numeric($value)) {
                        $query->orWhere('id', $value);
                    }
                })
                ->firstOrFail();
        });
    }

    /**
     * Configure Laravel Passport for the OAuth2 flow used by the Business Q&A
     * MCP server. The consent screen is the view shipped by laravel/mcp; token
     * lifetimes are bounded so a stale MCP connection eventually requires
     * re-authorization rather than living forever.
     */
    protected function configurePassport(): void
    {
        Passport::authorizationView('mcp.authorize');

        Passport::tokensExpireIn(now()->addDays(15));
        Passport::refreshTokensExpireIn(now()->addDays(30));

        // Registered here (not in routes/ai.php) because Mcp::oauthRoutes()
        // requires Passport's routes to already be registered. App providers boot
        // after package providers, so by now Passport's routes exist. This also
        // keeps the routes in a context captured by `route:cache`.
        Mcp::oauthRoutes();

        // Registering an app needs no sign-in and writes a row. The route has only
        // just been named, so the lookup by name has to be rebuilt first.
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->getByName('mcp.oauth.register')?->middleware('throttle:oauth-register');

        // The installation may keep MCP connections behind two-factor
        // authentication: then the consent screen, and approving it, need it
        // on the signed-in account (BindMcpCompany asks again, of the
        // organization's owner too, whenever the connection is used).
        foreach (['passport.authorizations.authorize', 'passport.authorizations.approve'] as $name) {
            Route::getRoutes()->getByName($name)?->middleware(RequireTwoFactorForFeature::class.':'.SensitiveFeature::Api->value);
        }
    }

    /**
     * Blade conditionals that show a button or link only to a member who could
     * use it, rather than one that answers 403: permits (an activity and
     * action), reaches (a route name) and callable (a Livewire method on the
     * component, as MethodPermissionGate would check it).
     */
    protected function configurePermissionDirectives(): void
    {
        Blade::if('permits', fn (Activity $activity, PermissionAction $action = PermissionAction::View): bool => CurrentViewer::permits($activity, $action));
        Blade::if('reaches', fn (string $routeName): bool => CurrentViewer::reaches($routeName));

        // @callable($this, 'voidInvoice'): the member may call the Livewire
        // method — the check MethodPermissionGate makes when it's called.
        Blade::if('callable', fn (Component $component, string $method): bool => app(MethodPermissionGate::class)->allows($component, $method));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Generate every URL (links, assets, redirects) over HTTPS in production
        // so a misconfigured proxy header can't downgrade a link to http. Paired
        // with the HSTS header from SecurityHeaders middleware. Keyed off the
        // APP_URL scheme so a self-hosted install served over plain HTTP (LAN,
        // behind an offloading proxy on localhost) isn't redirected to an HTTPS
        // endpoint that doesn't exist.
        if (app()->isProduction() && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Build the password-reset and email-verification links on APP_URL. Both
     * notifications are sent inline, and Laravel's defaults build their links on
     * the request's host, so a forged Host would carry the reset token or the
     * signed verification link to another site.
     */
    protected function configureEmailLinks(): void
    {
        ResetPassword::createUrlUsing(fn (CanResetPassword $user, string $token): string => CanonicalUrl::route('password.reset', [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]));

        VerifyEmail::createUrlUsing(fn (User $user): string => CanonicalUrl::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        ));
    }

    /**
     * Configure rate limiters for the JSON API.
     *
     * Throttles the /api/v1 group (applied before key authentication) to cap
     * brute-force of the API-key lookup per IP and abusive document creation
     * per key. The IP limit catches attackers rotating guessed keys; the
     * per-key limit catches a single compromised/abusive key.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // An operation of POST /api/v1/batch: the batch counted as one
            // request here, and its operations were drawn from the key's
            // operations allowance before any ran (BatchAllowance). Only
            // BatchRunner can make a request an operation; a client can't.
            if (BatchOperationRequest::isOperation($request)) {
                return Limit::none();
            }

            $token = $request->bearerToken() ?: $request->header('X-Api-Key');

            return [
                Limit::perMinute(AddRateLimitHeaders::PER_ADDRESS_PER_MINUTE)->by('api-ip:'.$request->ip()),
                Limit::perMinute(AddRateLimitHeaders::PER_KEY_PER_MINUTE)->by('api-key:'.($token ?: $request->ip())),
            ];
        });

        // POST /api/v1/connect/token takes no API key, only a one-time code:
        // a handful a minute is plenty for an app finishing a connection, and
        // little for anyone trying codes.
        RateLimiter::for('connect-token', fn (Request $request) => Limit::perMinute(self::CONNECT_TOKEN_PER_MINUTE)->by('connect-token:'.$request->ip()));

        // MCP tools run whole reports, so a connection is limited like an API
        // key, and an organization's connections together. The address limit is
        // loose on purpose: hosted AI clients reach every organization from the
        // same few addresses.
        RateLimiter::for('mcp', function (Request $request) {
            $token = $request->bearerToken() ?: $request->header('X-Api-Key');
            $company = $request->route('company');

            $limits = [
                Limit::perMinute(1200)->by('mcp-ip:'.$request->ip()),
                Limit::perMinute(120)->by('mcp-token:'.($token ? hash('sha256', (string) $token) : $request->ip())),
            ];

            if ($company !== null) {
                $limits[] = Limit::perMinute(240)->by('mcp-company:'.mb_strtolower(is_string($company) ? $company : (string) data_get($company, 'slug')));
            }

            return $limits;
        });

        // Registering an AI app (POST /oauth/register) takes no sign-in and stores a
        // client. Hosted AI apps register for many people from the same few
        // addresses, so the limit leaves room for that.
        RateLimiter::for('oauth-register', fn (Request $request) => [
            Limit::perMinute(20)->by('oauth-register-minute:'.$request->ip()),
            Limit::perHour(200)->by('oauth-register-hour:'.$request->ip()),
        ]);

        // The portals' sign-in pages are public and their addresses guessable:
        // slow a walk through them without troubling a busy office.
        RateLimiter::for('portal', fn (Request $request) => Limit::perMinute(120)->by('portal-ip:'.$request->ip()));

        // CSP violation reports are unauthenticated; cap per IP so a bad policy
        // rollout (or a hostile flood) can't fill the log. 10/min surfaces a real
        // rollout within seconds while bounding abuse.
        RateLimiter::for('csp-report', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));
    }
}
