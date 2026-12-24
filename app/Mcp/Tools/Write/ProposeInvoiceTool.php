<?php

namespace App\Mcp\Tools\Write;

use App\Actions\Sales\SalesLineBuilder;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\SalesDocumentKind;
use App\Mcp\Concerns\ProposesWrites;
use App\Models\Account;
use App\Services\Posting\DocumentCurrencyGuard;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Proposes a customer invoice. Validates the customer, every line account, and the
 * amounts read-only, then stages the cents-normalized payload as a proposal and
 * returns a token — it writes NOTHING. Confirm the returned token to actually
 * create (and, unless post=false, post) the invoice through the real SaveInvoice
 * action + InvoicePoster.
 */
class ProposeInvoiceTool extends Tool
{
    use ProposesWrites;

    protected string $title = 'Propose Invoice';

    protected string $description = 'Stage a new customer invoice for confirmation. Provide a "customer" (name or id), an "invoice_date" (YYYY-MM-DD), and "lines" (each with an income "account" name/code, a "quantity", and a "unit_price" in dollars; optional "description" and "tax_code_id"). Optional: "due_date", "memo", "customer_message", and "post" (default true — set false to create a draft only). This tool only proposes: it returns a token and a preview and writes nothing. Call the confirm-proposal tool with the token to commit. Line accounts must be ordinary income/asset accounts — Accounts Receivable and other system/control accounts are rejected.';

    public function handle(Request $request): Response
    {
        if ($denied = $this->requireAgenticWritesEnabled()) {
            return $denied;
        }
        if ($denied = $this->requireAbility('invoices:write')) {
            return $denied;
        }
        if ($denied = $this->requirePermission(Activity::Invoices, PermissionAction::Create)) {
            return $denied;
        }

        $contact = $this->resolveContact((string) ($request->get('contact_id') ?? $request->get('customer')), 'customer');
        if (is_string($contact)) {
            return Response::error($contact);
        }

        $invoiceDate = $request->get('invoice_date');
        if (! is_string($invoiceDate) || $invoiceDate === '') {
            return Response::error('An "invoice_date" (YYYY-MM-DD) is required.');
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

        // The same calculation SaveInvoice makes on confirm.
        $computed = app(SalesLineBuilder::class)->build($dataLines, SalesDocumentKind::Invoice, withMarkup: true);
        $amounts = array_map(fn (array $row): array => [
            'subtotal_cents' => (int) $row['line_subtotal_cents'],
            'tax_cents' => (int) $row['line_tax_cents'] + (int) $row['secondary_tax_cents'],
        ], $computed);

        $dueDate = $this->dueDateArgument($request->get('due_date'), CarbonImmutable::parse($invoiceDate));
        if ($dueDate instanceof Response) {
            return $dueDate;
        }

        $post = $request->get('post', true) !== false;

        $payload = [
            'contact_id' => $contact->id,
            'currency_code' => $currency,
            'invoice_date' => CarbonImmutable::parse($invoiceDate)->toDateString(),
            'due_date' => $dueDate,
            'memo' => $this->textArgument($request->get('memo')),
            'customer_message' => $this->textArgument($request->get('customer_message')),
            'lines' => $dataLines,
            '_post' => $post,
            '_total_cents' => array_sum(array_column($amounts, 'subtotal_cents')) + array_sum(array_column($amounts, 'tax_cents')),
            '_currency' => $this->currencyCode($contact->currency_code),
        ];

        $preview = [
            'PROPOSED INVOICE'.($post ? ' (will be posted on confirm)' : ' (draft only)'),
            "Customer: {$contact->display_name}",
            "Invoice date: {$payload['invoice_date']}",
            "Due date: {$payload['due_date']}",
            ...$this->previewTexts(['Memo' => $payload['memo'], 'Message to customer' => $payload['customer_message']]),
            ...$this->previewAmounts(array_map(
                fn (array $line, array $amount, ?Account $account): array => [...$line, ...$amount, 'account' => $account],
                $dataLines, $amounts, $accounts,
            ), $contact->currency_code),
        ];

        if ($post && ($warning = $this->lockWarning(CarbonImmutable::parse($invoiceDate)))) {
            $preview[] = $warning;
        }

        return $this->stageProposal('invoice', $payload, $preview);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'customer' => $schema->string()->description('The customer name or id to invoice.'),
            'contact_id' => $schema->integer()->description('The customer contact id (alternative to "customer").'),
            'invoice_date' => $schema->string()->description('Invoice date, ISO YYYY-MM-DD.'),
            'due_date' => $schema->string()->description('Optional due date, ISO YYYY-MM-DD.'),
            'currency' => $schema->string()->description('The ISO code of the currency the amounts are in, such as CAD, whenever it is known. An invoice is always in the customer\'s own currency, so any other is refused.'),
            'memo' => $schema->string()->description('Optional internal memo.'),
            'customer_message' => $schema->string()->description('Optional message shown to the customer.'),
            'post' => $schema->boolean()->description('Post the invoice to the ledger on confirm (default true). False creates a draft.'),
            'lines' => $schema->array()->items(
                $schema->object([
                    'account' => $schema->string()->description('Income/asset account name or code for this line.'),
                    'description' => $schema->string()->description('Line description.'),
                    'quantity' => $schema->number()->description('Quantity (default 1).'),
                    'unit_price' => $schema->number()->description('Unit price in dollars.'),
                    'tax_code_id' => $schema->integer()->description('Optional tax code id.'),
                ])
            )->description('The invoice line items.'),
        ];
    }
}
