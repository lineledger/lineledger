<?php

namespace App\Http\Controllers\Desktop;

use App\Actions\Fortify\ResetUserPassword;
use App\Enums\SecurityEvent;
use App\Http\Controllers\Controller;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Desktop\DesktopSessions;
use App\Support\Desktop\RecoveryCodes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Forgot your password?" on the desktop edition: the recovery code instead of
 * an emailed link.
 */
class PasswordRecoveryController extends Controller
{
    public function show(): View
    {
        return view('pages::desktop.reset-password');
    }

    public function store(Request $request, ResetUserPassword $reset, SecurityLogRecorder $log): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:100']]);

        $user = RecoveryCodes::userFor($request->string('code')->toString())
            ?? throw ValidationException::withMessages(['code' => __('That recovery code is not right. Check it and try again.')]);

        // Refuses a weak or mistyped password, and the code stays good.
        $reset->reset($user, $request->only('password', 'password_confirmation'));

        $user->forceFill(['remember_token' => Str::random(60)])->save();
        RecoveryCodes::forget($user);
        DesktopSessions::endAll();
        $log->record(SecurityEvent::PasswordReset, $user);

        return redirect()->route('login')
            ->withInput(['email' => $user->email])
            ->with('status', __('Your password has been reset. Log in to get a new recovery code.'));
    }
}
