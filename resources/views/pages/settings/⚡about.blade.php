<?php

use App\Services\Updates\ReleaseChecker;
use App\Support\AppVersion;
use App\Support\Desktop\Desktop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('About')] class extends Component {
    /**
     * Runs once the page is on screen, so a slow GitHub never holds it up.
     */
    public function loadReleases(ReleaseChecker $checker): void
    {
        $checker->check();
        unset($this->releases);
    }

    public function checkAgain(ReleaseChecker $checker): void
    {
        abort_unless($this->isSiteAdmin(), 403);

        // GitHub allows 60 unauthenticated requests an hour, and a check makes two.
        RateLimiter::attempt('update-check', 5, fn () => $checker->check(fresh: true), 600);
        unset($this->releases);
    }

    public function isSiteAdmin(): bool
    {
        return (bool) Auth::user()?->site_admin;
    }

    /**
     * @return array{stable: array{version: string, published_at: string|null}|null, next: array{version: string, published_at: string|null}|null, checked_at: string}|null
     */
    #[Computed]
    public function releases(): ?array
    {
        return app(ReleaseChecker::class)->cached();
    }

    /**
     * The newest version on this install's own channel, when it is newer than the running one.
     */
    #[Computed]
    public function update(): ?string
    {
        $newest = $this->releases[AppVersion::channel()]['version'] ?? null;

        return $newest !== null && version_compare($newest, AppVersion::current(), '>') ? $newest : null;
    }

    /**
     * What a bug report needs to say about the server.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function systemDetails(): array
    {
        $database = DB::connection();

        return [
            'LineLedger' => AppVersion::current().' ('.AppVersion::channel().')',
            ...(Desktop::enabled() && config('desktop.version') ? ['Desktop' => config('desktop.version')] : []),
            'PHP' => PHP_VERSION,
            $database->getDriverTitle() => $database->getServerVersion(),
        ];
    }

    /**
     * The update instructions to open on: a container is a Droplet when the
     * `lineledger` command has set its channel, and plain Docker otherwise.
     */
    public function setup(): string
    {
        if (! is_file('/.dockerenv')) {
            return 'forge';
        }

        return config('version.channel') === null ? 'docker' : 'droplet';
    }

    public function releaseDate(?string $publishedAt): ?string
    {
        if ($publishedAt === null) {
            return null;
        }

        $timezone = Auth::user()?->currentCompany?->timezone ?: config('app.timezone');

        return CarbonImmutable::parse($publishedAt)->setTimezone($timezone)->isoFormat('LL');
    }
}; ?>

@php
    // The desktop app has its own updater, and its own feed to compare with.
    $desktop = Desktop::enabled();
    $checksForUpdates = ! $desktop && app(ReleaseChecker::class)->enabled();
    $releases = $this->releases;
    $update = $this->update;
    $channel = AppVersion::channel();
    $target = $update ?? AppVersion::current();
@endphp

