<?php

namespace App\Support\Search;

use App\Support\Translation\StatusCopy;
use BackedEnum;

/**
 * A document status as a search result shows it: the translated word and a
 * badge colour, the same palette the list pages use.
 */
final class StatusBadge
{
    /**
     * @return array{0: string, 1: string} [label, colour]
     */
    public static function for(BackedEnum|string|null $status): array
    {
        $value = $status instanceof BackedEnum ? (string) $status->value : (string) $status;

        return match ($value) {
            'draft' => [__('Draft'), 'amber'],
            'posted' => [__('Posted'), 'green'],
            'partial' => [__('Partial'), 'indigo'],
            'paid' => [__('Paid'), 'green'],
            'void' => [is_object($status) && method_exists($status, 'label') ? $status->label() : StatusCopy::void(), 'zinc'],
            'filed' => [__('Filed'), 'green'],
            'open' => [__('Open'), 'blue'],
            'closed' => [__('Closed'), 'zinc'],
            'cancelled' => [__('Cancelled'), 'zinc'],
            'pending' => [__('Pending'), 'amber'],
            'accepted' => [__('Accepted'), 'green'],
            'rejected' => [__('Rejected'), 'red'],
            'converted' => [__('Converted'), 'indigo'],
            'expired' => [__('Expired'), 'zinc'],
            default => [ucfirst($value), 'zinc'],
        };
    }
}
