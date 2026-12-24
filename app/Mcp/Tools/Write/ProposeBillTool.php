<?php

namespace App\Mcp\Tools\Write;

use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Mcp\Concerns\ProposesWrites;
use App\Models\Account;
use App\Models\TaxCode;
use App\Services\Posting\DocumentCurrencyGuard;
use App\Services\Posting\TaxCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Proposes a vendor bill (accounts payable). Validates the vendor, line accounts,
 * and amounts read-only, stages the payload, and returns a token — writing
 * NOTHING. Confirm to create (and, unless post=false, post) the bill through the
 * real SaveBill action + BillPoster.
 */
class ProposeBillTool extends Tool
{
    use ProposesWrites;

    protected string $title = 'Propose Bill';

    protected string $description = 'Stage a new vendor bill for confirmation. Provide a "vendor" (name or id), a "bill_date" (YYYY-MM-DD), and "lines" (each with an expense/asset "account" name/code, a "quantity", and a "unit_price" in dollars; optional "description" and "tax_code_id"). Optional: "vendor_reference", "due_date", "memo", and "post" (default true — false creates a draft). This tool only proposes: it returns a token and a preview and writes nothing. Call the confirm-proposal tool with the token to commit. Line accounts must be ordinary expense/asset accounts — Accounts Payable and other system/control accounts are rejected.';

    public function handle(Request $request): Response
    {
        if ($denied = $this->requireAgenticWritesEnabled()) {
            return $denied;
        }
        if ($denied = $this->requireAbility('bills:write')) {
            return $denied;
        }
        if ($denied = $this->requirePermission(Activity::Bills, PermissionAction::Create)) {
            return $denied;
        }

        $contact = $this->resolveContact((string) ($request->get('contact_id') ?? $request->get('vendor')), 'vendor');
        if (is_string($contact)) {
            return Response::error($contact);
        }

        $billDate = $request->get('bill_date');
        if (! is_string($billDate) || $billDate === '') {
            return Response::error('A "bill_date" (YYYY-MM-DD) is required.');
        }

        $currency = $request->get('currency') ?: null;
        $otherCurrency = app(DocumentCurrencyGuard::class)->contactRefusal($this->company(), $contact, $currency);
        if ($otherCurrency !== null) {
            return Response::error($otherCurrency);
        }

        $rawLines = $request->get('lines');
        if (! is_array($rawLines) || $rawLines === []) {
            return Response::error('At least one line is required.');
        }

        $accounts = [];
        $taxCodes = [];
        $dataLines = [];

        foreach (array_values($rawLines) as $i => $line) {
            $lineNo = $i + 1;
            $account = $this->resolveAccount($line['account'] ?? $line['account_id'] ?? null);
            $accounts[$lineNo] = $account;

            $unitCents = $this->toCents($line['unit_price'] ?? null, $line['unit_price_cents'] ?? null);
            if ($unitCents === null) {
                return Response::error("Line {$lineNo}: a numeric \"unit_price\" is required.");
            }

            $taxCode = $this->resolveTaxCode($line['tax_code_id'] ?? null, $lineNo);
            if (is_string($taxCode)) {
                return Response::error($taxCode);
            }
            $taxCodes[] = $taxCode;

            $dataLines[] = [
                'account_id' => $account?->id,
                'description' => $this->textArgument($line['description'] ?? null),
                'quantity' => (string) ($line['quantity'] ?? 1),
                'unit_price_cents' => $unitCents,
                'tax_code_id' => $taxCode?->id,
            ];
        }

        if ($denied = $this->rejectSystemAccounts($accounts)) {
            return $denied;
        }

        // The same calculation SaveBill makes on confirm.
        $amounts = array_map(fn (array $line, ?TaxCode $taxCode): array => Arr::only(
            app(TaxCalculator::class)->line($line['quantity'], $line['unit_price_cents'], $taxCode),
            ['subtotal_cents', 'tax_cents'],
        ), $dataLines, $taxCodes);

        $dueDate = $this->dueDateArgument($request->get('due_date'), CarbonImmutable::parse($billDate));
        if ($dueDate instanceof Response) {
            return $dueDate;
        }

        $post = $request->get('post', true) !== false;

        $payload = [
            'contact_id' => $contact->id,
            'currency_code' => $currency,
            'bill_type' => 'vendor',
            'bill_date' => CarbonImmutable::parse($billDate)->toDateString(),
            'vendor_reference' => $this->textArgument($request->get('vendor_reference')),
            'due_date' => $dueDate,
            'memo' => $this->textArgument($request->get('memo')),
            'lines' => $dataLines,
            '_post' => $post,
            '_total_cents' => array_sum(array_column($amounts, 'subtotal_cents')) + array_sum(array_column($amounts, 'tax_cents')),
            '_currency' => $this->currencyCode($contact->currency_code),
        ];

        $preview = [
            'PROPOSED BILL'.($post ? ' (will be posted on confirm)' : ' (draft only)'),
            "Vendor: {$contact->display_name}",
            "Bill date: {$payload['bill_date']}",
            "Due date: {$payload['due_date']}",
            ...$this->previewTexts(['Vendor reference' => $payload['vendor_reference'], 'Memo' => $payload['memo']]),
            ...$this->previewAmounts(array_map(
                fn (array $line, array $amount, ?Account $account): array => [...$line, ...$amount, 'account' => $account],
                $dataLines, $amounts, $accounts,
            ), $contact->currency_code),
        ];

        if ($post && ($warning = $this->lockWarning(CarbonImmutable::parse($billDate)))) {
            $preview[] = $warning;
        }

        return $this->stageProposal('bill', $payload, $preview);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'vendor' => $schema->string()->description('The vendor name or id to bill.'),
            'contact_id' => $schema->integer()->description('The vendor contact id (alternative to "vendor").'),
            'bill_date' => $schema->string()->description('Bill date, ISO YYYY-MM-DD.'),
            'vendor_reference' => $schema->string()->description("Optional vendor's invoice/reference number."),
            'due_date' => $schema->string()->description('Optional due date, ISO YYYY-MM-DD.'),
            'currency' => $schema->string()->description('The ISO code of the currency the amounts are in, such as CAD, whenever it is known. A bill is always in the vendor\'s own currency, so any other is refused.'),
            'memo' => $schema->string()->description('Optional internal memo.'),
            'post' => $schema->boolean()->description('Post the bill to the ledger on confirm (default true). False creates a draft.'),
            'lines' => $schema->array()->items(
                $schema->object([
                    'account' => $schema->string()->description('Expense/asset account name or code for this line.'),
                    'description' => $schema->string()->description('Line description.'),
                    'quantity' => $schema->number()->description('Quantity (default 1).'),
                    'unit_price' => $schema->number()->description('Unit price in dollars.'),
                    'tax_code_id' => $schema->integer()->description('Optional tax code id.'),
                ])
            )->description('The bill line items.'),
        ];
    }
}
