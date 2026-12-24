<?php

namespace App\Providers;

use App\Support\Desktop\DatabaseCopy;
use App\Support\Desktop\Desktop;
use App\Support\Desktop\UpdateState;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Native\Desktop\Events\AutoUpdater;

/**
 * What only the desktop edition does. Does nothing on a server, which doesn't
 * have NativePHP installed.
 */
class DesktopServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! Desktop::enabled()) {
            return;
        }

        $this->loadMigrationsFrom(base_path('desktop/database/migrations'));
        $this->takeTheWriteLockFirst();
        $this->copyTheBooksBeforeMigrating();
        $this->followUpdates();
    }

    /**
     * NativePHP builds its own connection without a transaction mode. The window
     * and the queue worker both write, so a save must take the lock before it
     * reads, or it is refused with "database is locked" halfway.
     */
    private function takeTheWriteLockFirst(): void
    {
        if (! config('nativephp-internal.running')) {
            return;
        }

        config([
            'database.connections.nativephp.transaction_mode' => 'IMMEDIATE',
            'database.connections.nativephp.busy_timeout' => 5000,
        ]);
        DB::purge('nativephp');
    }

    /**
     * A new version migrates the books the first time it opens, however it was
     * installed. If they can't be copied this throws, and nothing is migrated.
     */
    private function copyTheBooksBeforeMigrating(): void
    {
        if (blank(config('desktop.data_path'))) {
            return;
        }

        Event::listen(function (MigrationsStarted $event): void {
            // A new install has nothing to copy yet.
            if ($event->method === 'up' && ! ($event->options['pretend'] ?? false) && Schema::hasTable('users')) {
                DatabaseCopy::make();
            }
        });
        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], fn () => DatabaseCopy::prune());
    }

    private function followUpdates(): void
    {
        Event::listen(AutoUpdater\UpdateNotAvailable::class, fn () => UpdateState::set(UpdateState::CURRENT));
        Event::listen(AutoUpdater\UpdateAvailable::class, fn (AutoUpdater\UpdateAvailable $event) => UpdateState::set(UpdateState::AVAILABLE, $event->version));
        Event::listen(AutoUpdater\DownloadProgress::class, fn (AutoUpdater\DownloadProgress $event) => UpdateState::set(UpdateState::DOWNLOADING, percent: (int) $event->percent));
        Event::listen(AutoUpdater\UpdateDownloaded::class, fn (AutoUpdater\UpdateDownloaded $event) => UpdateState::set(UpdateState::READY, $event->version, 100));
        Event::listen(AutoUpdater\Error::class, fn (AutoUpdater\Error $event) => UpdateState::set(UpdateState::FAILED, error: $event->message));
    }
}
