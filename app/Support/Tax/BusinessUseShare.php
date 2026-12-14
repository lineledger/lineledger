<?php

namespace App\Support\Tax;

use App\Enums\AccountType;
use App\Enums\ItemType;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Item;

/**
 * The business share of a mixed-use expense: a home phone used 60% for work
 * books 60% of its receipt, and claims 60% of its sales tax as input tax credit
 * (CRA: ITC = tax paid × business-use %). The personal share is never booked.
 *
 * A line keeps what the receipt says (its pre-tax amount, its taxes as computed
 * or typed) and stores the business share of each in its posting columns, so the
 * posters, which read those columns, prorate the expense, the ITC and the
 * payment or payable leg without knowing about it.
 *
 * Percents are decimal strings with two places ("60.00"); null means 100%, not
 * tracked. All arithmetic is bcmath on integer cents, rounded half up.
 */
final class BusinessUseShare
{
    /**
     * A typed percent as stored: null when blank or 100 (the whole amount is
     * business), else the value to two places. Throws when it is out of range,
     * so an API or form value that slipped past validation never posts.
     */
    public static function normalize(mixed $percent): ?string
    {
        if ($percent === null || $percent === '' || $percent === false) {
            return null;
        }

        $value = trim((string) $percent);

        if (! is_numeric($value)) {
            throw new PostingValidationException(__('Business use must be a percentage between 0.01 and 100.'));
        }

        $value = bcadd($value, '0', 2);

        if (bccomp($value, '0', 2) <= 0 || bccomp($value, '100', 2) > 0) {
            throw new PostingValidationException(__('Business use must be a percentage between 0.01 and 100.'));
        }

        return bccomp($value, '100', 2) === 0 ? null : $value;
    }

    /**
     * Like {@see normalize()}, but an invalid value counts as untracked rather
     * than throwing: for previews in a form while the user is still typing.
     */
    public static function tryNormalize(mixed $percent): ?string
    {
        try {
            return self::normalize($percent);
        } catch (PostingValidationException) {
            return null;
        }
    }

    /**
     * The business share of an amount in cents, rounded half away from zero.
     * A null percent is 100%.
     */
    public static function of(int $cents, ?string $percent): int
    {
        if ($percent === null) {
            return $cents;
        }

        $scaled = bcdiv(bcmul((string) $cents, $percent, 4), '100', 4);

        return (int) bcadd($scaled, str_starts_with($scaled, '-') ? '-0.5' : '0.5', 0);
    }

    /**
     * The percent for display, without trailing zeros: "60", "33.33", "12.5".
     */
    public static function label(?string $percent): string
    {
        if ($percent === null) {
            return '100';
        }

        return rtrim(rtrim(bcadd($percent, '0', 2), '0'), '.');
    }

    /**
     * Whether an account can carry a business-use share: Expense accounts only.
     * The personal share of an asset or a payable means nothing.
     */
    public static function appliesToAccount(int|string|null $accountId): bool
    {
        if (! $accountId) {
            return false;
        }

        return Account::query()->whereKey($accountId)->value('type') === AccountType::Expense;
    }

    /**
     * Refuses a percent on a line whose account is not an Expense account.
     */
    public static function assertAccount(?string $percent, int|string|null $accountId): void
    {
        if ($percent !== null && ! self::appliesToAccount($accountId)) {
            throw new PostingValidationException(__('Business use applies to expense accounts only.'));
        }
    }

    /**
     * Refuses a percent on a bill line for a stocked item: its cost is the
     * inventory's, not a mixed-use expense.
     */
    public static function assertNotStockItem(?string $percent, int|string|null $itemId): void
    {
        if ($percent === null || ! $itemId) {
            return;
        }

        $type = Item::query()->whereKey($itemId)->value('type');

        if ($type instanceof ItemType && $type->tracksInventory()) {
            throw new PostingValidationException(__('Business use does not apply to inventory items.'));
        }
    }
}
