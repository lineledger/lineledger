<?php

namespace App\Support\Access;

use App\Enums\Activity;
use App\Enums\DocumentLineType;
use App\Enums\PermissionAction;
use App\Exceptions\Api\ProblemException;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Services\Access\PermissionResolver;
use App\Support\Api\ProblemType;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * An invoice's Payment lines record customer payments when it posts, so they
 * follow the permissions on payments received, not only those on invoices:
 * adding one needs Create, changing one Modify and removing one Delete. An API
 * key also needs its own receipts:write scope. SaveInvoice asks for every
 * invoice it saves, drafts included, whichever page, route or tool it came from.
 *
 * The lines sent are compared with the saved ones, so the rest of an invoice can
 * be edited by someone who may not touch its payments. Its customer, date and
 * exchange rate are the payment's too, so while a Payment line stays on the
 * invoice they need Modify. Voiding or deleting the whole invoice doesn't come here.
 */
final class PaymentLineAccess
{
    private const string SCOPE = 'receipts:write';

    /**
     * Whether whoever is saving may take the action. Work nobody is signed in
     * for (a schedule, an import, a console command) isn't limited.
     */
    public static function allows(PermissionAction $action): bool
    {
        $key = self::apiKey();

        if ($key !== null && ! $key->hasAbility(self::SCOPE)) {
            return false;
        }

        $permissions = self::permissions($key);

        return $permissions === null || $permissions->allows(Activity::Receipts, $action);
    }

    /**
     * Refuse the lines about to be saved on an invoice unless whoever is saving
     * may make the changes they make to its payments. Returns the lines to save:
     * a payment that stays as it was keeps the account it was saved with when
     * the person may not change payments, even if its item has another by now.
     *
     * @param  iterable<int, InvoiceLine>  $saved  the invoice's lines before this save
     * @param  list<array<string, mixed>>  $rows  as SalesLineBuilder::build() returns them
     * @param  bool  $headerChanged  see headerChanges()
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException|ProblemException
     */
    public static function ensureMayApply(iterable $saved, array $rows, bool $headerChanged): array
    {
        $isPayment = fn (mixed $type): bool => DocumentLineType::fromLine($type) === DocumentLineType::Payment;

        /** @var array<string, list<InvoiceLine>> $unmatched */
        $unmatched = [];
        $removed = 0;

        foreach ($saved as $line) {
            if ($isPayment($line->line_type)) {
                $unmatched[self::lineKey($line->item_id, $line->unit_price_cents)][] = $line;
                $removed++;
            }
        }

        $added = 0;
        $kept = 0;
        $mayModify = self::allows(PermissionAction::Modify);

        foreach ($rows as $index => $row) {
            if (! $isPayment($row['line_type'])) {
                continue;
            }

            $key = self::lineKey($row['item_id'], $row['unit_price_cents']);
            $same = isset($unmatched[$key]) ? array_shift($unmatched[$key]) : null;

            if ($same === null) {
                $added++;

                continue;
            }

            $kept++;
            $removed--;

            if (! $mayModify) {
                $rows[$index]['account_id'] = $same->account_id;
            }
        }

        // A line gone and another in its place is a payment changed.
        $changed = min($added, $removed);

        if ($added > $changed) {
            self::ensure(PermissionAction::Create);
        }

        if ($removed > $changed) {
            self::ensure(PermissionAction::Delete);
        }

        if ($changed > 0) {
            self::ensure(PermissionAction::Modify);
        }

        if ($kept > 0 && $headerChanged) {
            self::ensure(PermissionAction::Modify, header: true);
        }

        return $rows;
    }

    /**
     * Whether a save changes what the invoice's payments take from its header:
     * the customer, the date and the exchange rate. A rate not saved yet isn't
     * one that changes.
     *
     * @param  array<string, mixed>  $header
     */
    public static function headerChanges(Invoice $invoice, array $header): bool
    {
        $rate = $invoice->getAttribute('fx_rate');

        return (int) $invoice->contact_id !== (int) $header['contact_id']
            || $invoice->invoice_date?->toDateString() !== $header['invoice_date']
            || ($rate !== null && array_key_exists('fx_rate', $header) && abs((float) $rate - (float) $header['fx_rate']) > 1e-9);
    }

    /**
     * @throws ValidationException|ProblemException
     */
    private static function ensure(PermissionAction $action, bool $header = false): void
    {
        if (self::allows($action)) {
            return;
        }

        $key = self::apiKey();

        if ($key === null) {
            throw ValidationException::withMessages(['lines' => match (true) {
                $header => __('This invoice has a payment line, and your role can’t change payments, so its customer, date and exchange rate must stay as they are. Ask someone who can change payments.'),
                $action === PermissionAction::Create => __('Your role can’t record payments, so it can’t add a payment line. Remove the line, or ask someone who can record payments.'),
                $action === PermissionAction::Delete => __('Your role can’t delete payments, so the payment line must stay on this invoice. Ask someone who can delete payments.'),
                default => __('Your role can’t change payments, so the payment line must stay as it was. Ask someone who can change payments.'),
            }]);
        }

        $what = match (true) {
            $header => 'changing the customer, date or exchange rate of an invoice with a payment line',
            $action === PermissionAction::Create => 'adding a payment line to an invoice',
            $action === PermissionAction::Delete => 'removing a payment line from an invoice',
            default => 'changing a payment line on an invoice',
        };

        if (! $key->hasAbility(self::SCOPE)) {
            throw new ProblemException(ProblemType::InsufficientScope, 'This API key is not permitted to perform the "'.self::SCOPE.'" action, which '.$what.' needs.');
        }

        throw new ProblemException(
            ProblemType::InsufficientPermission,
            'The person who created this API key may not do this in the organization: '.new Requirement(Activity::Receipts, $action).', which '.$what.' needs.',
        );
    }

    private static function lineKey(mixed $itemId, mixed $cents): string
    {
        return ((int) $itemId).':'.abs((int) $cents);
    }

    /**
     * What the API key's creator, or the signed-in member, may do. Null for
     * nobody: a key with no recorded creator has only its scopes as a limit.
     */
    private static function permissions(?CompanyApiKey $key): ?PermissionSet
    {
        $company = app()->bound('current_company') ? app('current_company') : null;

        if (! $company instanceof Company) {
            return null;
        }

        if ($key !== null) {
            return app(PermissionResolver::class)->forApiKey($key, $company);
        }

        // The guard the request signed in with: the web app's, or an MCP
        // connection's. A customer in the portal is a Contact, not a User.
        $user = Auth::user();

        return $user instanceof User ? $user->permissions($company) : null;
    }

    private static function apiKey(): ?CompanyApiKey
    {
        $key = app()->bound('current_api_key') ? app('current_api_key') : null;

        return $key instanceof CompanyApiKey ? $key : null;
    }
}
