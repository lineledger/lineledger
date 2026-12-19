<?php

namespace App\Support\Connect;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * Connect requests a person has been sent here with and hasn't answered yet,
 * kept in their session under a random id. The consent screen is a Livewire
 * component, and every public property of one can be rewritten by the browser,
 * so it carries only that id: the redirect address, scopes and challenge are
 * read from here each time, and are whatever passed validation.
 *
 * A request waits 30 minutes (signing in and confirming identity can come
 * first), and a session holds the five newest.
 */
final class PendingConnectRequests
{
    public const string SESSION_KEY = 'connect.requests';

    public const int TTL_SECONDS = 1800;

    public const int MAX_PENDING = 5;

    public static function put(Session $session, ConnectRequest $request): string
    {
        $pending = self::live($session);
        $id = Str::random(40);

        $pending[$id] = $request->toArray() + ['stored_at' => now()->timestamp];

        // Newest last; the oldest make room.
        $session->put(self::SESSION_KEY, array_slice($pending, -self::MAX_PENDING, null, true));

        return $id;
    }

    public static function find(Session $session, ?string $id): ?ConnectRequest
    {
        if ($id === null || $id === '') {
            return null;
        }

        $data = self::live($session)[$id] ?? null;

        return is_array($data) ? ConnectRequest::fromArray($data) : null;
    }

    public static function forget(Session $session, string $id): void
    {
        $pending = self::live($session);
        unset($pending[$id]);

        $session->put(self::SESSION_KEY, $pending);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function live(Session $session): array
    {
        $oldest = now()->timestamp - self::TTL_SECONDS;

        return array_filter(
            (array) $session->get(self::SESSION_KEY, []),
            fn (mixed $data): bool => is_array($data) && (int) ($data['stored_at'] ?? 0) > $oldest,
        );
    }
}
