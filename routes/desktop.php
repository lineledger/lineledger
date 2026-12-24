<?php

use App\Http\Controllers\Desktop\PasswordRecoveryController;
use App\Http\Middleware\EnsureUserHasCompany;
use App\Support\Desktop\Desktop;
use Illuminate\Support\Facades\Route;

// The desktop edition's own pages. A server has none of them.
if (! Desktop::enabled()) {
    return;
}

// Takes the place, and the name, of Fortify's emailed reset link, which
// config/fortify.php leaves out here.
Route::middleware('guest')->group(function () {
    Route::get('forgot-password', [PasswordRecoveryController::class, 'show'])->name('password.request');
    Route::post('forgot-password', [PasswordRecoveryController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('desktop.password.recover');
});

// Right after registering, so before there is an organization.
Route::livewire('recovery-code', 'pages::desktop.recovery-code')
    ->middleware('auth')
    ->withoutMiddleware(EnsureUserHasCompany::class)
    ->name('desktop.recovery-code');
