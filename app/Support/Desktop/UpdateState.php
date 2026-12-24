<?php

namespace App\Support\Desktop;

use Illuminate\Support\Facades\Cache;

/**
 * How far the desktop app's update has got. The updater runs outside PHP and
 * reports through events, so what it last said is kept here for About to read.
 */
final class UpdateState
{
    public const IDLE = 'idle';

    public const CHECKING = 'checking';

    public const CURRENT = 'current';

    public const AVAILABLE = 'available';

    public const DOWNLOADING = 'downloading';

    public const READY = 'ready';

    public const INSTALLING = 'installing';

    public const FAILED = 'failed';

    private const KEY = 'desktop.update';

    /** Without a word from the updater for this long, it isn't coming. */
    private const SILENCE_SECONDS = 120;

    /**
     * @return array{status: string, version: string|null, percent: int, error: string|null, at: int}
     */
    public static function get(): array
    {
        $state = [
            'status' => self::IDLE, 'version' => null, 'percent' => 0, 'error' => null, 'at' => 0,
            ...(array) Cache::get(self::KEY, []),
        ];

        if (self::working($state['status']) && now()->timestamp - $state['at'] > self::SILENCE_SECONDS) {
            $state['status'] = self::FAILED;
        }

        return $state;
    }

    public static function set(string $status, ?string $version = null, int $percent = 0, ?string $error = null): void
    {
        Cache::forever(self::KEY, [
            'status' => $status,
            // Progress and failure reports don't repeat which version it is.
            'version' => $version ?? self::get()['version'],
            'percent' => $percent,
            'error' => $error,
            'at' => now()->timestamp,
        ]);
    }

    public static function reset(): void
    {
        Cache::forget(self::KEY);
    }

    public static function working(string $status): bool
    {
        return in_array($status, [self::CHECKING, self::DOWNLOADING, self::INSTALLING], true);
    }
}
