<?php

namespace App\Support\Mail;

use Illuminate\Validation\ValidationException;

/**
 * The addresses a member types into an email form. One message goes to at most
 * MAX people, To, CC and BCC together: a document goes to the people it
 * concerns, and a longer list would make the form a bulk mailer.
 */
final class Recipients
{
    public const MAX = 10;

    /**
     * A comma-separated address field as a validated, de-duplicated list,
     * failing the given field if any address is malformed.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function parse(?string $raw, string $field): array
    {
        $emails = collect(explode(',', (string) $raw))
            ->map(fn (string $email): string => trim($email))
            ->filter()
            ->unique(fn (string $email): string => mb_strtolower($email))
            ->values();

        foreach ($emails as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages([$field => __(':email is not a valid email address.', ['email' => $email])]);
            }
        }

        return $emails->all();
    }

    /**
     * The CC list with $emails added, but for any the message already goes to,
     * whatever the capitals.
     *
     * @param  list<string>  $emails
     * @param  list<string>  $cc
     * @param  array<int, string>  ...$others  The To and BCC lists.
     * @return list<string>
     */
    public static function withCopiesTo(array $emails, array $cc, array ...$others): array
    {
        $already = array_map(mb_strtolower(...), array_merge($cc, ...array_values($others)));

        foreach ($emails as $email) {
            if (! in_array(mb_strtolower($email), $already, true)) {
                $cc[] = $email;
                $already[] = mb_strtolower($email);
            }
        }

        return $cc;
    }

    /**
     * @param  array<int, string>  ...$lists
     *
     * @throws ValidationException
     */
    public static function ensureWithinLimit(string $field, array ...$lists): void
    {
        if (array_sum(array_map(count(...), $lists)) > self::MAX) {
            throw ValidationException::withMessages([
                $field => __('Send to at most :max addresses at a time, counting CC and BCC.', ['max' => self::MAX]),
            ]);
        }
    }
}
