<?php

namespace App\Support\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * What /admin/mail can tell about mail that never left. Invoices, statements,
 * reminders and portal links are queued notifications: the page that sends one
 * only writes a job, so a missing queue worker or an SMTP refusal inside the
 * worker never reaches the person who clicked Send. The test email on
 * /admin/mail is sent in the request, so it can pass while all of these fail.
 *
 * Read-only, and quiet on any error: a diagnostic must not break the page.
 */
final class MailQueueHealth
{
    /** A job waiting this long on the mail queue means no worker is taking jobs. */
    public const int STUCK_AFTER_SECONDS = 300;

    /**
     * Jobs on the queue mail is sent from that have been ready for
     * {@see STUCK_AFTER_SECONDS} or more and no worker has picked up. Null when
     * that can't be told: the queue is not the database driver (sync sends in
     * the request; Redis and others keep jobs elsewhere).
     */
    public static function stuckJobCount(): ?int
    {
        $connection = (string) config('queue.default');

        if (config("queue.connections.{$connection}.driver") !== 'database') {
            return null;
        }

        try {
            // available_at and reserved_at are unix timestamps: plain integer
            // comparisons, identical on MySQL and SQLite.
            return DB::connection(config("queue.connections.{$connection}.connection"))
                ->table((string) config("queue.connections.{$connection}.table", 'jobs'))
                ->where('queue', (string) config("queue.connections.{$connection}.queue", 'default'))
                ->whereNull('reserved_at')
                ->where('available_at', '<=', now()->subSeconds(self::STUCK_AFTER_SECONDS)->getTimestamp())
                ->count();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Emails whose queued job failed in the last $hours, newest first, with
     * the first line of the error (an SMTP refusal reads "553 … sender …").
     *
     * @return list<array{job: string, failed_at: string, error: string}>
     */
    public static function recentMailFailures(int $hours = 24, int $limit = 5): array
    {
        if (! str_starts_with((string) config('queue.failed.driver'), 'database')) {
            return [];
        }

        try {
            // failed_at is a plain datetime column: bind a 'Y-m-d H:i:s' string
            // so MySQL and SQLite compare it the same way (as MonitorFailedJobs).
            $rows = DB::connection(config('queue.failed.database'))
                ->table((string) config('queue.failed.table', 'failed_jobs'))
                ->where('failed_at', '>=', now()->subHours($hours)->toDateTimeString())
                ->orderByDesc('failed_at')
                ->limit(200)
                ->get(['payload', 'exception', 'failed_at']);
        } catch (Throwable) {
            return [];
        }

        $failures = [];

        foreach ($rows as $row) {
            // Decode in PHP — never a JSON predicate in WHERE (dual-DB).
            $payload = json_decode((string) $row->payload, true);
            $job = is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : '';

            if (! self::isMail($job)) {
                continue;
            }

            $failures[] = [
                'job' => class_basename($job),
                'failed_at' => (string) $row->failed_at,
                'error' => Str::limit(trim(strtok((string) $row->exception, "\n") ?: ''), 300),
            ];

            if (count($failures) >= $limit) {
                break;
            }
        }

        return $failures;
    }

    private static function isMail(string $class): bool
    {
        return $class !== ''
            && class_exists($class)
            && (is_subclass_of($class, Notification::class) || is_subclass_of($class, Mailable::class));
    }
}
