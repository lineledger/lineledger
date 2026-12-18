<?php

use App\Http\Controllers\Auth\SsoController;
use App\Http\Middleware\EnsureSsoEnabled;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
|--------------------------------------------------------------------------
| Single sign-on (OpenID Connect)
|--------------------------------------------------------------------------
|
| Always registered, so a cached route list never disagrees with the
| environment, but 404 unless SSO_ENABLED=true. Connecting an account has no
| route of its own: a link anybody could send would connect the reader's
| account to whoever the provider has signed in, so it starts from a Livewire
| action on Settings → Security.
|
*/

Route::middleware([EnsureSsoEnabled::class, 'throttle:sso'])
    ->prefix('auth/sso')
    ->group(function () {
        Route::get('redirect', [SsoController::class, 'redirect'])->middleware('guest')->name('sso.redirect');
        Route::get('callback', [SsoController::class, 'callback'])->name('sso.callback');
        Route::get('confirm', [SsoController::class, 'confirm'])->middleware('auth')->name('sso.confirm');
    });

// The provider tells us someone logged out there (OpenID Connect Back-Channel
// Logout). Server to server: no browser, so no session or CSRF token; the
// signed logout token is the proof (bootstrap/app.php exempts it from CSRF).
Route::post('auth/sso/backchannel-logout', [SsoController::class, 'backchannelLogout'])
    ->middleware([EnsureSsoEnabled::class, 'throttle:sso-logout'])
    // Stateless: a provider's server keeps no cookies, so a session would only
    // pile up rows.
    ->withoutMiddleware([StartSession::class, AddQueuedCookiesToResponse::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('sso.backchannel-logout');
