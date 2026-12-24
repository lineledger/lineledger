<?php

use App\Support\Desktop\DatabaseCopy;
use App\Support\Desktop\Desktop;
use App\Support\Desktop\UpdateState;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Native\Desktop\Facades\AutoUpdater;
use Native\Desktop\Facades\Shell;

/**
 * The desktop app updating itself: look, download, then restart into the new
 * version. Part of Settings → About.
 */
new class extends Component {
    public function check(): void
    {
        $this->authorizeUpdate();

        UpdateState::set(UpdateState::CHECKING);
        $this->tell(fn () => AutoUpdater::checkForUpdates());
    }

    public function download(): void
    {
        $this->authorizeUpdate();
        abort_unless($this->state['status'] === UpdateState::AVAILABLE, 409);

        UpdateState::set(UpdateState::DOWNLOADING);
        $this->tell(fn () => AutoUpdater::downloadUpdate());
    }

    public function install(): void
    {
        $this->authorizeUpdate();
        abort_unless($this->state['status'] === UpdateState::READY, 409);

        // No copy, no update: the new version changes the database when it starts.
        try {
            DatabaseCopy::make();
        } catch (Throwable $e) {
            report($e);
            UpdateState::set(UpdateState::READY);
            $this->addError('update', __('Your books could not be copied first, so nothing was installed. Check that this computer has free disk space, then try again.'));

            return;
        }

        UpdateState::set(UpdateState::INSTALLING);
        $this->tell(fn () => AutoUpdater::quitAndInstall());
    }

    /** In the person's own browser, where a download goes to their Downloads folder. */
    public function openDownloadPage(): void
    {
        Shell::openExternal(config('desktop.download_url'));
    }

    public function showDataFolder(): void
    {
        abort_if(blank(config('desktop.data_path')), 404);

        Shell::openFile(config('desktop.data_path'));
    }

    /**
     * @return array{status: string, version: string|null, percent: int, error: string|null, at: int}
     */
    #[Computed]
    public function state(): array
    {
        return UpdateState::get();
    }

    private function authorizeUpdate(): void
    {
        abort_unless(Desktop::updates(), 404);
        abort_unless((bool) Auth::user()?->site_admin, 403);
    }

    private function tell(Closure $updater): void
    {
        try {
            $updater();
        } catch (Throwable $e) {
            Log::warning('The desktop updater did not answer.', ['exception' => $e->getMessage()]);
            UpdateState::set(UpdateState::FAILED, error: $e->getMessage());
        }

        unset($this->state);
    }
}; ?>

@php($state = $this->state)
<div class="space-y-8">
<div class="space-y-3" data-test="desktop-updates" @if (UpdateState::working($state['status'])) wire:poll.1s @endif>
    <flux:heading size="sm" level="2">{{ __('Updates') }}</flux:heading>

    @if (! Desktop::updates())
        <flux:text size="sm" data-test="desktop-updates-off">{{ __('This copy of LineLedger can’t update itself. To get a newer version:') }}</flux:text>
        <ol class="list-decimal space-y-1 ps-5 text-sm" data-test="desktop-update-steps">
            <li>{{ __('Download the new version.') }}</li>
            <li>{{ __('Quit LineLedger.') }}</li>
            @if (PHP_OS_FAMILY === 'Windows')
                <li>{{ __('Open the file you downloaded and follow the installer.') }}</li>
            @else
                <li>{{ __('Open the file you downloaded, drag LineLedger to Applications and choose Replace.') }}</li>
            @endif
            <li>{{ __('Open LineLedger. It copies your books, then upgrades them.') }}</li>
        </ol>
        <flux:button size="sm" icon="arrow-top-right-on-square" wire:click="openDownloadPage" data-test="open-download-page">{{ __('Open the download page') }}</flux:button>
    @else
        <div class="space-y-4 rounded-lg border border-border p-4 text-sm" role="status">
            @switch ($state['status'])
                @case (UpdateState::CHECKING)
                    <p>{{ __('Checking for updates…') }}</p>
                    @break
                @case (UpdateState::CURRENT)
                    <p class="font-medium">{{ __('You have the newest version.') }}</p>
                    @break
                @case (UpdateState::AVAILABLE)
                    <p class="font-medium">{{ __('Version :version is available.', ['version' => $state['version']]) }}</p>
                    @break
                @case (UpdateState::DOWNLOADING)
                    <p>{{ __('Downloading version :version: :percent%', ['version' => $state['version'], 'percent' => $state['percent']]) }}</p>
                    <div class="h-1.5 overflow-hidden rounded-full bg-muted">
                        <div class="h-full rounded-full bg-primary transition-all" style="width: {{ $state['percent'] }}%"></div>
                    </div>
                    @break
                @case (UpdateState::READY)
                    <p class="font-medium">{{ __('Version :version is ready to install.', ['version' => $state['version']]) }}</p>
                    <p class="text-muted-foreground">{{ __('LineLedger copies your books first, then closes and opens again in the new version. Finish anything you have open.') }}</p>
                    @break
                @case (UpdateState::INSTALLING)
                    <p>{{ __('Installing. LineLedger will close and open again.') }}</p>
                    @break
                @case (UpdateState::FAILED)
                    <p class="font-medium">{{ __('The update didn’t work. You are still on the version you had, and your books are unchanged.') }}</p>
                    <p class="text-muted-foreground">{{ __('Check your internet connection and try again. If it keeps failing, download the new version and install it over this one.') }}</p>
                    @if ($state['error'])
                        <details class="text-muted-foreground">
                            <summary class="cursor-pointer">{{ __('Details') }}</summary>
                            <p class="mt-2 break-words font-mono text-xs">{{ Str::limit($state['error'], 500) }}</p>
                        </details>
                    @endif
                    @break
                @default
                    <p>{{ __('LineLedger looks for a new version each time it opens.') }}</p>
            @endswitch

            <flux:error name="update" />

            @if (Auth::user()?->site_admin && ! UpdateState::working($state['status']))
                @if ($state['status'] === UpdateState::AVAILABLE)
                    <flux:button size="sm" variant="primary" icon="arrow-down-tray" wire:click="download" data-test="update-download">{{ __('Download update') }}</flux:button>
                @elseif ($state['status'] === UpdateState::READY)
                    <flux:button size="sm" variant="primary" icon="arrow-path" wire:click="install" data-test="update-install">{{ __('Restart and update') }}</flux:button>
                @else
                    <flux:button size="sm" icon="arrow-path" wire:click="check" data-test="update-check">{{ __('Check for updates') }}</flux:button>
                @endif
            @endif
        </div>
    @endif
</div>

@if (filled(config('desktop.data_path')))
    <div class="space-y-3" data-test="desktop-data-folder">
        <flux:heading size="sm" level="2">{{ __('Where your books are') }}</flux:heading>
        <flux:text size="sm">{{ __('Your books, attachments and backups are in this folder. Updating LineLedger doesn’t replace it.') }}</flux:text>
        <pre class="overflow-x-auto rounded bg-muted p-4 text-sm"><code>{{ config('desktop.data_path') }}</code></pre>
        <flux:text size="sm">{{ __('To back up everything, quit LineLedger and copy the whole folder. Without its app.key file, encrypted details such as social insurance numbers can’t be read.') }}</flux:text>
        <flux:button size="sm" icon="folder-open" wire:click="showDataFolder" data-test="show-data-folder">{{ __('Show my data folder') }}</flux:button>
    </div>
@endif
</div>
