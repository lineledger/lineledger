<?php

use App\Http\Controllers\Auth\SsoController;
use App\Http\Middleware\EnsureSsoEnabled;
use Illuminate\Support\Facades\Route;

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
