<?php

namespace App\Console\Commands;

use App\Enums\SecurityEvent;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use Illuminate\Console\Command;

/**
 * Mark an account's email verified from the server, for when the link can't
 * arrive: mail isn't set up or isn't delivering, and the account stuck at
 * "verify your email" may be the site admin who would otherwise fix that.
 * Site admins can do the same for anyone else from /admin → Users.
 */
class VerifyUserEmailCommand extends Command
{
    protected $signature = 'user:verify {email : The address the account signs in with}';

    protected $description = 'Mark an account\'s email address verified, for when the verification email can\'t arrive.';

    public function handle(SecurityLogRecorder $recorder): int
    {
        // Fortify lowercases addresses when it saves and when it signs people
        // in (lowercase_usernames), so look the account up the same way.
        $email = mb_strtolower(trim((string) $this->argument('email')));

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No account signs in with {$email}.");

            return self::FAILURE;
        }

        if ($user->hasVerifiedEmail()) {
            $this->info("{$user->email} is already verified.");
        } else {
            $user->markEmailAsVerified();

            // The entry /admin → Users writes for the same action, with the
            // console as the actor.
            $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
                'action' => 'email_marked_verified',
                'actor' => 'console (user:verify)',
            ]);

            $this->info("Verified {$user->email}. Reload the \"verify your email\" page to carry on.");
        }

        if ($user->isDisabled()) {
            $this->warn('This account is disabled, so it still can\'t sign in. A site admin can enable it in /admin → Users.');
        }

        return self::SUCCESS;
    }
}
