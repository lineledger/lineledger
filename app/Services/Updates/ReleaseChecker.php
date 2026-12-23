<?php

namespace App\Services\Updates;

use App\Support\AppVersion;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks GitHub for the newest published release on each channel, by the rules
 * `lineledger upgrade` follows (docker/digitalocean/droplet/lineledger). Stable
 * is the release marked Latest; next is the highest version of any published
 * release, release candidates included.
 *
 * The request names nothing about this install, and a failure is an answer
 * ("couldn't check"), never an exception: the page works without GitHub.
 *
 * @phpstan-type Release array{version: string, published_at: string|null}
 * @phpstan-type ReleaseCheck array{stable: Release|null, next: Release|null, checked_at: string}
 */
class ReleaseChecker
{
    private const CACHE_KEY = 'updates.releases';

    private const TTL_SECONDS = 6 * 3600;

    /** After a failure, soon enough to recover but not on every page view. */
    private const FAILURE_TTL_SECONDS = 600;

    private const TIMEOUT_SECONDS = 5;

    public function enabled(): bool
    {
        return (bool) config('version.update_check');
    }

    /**
     * The last answer while it is fresh, without calling GitHub.
     *
     * @return ReleaseCheck|null
     */
    public function cached(): ?array
    {
        return $this->enabled() ? Cache::get(self::CACHE_KEY) : null;
    }

    /**
     * @return ReleaseCheck|null null when the check is switched off
     */
    public function check(bool $fresh = false): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        if (! $fresh && ($cached = $this->cached()) !== null) {
            return $cached;
        }

        $result = [
            'stable' => $this->stable(),
            'next' => $this->next(),
            'checked_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        $complete = $result['stable'] !== null && $result['next'] !== null;

        Cache::put(self::CACHE_KEY, $result, $complete ? self::TTL_SECONDS : self::FAILURE_TTL_SECONDS);

        return $result;
    }

    /**
     * @return Release|null
     */
    private function stable(): ?array
    {
        return $this->release($this->get('releases/latest'));
    }

    /**
     * @return Release|null
     */
    private function next(): ?array
    {
        $newest = null;

        foreach ($this->get('releases', ['per_page' => 100]) ?? [] as $entry) {
            $release = $this->release($entry);

            if ($release !== null && ($newest === null || version_compare($release['version'], $newest['version'], '>'))) {
                $newest = $release;
            }
        }

        return $newest;
    }

    /**
     * One of GitHub's releases, or null when it is a draft or its tag isn't a version.
     *
     * @return Release|null
     */
    private function release(mixed $entry): ?array
    {
        if (! is_array($entry) || ($entry['draft'] ?? false)) {
            return null;
        }

        $tag = $entry['tag_name'] ?? null;

        if (! is_string($tag) || preg_match(AppVersion::PATTERN, $tag) !== 1) {
            return null;
        }

        $publishedAt = $entry['published_at'] ?? null;

        return [
            'version' => ltrim($tag, 'v'),
            'published_at' => is_string($publishedAt) ? $publishedAt : null,
        ];
    }

    /**
     * @param  array<string, int>  $query
     * @return array<mixed>|null
     */
    private function get(string $path, array $query = []): ?array
    {
        try {
            $body = $this->client()->get($path, $query)->throw()->json();
        } catch (Throwable $e) {
            Log::info('The update check could not read GitHub.', ['path' => $path, 'exception' => $e->getMessage()]);

            return null;
        }

        return is_array($body) ? $body : null;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl('https://api.github.com/repos/'.AppVersion::REPOSITORY)
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::TIMEOUT_SECONDS)
            ->withUserAgent('LineLedger')
            ->accept('application/vnd.github+json');
    }
}
