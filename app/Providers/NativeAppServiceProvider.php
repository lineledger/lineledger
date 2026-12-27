<?php

namespace App\Providers;

use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopSessions;
use App\Support\Desktop\UpdateState;
use Native\Desktop\Alert;
use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Facades\App;
use Native\Desktop\Facades\AutoUpdater;
use Native\Desktop\Facades\Window;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    /**
     * Runs when the app starts, and again when its Dock icon is clicked with no
     * window showing: closed, or only minimized.
     */
    public function boot(): void
    {
        // NativePHP only logs a failed migration and carries on. This version
        // must not write to books that are still in the old one's shape.
        if ($this->booksAreBehind()) {
            Alert::new()->type('error')->buttons([__('Quit')])
                ->detail(__('Check that this computer has free disk space, then open LineLedger again. A copy of your books from before the upgrade, if one could be made, is in :folder', ['folder' => config('desktop.data_path').DIRECTORY_SEPARATOR.'before-update']))
                ->show(__('LineLedger couldn’t upgrade your books to this version, so it won’t open them.'));
            App::quit();

            return;
        }

        // An older version put back over a newer one doesn't know what the newer one stores.
        if ($this->booksAreAhead()) {
            Alert::new()->type('error')->buttons([__('Quit')])
                ->detail(__('Install the newest LineLedger, then open it again. Your books haven’t been changed.'))
                ->show(__('A newer version of LineLedger has used these books, so this one won’t open them.'));
            App::quit();

            return;
        }

        // Closed means signed out, however it closed: a quit, a crash, or the
        // window alone while the app stayed in the Dock. Minimized doesn't.
        if (! $this->isOpen()) {
            DesktopSessions::endAll();
            $this->lookForUpdates();
        }

        Window::open()->title('LineLedger')->width(1440)->height(900)->minWidth(1024)->rememberState();
    }

    /**
     * @return array<string, string>
     */
    public function phpIni(): array
    {
        return [];
    }

    private function booksAreBehind(): bool
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]);

        return ! $migrator->repositoryExists()
            || array_diff(array_keys($files), $migrator->getRepository()->getRan()) !== [];
    }

    /** Judged by the newest one only: a migration we have since dropped is no newer version. */
    private function booksAreAhead(): bool
    {
        $migrator = app('migrator');
        $files = array_keys($migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]));

        return max([...$migrator->getRepository()->getRan(), '']) > max($files);
    }

    private function isOpen(): bool
    {
        foreach (Window::all() as $window) {
            if ($window->getId() === 'main') {
                return true;
            }
        }

        return false;
    }

    /** The updater's own check at launch reports before PHP is up to hear it. */
    private function lookForUpdates(): void
    {
        UpdateState::reset();

        if (Desktop::updates()) {
            UpdateState::set(UpdateState::CHECKING);
            AutoUpdater::checkForUpdates();
        }
    }
}
