<?php

namespace App\Support\Sso;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * One trip to the identity provider, remembered in the session between leaving
 * and coming back. Its state, nonce and PKCE verifier work once: taking an
 * attempt removes it. A few may be open together (several tabs).
 */
final readonly class SsoAttempt
{
    private const SESSION_KEY = 'sso.attempts';

    private const LIFETIME_SECONDS = 600;

    private const MAX_OPEN = 5;

    private function __construct(
        public string $state,
        public string $nonce,
        public string $verifier,
        public SsoPurpose $purpose,
        public ?int $userId,
        public bool $inTab,
        public int $startedAt,
    ) {}

    /**
     * @param  int|null  $userId  who is signed in, for an attempt about their own account
     * @param  bool  $inTab  opened in a tab of its own, beside the page that asked
     */
    public static function start(Session $session, SsoPurpose $purpose, ?int $userId = null, bool $inTab = false): self
    {
        $attempt = new self(Str::random(40), Str::random(40), Str::random(64), $purpose, $userId, $inTab, (int) now()->timestamp);

        $session->put(self::SESSION_KEY, array_slice([
            ...self::open($session),
            $attempt->state => [
                'nonce' => $attempt->nonce,
                'verifier' => $attempt->verifier,
                'purpose' => $purpose->value,
                'user_id' => $userId,
                'in_tab' => $inTab,
                'started_at' => $attempt->startedAt,
            ],
        ], -self::MAX_OPEN, preserve_keys: true));

        return $attempt;
    }

    /** The attempt the provider is answering, or null when this browser didn't start it or it's too old. */
    public static function take(Session $session, mixed $state): ?self
    {
        $open = self::open($session);

        if (! is_string($state) || ! isset($open[$state])) {
            return null;
        }

        $found = $open[$state];
        unset($open[$state]);
        $session->put(self::SESSION_KEY, $open);

        return new self(
            $state,
            $found['nonce'],
            $found['verifier'],
            SsoPurpose::from($found['purpose']),
            $found['user_id'],
            $found['in_tab'],
            $found['started_at'],
        );
    }

    public function challenge(): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @return array<string, array{nonce: string, verifier: string, purpose: string, user_id: ?int, in_tab: bool, started_at: int}>
     */
    private static function open(Session $session): array
    {
        return array_filter(
            (array) $session->get(self::SESSION_KEY, []),
            fn (array $attempt): bool => now()->timestamp - $attempt['started_at'] < self::LIFETIME_SECONDS,
        );
    }
}