<section class="w-full" @if ($checksForUpdates && $releases === null) wire:init="loadReleases" @endif>
    @include('partials.settings-heading')

    <x-pages::settings.layout
        :heading="__('About')"
        :subheading="__('Your software version and available updates')"
        contentClass="max-w-2xl"
    >
        <div class="space-y-8">
            <div class="space-y-3">
                <flux:heading size="sm" level="2">{{ __('This install') }}</flux:heading>

                <div class="rounded-lg border border-border p-4">
                    <dl class="grid grid-cols-[auto_1fr] items-center gap-x-6 gap-y-2 text-sm">
                        <dt class="text-muted-foreground">{{ __('Version') }}</dt>
                        <dd class="flex flex-wrap items-center gap-2">
                            <span class="font-medium" data-test="about-version">{{ AppVersion::current() }}</span>

                            @if ($checksForUpdates)
                                @if ($releases === null)
                                    <flux:badge size="sm">{{ __('Checking for updates…') }}</flux:badge>
                                @elseif ($update !== null)
                                    <flux:badge size="sm" color="amber" as="a" href="{{ AppVersion::releaseUrl($update) }}" target="_blank" rel="noopener" data-test="about-update-available">
                                        {{ __('Update available: :version', ['version' => $update]) }}
                                    </flux:badge>
                                @elseif ($releases[$channel] === null)
                                    <flux:badge size="sm" data-test="about-check-failed">{{ __('Couldn’t check for updates') }}</flux:badge>
                                @else
                                    <flux:badge size="sm" color="green" icon="check" data-test="about-up-to-date">{{ __('Up to date') }}</flux:badge>
                                @endif
                            @endif
                        </dd>

                        @if ($desktop && config('desktop.version'))
                            <dt class="text-muted-foreground">{{ __('Desktop build') }}</dt>
                            <dd data-test="about-desktop-build">{{ config('desktop.version') }}</dd>
                        @endif

                        <dt class="text-muted-foreground">{{ __('Released') }}</dt>
                        <dd>{{ CarbonImmutable::parse(config('version.released'))->isoFormat('LL') }}</dd>

                        <dt class="text-muted-foreground">{{ __('Channel') }}</dt>
                        <dd>{{ $channel === 'next' ? __('Next (includes release candidates)') : __('Stable') }}</dd>
                    </dl>

                    <flux:link href="{{ AppVersion::changelogUrl() }}" target="_blank" rel="noopener" class="mt-4 inline-block text-sm" data-test="about-changelog">
                        {{ __('What’s new in this version') }}
                        <flux:icon.arrow-up-right class="ml-0.5 inline size-3.5" />
                    </flux:link>
                </div>
            </div>

            @if ($checksForUpdates)
                <div class="space-y-3" data-test="about-releases">
                    <flux:heading size="sm" level="2">{{ __('Newest releases') }}</flux:heading>

                    <div class="divide-y divide-border rounded-lg border border-border">
                        @foreach (['stable' => __('Stable'), 'next' => __('Next')] as $key => $label)
                            @php
                                $release = $releases[$key] ?? null;
                            @endphp
                            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-3 text-sm" wire:key="release-{{ $key }}">
                                <div class="w-32">
                                    {{ $label }}
                                    <span class="text-muted-foreground">({{ $key === 'stable' ? 'main' : 'next' }})</span>
                                </div>

                                @if ($release !== null)
                                    <div class="flex-1">
                                        <span class="font-medium">{{ $release['version'] }}</span>
                                        <span class="ms-2 text-muted-foreground">{{ $this->releaseDate($release['published_at']) }}</span>
                                    </div>
                                    <flux:link href="{{ AppVersion::releaseUrl($release['version']) }}" target="_blank" rel="noopener">
                                        {{ __('Release notes') }}
                                        <flux:icon.arrow-up-right class="ml-0.5 inline size-3.5" />
                                    </flux:link>
                                @else
                                    <div class="flex-1 text-muted-foreground">{{ $releases === null ? __('Checking…') : __('Couldn’t reach GitHub') }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    <div class="flex min-h-8 flex-wrap items-center justify-between gap-3">
                        <flux:text size="sm">
                            @if ($releases !== null)
                                {{ __('Checked :time', ['time' => CarbonImmutable::parse($releases['checked_at'])->diffForHumans()]) }}
                            @endif
                        </flux:text>

                        @if ($this->isSiteAdmin())
                            <flux:button size="sm" icon="arrow-path" wire:click="checkAgain" data-test="about-check-again">{{ __('Check again') }}</flux:button>
                        @endif
                    </div>
                </div>
            @endif

            @if ($desktop)
                <livewire:pages::desktop.updates />
            @endif

            @if ($this->isSiteAdmin() && ! $desktop)
                <div class="flex flex-col items-stretch gap-3" x-data="{ setup: @js($this->setup()) }" data-test="about-how-to-update">
                    <flux:heading size="sm" level="2">{{ __('How to update') }}</flux:heading>
                    <flux:text size="sm">{{ __('Updates run on the server, not from this page. Read the upgrade guide first, then follow the steps for your setup.') }}</flux:text>

                    <flux:radio.group variant="segmented" size="sm" x-model="setup" :aria-label="__('Your setup')">
                        <flux:radio value="forge">Forge</flux:radio>
                        <flux:radio value="docker">Docker</flux:radio>
                        <flux:radio value="droplet">Droplet</flux:radio>
                    </flux:radio.group>

                    <div x-show="setup === 'forge'" x-cloak class="space-y-3">
                        <ol class="list-decimal space-y-1 ps-5 text-sm">
                            <li>{{ __('Back up the database, the storage folder and the .env file.') }}</li>
                            <li>{{ __('In Forge, open the site and select Deploy Now. It deploys the newest code on the site’s branch.') }}</li>
                            <li>{{ __('From the site folder, check the result:') }}</li>
                        </ol>
                        <pre class="overflow-x-auto rounded bg-muted p-4 text-sm"><code>php artisan app:upgrade --verify</code></pre>
                    </div>

                    <div x-show="setup === 'docker'" x-cloak class="space-y-3">
                        <flux:text size="sm">{{ __('Run these in the folder that holds docker-compose.yml. The first command makes the backup.') }}</flux:text>
                        <pre class="overflow-x-auto rounded bg-muted p-4 text-sm"><code>./backup.sh
# .env: LINELEDGER_VERSION={{ $target }}
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify</code></pre>
                    </div>

                    <div x-show="setup === 'droplet'" x-cloak class="space-y-3">
                        <flux:text size="sm">{{ __('Run this on the Droplet. It makes a backup, then moves to the newest release on your channel.') }}</flux:text>
                        <pre class="overflow-x-auto rounded bg-muted p-4 text-sm"><code>lineledger upgrade</code></pre>
                    </div>

                    <flux:link href="{{ AppVersion::upgradeGuideUrl($target) }}" target="_blank" rel="noopener" class="self-start text-sm">
                        {{ __('Upgrade guide') }}
                        <flux:icon.arrow-up-right class="ml-0.5 inline size-3.5" />
                    </flux:link>
                </div>
            @endif

            @if ($this->isSiteAdmin())
                <div
                    class="space-y-3"
                    data-test="about-system-details"
                    x-data="{
                        result: '',
                        async copy() {
                            try {
                                await navigator.clipboard.writeText(this.$refs.details.textContent.trim());
                                this.result = 'copied';
                            } catch (e) {
                                {{-- Browsers refuse the clipboard on plain HTTP. --}}
                                window.getSelection().selectAllChildren(this.$refs.details);
                                this.result = 'selected';
                            }
                            setTimeout(() => this.result = '', 4000);
                        },
                    }"
                >
                    <flux:heading size="sm" level="2">{{ __('System details') }}</flux:heading>
                    <pre x-ref="details" class="overflow-x-auto rounded bg-muted p-4 text-sm">@foreach ($this->systemDetails as $name => $value){{ $name }}: {{ $value }}{{ "\n" }}@endforeach</pre>

                    <div class="flex flex-wrap items-center gap-3">
                        <flux:button size="sm" icon="clipboard-document" x-on:click="copy()">{{ __('Copy details') }}</flux:button>
                        <span role="status" class="text-sm text-muted-foreground">
                            <span x-show="result === 'copied'" x-cloak>{{ __('Copied') }}</span>
                            <span x-show="result === 'selected'" x-cloak>{{ __('Selected. Copy it with your keyboard.') }}</span>
                        </span>
                    </div>
                </div>
            @endif

            <div class="space-y-3">
                <flux:heading size="sm" level="2">{{ __('Help') }}</flux:heading>

                <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                    <flux:link :href="route('docs.getting-started')" wire:navigate>{{ __('Documentation') }}</flux:link>
                    @if (config('support.enabled'))
                        <flux:link :href="route('support.index')" wire:navigate>{{ __('Support') }}</flux:link>
                    @endif
                    <flux:link href="{{ AppVersion::repositoryUrl() }}" target="_blank" rel="noopener">
                        {{ __('Source code') }}
                        <flux:icon.arrow-up-right class="ml-0.5 inline size-3.5" />
                    </flux:link>
                    <flux:link href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener">
                        {{ __('Licence (AGPL-3.0)') }}
                        <flux:icon.arrow-up-right class="ml-0.5 inline size-3.5" />
                    </flux:link>
                </div>
            </div>
        </div>
    </x-pages::settings.layout>
</section>
