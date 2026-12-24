<?php

use App\Models\Company;
use App\Support\Mcp\ConnectorUrls;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documentation — AI assistants (MCP)')] class extends Component
{
    /**
     * The signed-in person's own organizations with the URL each connects at,
     * so the page can hand over the real address instead of a template.
     *
     * @return Collection<int, array{name: string, url: string|null}>
     */
    public function connectors(): Collection
    {
        return Auth::user()->companies()->orderBy('name')->get()
            ->map(fn (Company $company): array => [
                'name' => (string) $company->name,
                'url' => $company->aiFeaturesEnabled() ? ConnectorUrls::questions($company) : null,
            ]);
    }
}; ?>

<section class="w-full p-6">
    <x-pages::docs.layout
        :heading="__('AI assistants (MCP)')"
        :subheading="__('Connect Claude or another assistant to an organization\'s books over the Model Context Protocol.')"
    >
        <flux:text>
            {{ __('An AI assistant connects to LineLedger over MCP (Model Context Protocol) and answers questions about one organization\'s books — “who owes me money?”, “how did last quarter look?” — with figures computed from the posted general ledger. All it needs is the organization\'s server URL and your LineLedger sign-in. Building your own integration instead? See the') }}
            <a class="underline" href="{{ route('docs.api') }}" wire:navigate>{{ __('REST API') }}</a>{{ __('.') }}
        </flux:text>

        {{-- ───────────────────────── Your server URL ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Your server URL') }}</flux:heading>
        <flux:text>
            {{ __('Each organization has its own server URL. You can always copy it from Settings → Organizations → Edit organization, in the Connect an AI assistant box under AI features. Here are yours:') }}
        </flux:text>

        <div class="space-y-3" data-test="docs-mcp-connectors">
            @foreach ($this->connectors() as $connector)
                @if ($connector['url'] !== null)
                    <flux:input readonly copyable :label="$connector['name']" :value="$connector['url']" />
                @else
                    <flux:text class="text-sm">
                        <strong>{{ $connector['name'] }}</strong> — {{ __('AI features are off for this organization, so assistants cannot connect to it.') }}
                    </flux:text>
                @endif
            @endforeach
        </div>

        <x-docs.figure
            src="{{ asset('docs/screenshots/mcp/connect-panel.png') }}"
            alt="{{ __('The Connect an AI assistant box on the organization edit page, below Allow AI features, with the read-only server URL in a field that has a copy button, and a link to the step-by-step setup') }}"
            caption="{{ __('Settings → Organizations → Edit organization. The copy button puts the server URL on your clipboard.') }}"
        />

        {{-- ─────────────────────── Add LineLedger to Claude ─────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Add LineLedger to Claude') }}</flux:heading>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Copy your organization\'s server URL from above, or from the Connect an AI assistant box in Settings.') }}</li>
            <li>{{ __('In Claude, open Explore and choose Plugins.') }}</li>
            <li>{{ __('Select Add, then Add custom connector.') }}</li>
            <li>{{ __('Paste the URL into Server URL (and give the connector a name, such as LineLedger, if asked), then select Continue.') }}</li>
            <li>{{ __('A LineLedger window opens. Sign in if you are asked to, and select Authorize on the consent screen.') }}</li>
            <li>{{ __('Ask Claude a question about the organization, such as “Who owes me money?”. The first time it uses a tool, Claude asks your permission.') }}</li>
        </ol>
        <flux:text>
            {{ __('The connector answers for the one organization in its URL. To use several organizations, add one connector for each. Removing someone from the organization, or turning off its AI features, cuts off their connector at once.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Claude Code') }}</flux:heading>
        <flux:text>{{ __('In a terminal, add the server and then run /mcp in Claude Code to sign in:') }}</flux:text>
        <pre class="bg-muted rounded p-4 overflow-x-auto text-sm"><code>claude mcp add --transport http lineledger {{ $this->connectors()->first()['url'] ?? \App\Support\Http\CanonicalUrl::to('/mcp/business').'/{company-slug}' }}</code></pre>
        <flux:text>{{ __('Claude Code signs in through an address on your own computer, which a new LineLedger installation refuses: it accepts only claude.ai and claude.com. Whoever runs the server can allow it by setting MCP_REDIRECT_DOMAINS=https://claude.ai,https://claude.com,http://localhost in the server\'s environment. Otherwise, connect with an API key, which needs no sign-in:') }}</flux:text>
        <pre class="bg-muted rounded p-4 overflow-x-auto text-sm"><code>claude mcp add --transport http lineledger {{ url('/mcp/business') }} --header "Authorization: Bearer YOUR_API_KEY"</code></pre>

        <flux:heading size="md" class="mt-6">{{ __('Other assistants') }}</flux:heading>
        <flux:text>
            {{ __('Any client that supports remote MCP servers with OAuth takes the same server URL, once the web address it signs in through is on the server\'s MCP_REDIRECT_DOMAINS list (https://chatgpt.com for ChatGPT). A client whose sign-in returns to an app link, such as cursor://, or that can only send a fixed header connects with an API key instead, described under Connection methods below.') }}
        </flux:text>

        {{-- ───────────────────── Business Q&A MCP server ───────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Business Q&A MCP server') }}</flux:heading>
        <flux:text>
            {{ __('The Business Q&A server is a read-only MCP endpoint that lets an AI assistant — Claude, ChatGPT desktop, Cursor, or anything else that speaks Model Context Protocol — query Demo Company Inc.\'s books in plain English. The assistant calls one of the tools below, the server runs the same reporting services the web app uses, and the answer comes back with the numbers already crunched. No data is written and no journal entries are created.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Tools') }}</flux:heading>
        <flux:text>
            {{ __('The server exposes twenty-four read-only tools. Each one runs the same reporting service that powers the matching page in the web app, so the numbers always agree. The assistant picks whichever fits the question. Report figures are in your home currency; an invoice\'s or payment\'s amounts are in its own currency. The first column gives each tool\'s title and, beneath it, the name your MCP client may show when it asks permission to call it.') }}
        </flux:text>

        <table>
            <thead>
                <tr>
                    <th>{{ __('Tool') }}</th>
                    <th>{{ __('What it returns') }}</th>
                    <th>{{ __('Notes') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>{{ __('Financial summary') }}<br><code>financial-summary-tool</code></td>
                    <td>{{ __('Income and expenses for the period, year-to-date net income, cash on hand, and money owed to and by the organization.') }}</td>
                    <td>{{ __('The plain-language "how are we doing?" snapshot.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Profit and loss') }}<br><code>profit-and-loss-tool</code></td>
                    <td>{{ __('Income and expenses broken down by account, with the net profit or loss for a period.') }}</td>
                    <td>{{ __('Accepts a friendly period (last_quarter) or explicit start/end dates.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Balance Sheet') }}<br><code>balance-sheet-tool</code></td>
                    <td>{{ __('Assets, liabilities, and equity as of a date, with the accounting equation.') }}</td>
                    <td>{{ __('As-of date defaults to today.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Statement of Cash Flows') }}<br><code>cash-flow-tool</code></td>
                    <td>{{ __('Operating, investing, and financing sections plus the net change in cash for a period.') }}</td>
                    <td>{{ __('Derived from the GL — always reconciles.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Trial balance') }}<br><code>trial-balance-tool</code></td>
                    <td>{{ __('Every account with a non-zero balance in its debit or credit column, with totals that tie out.') }}</td>
                    <td>{{ __('Good for spot-checking before period close.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Accounts receivable') }}<br><code>accounts-receivable-tool</code></td>
                    <td>{{ __('Customers with an outstanding balance, largest first, and the total owed to you.') }}</td>
                    <td>{{ __('Answers "who owes me money?"') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Accounts payable') }}<br><code>accounts-payable-tool</code></td>
                    <td>{{ __('Vendors the organization still owes, largest first, and the total payable.') }}</td>
                    <td>{{ __('Answers "who do I owe?"') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Account Balance & Activity') }}<br><code>account-balance-tool</code></td>
                    <td>{{ __('Balance and ledger activity for a single account by name or code, most recent first, paged with limit and offset and narrowed by contact or reference.') }}</td>
                    <td>{{ __('Useful for "what\'s in chequing right now?" questions.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Sales report') }}<br><code>sales-report-tool</code></td>
                    <td>{{ __('Sales grouped by customer, by item, or by sales rep, ranked by revenue.') }}</td>
                    <td>{{ __('Mirrors the Sales report in the web app. Grouping by rep covers invoices and credit memos only — sales receipts carry no rep.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Inventory status') }}<br><code>inventory-status-tool</code></td>
                    <td>{{ __('On-hand quantity, reorder point, and low-stock flags per tracked item.') }}</td>
                    <td>{{ __('Set low_only to see just the items needing a restock.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Find Contact') }}<br><code>find-contact-tool</code></td>
                    <td>{{ __('One customer or vendor with their address, email and phone, their AR and AP balances, and a recent-activity summary.') }}</td>
                    <td>{{ __('Looks up by partial name.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('List invoices') }}<br><code>list-invoices-tool</code></td>
                    <td>{{ __('Invoices filtered by status, number, customer, sales rep, or issue-date range, newest first, each showing its total, balance due, and the rep credited (or "no rep").') }}</td>
                    <td>{{ __('Handy for "what\'s overdue?" and "what did Jane sell this month?" questions.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Get invoice') }}<br><code>get-invoice-tool</code></td>
                    <td>{{ __('One invoice in full: every line as typed, with quantity, unit price, account, tax codes and flags (G, P, E…), tax by code, totals, payments applied, balance due, and the customer\'s address.') }}</td>
                    <td>{{ __('By invoice number or API id; pass format json for a machine-readable object.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Search invoice lines') }}<br><code>invoice-lines-tool</code></td>
                    <td>{{ __('Lines across many invoices matching an item, customer, description, account, or date window, with counts and totals.') }}</td>
                    <td>{{ __('Answers "which invoices billed this item?"') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Customer payments') }}<br><code>customer-payments-tool</code></td>
                    <td>{{ __('One customer\'s receipts and the invoices each paid, refunds, credit memos, and the unapplied credit they hold.') }}</td>
                    <td>{{ __('Answers "did they pay, and how?"') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Sales Tax Summary') }}<br><code>sales-tax-tool</code></td>
                    <td>{{ __('Tax collected, paid, and net owed per agency for a period.') }}</td>
                    <td>{{ __('Lines up with the Sales tax report.') }} {{ __('For a UK agency on the Flat Rate Scheme, net owed is the flat rate VAT a return for the period would show, with the workings listed beneath.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Form 1099 Vendor Totals (US)') }}<br><code>form1099-tool</code></td>
                    <td>{{ __('1099-NEC vendor payment totals for a calendar year.') }}</td>
                    <td>{{ __('US organizations only; notes the year’s reporting threshold ($600 before 2026, $2,000 for 2026) and leaves out card payments.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Upcoming deadlines') }}<br><code>upcoming-deadlines-tool</code></td>
                    <td>{{ __('Filing and payment deadlines that are overdue or due in the next 30 days (up to a year), with who each is assigned to; can include ones already done in that window.') }}</td>
                    <td>{{ __('Answers "what’s due soon?" Read-only — deadlines are marked done in the app.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Company profile') }}<br><code>company-profile-tool</code></td>
                    <td>{{ __('Organization type, jurisdiction, home currency, fiscal year with the current year\'s start and end dates, tax numbers, CRA filing profile, and enabled feature modules.') }} {{ __('A UK organization on the Flat Rate Scheme also shows the flat rate in force today.') }}</td>
                    <td>{{ __('Frames reporting periods correctly.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Chart of accounts') }}<br><code>chart-of-accounts-tool</code></td>
                    <td>{{ __('Every account with its code, name, subtype, GIFI code, API id, and current balance, grouped by type.') }}</td>
                    <td>{{ __('Finds the account_id the REST API and the propose tools expect — the code is not the id.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Items catalog') }}<br><code>items-catalog-tool</code></td>
                    <td>{{ __('Every product and service with its name, SKU, default price, inventory tracking, quantity on hand, and API id.') }}</td>
                    <td>{{ __('Finds item_id — the SKU is not the id.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Tax codes & agencies') }}<br><code>tax-codes-tool</code></td>
                    <td>{{ __('Every tax agency and tax code with its rate, what it applies to, whether it is recoverable, its agency, and API id.') }} {{ __('An agency on the Flat Rate Scheme is marked with its flat rate.') }}</td>
                    <td>{{ __('Finds tax_code_id.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Contacts directory') }}<br><code>contacts-directory-tool</code></td>
                    <td>{{ __('Every customer and vendor with their display name, roles, email, active status, and API id.') }}</td>
                    <td>{{ __('Finds contact_id; for one contact\'s balances use Find Contact.') }}</td>
                </tr>
                <tr>
                    <td>{{ __('Payment methods') }}<br><code>payment-methods-tool</code></td>
                    <td>{{ __('The configured payment methods with each one\'s name, whether it is a cheque method, active status, and API id.') }}</td>
                    <td>{{ __('Finds payment_method_id for receipts and bill payments.') }}</td>
                </tr>
            </tbody>
        </table>

        <flux:text>
            {{ __('The last five listings exist so an assistant can look up the numeric API id a REST payload takes as account_id, item_id, tax_code_id, contact_id, or payment_method_id — codes, SKUs, and names can be renamed, ids cannot. Each of those five, plus the company profile and the CRA GIFI catalog, is also published as a resource the assistant can read on its own (seven in total; the listings appear as both because some clients only surface tools). The server also offers four guided prompts: month-end close review, AR collections, sales-tax filing prep, and an entity-aware year-end tax-prep checklist.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Connection methods') }}</flux:heading>
        <flux:text>
            {{ __('You can connect an MCP client two ways: with an API key you create yourself, or with OAuth — sign in once and let the client manage tokens for you. Pick whichever your client supports best. An API key reaches one organization. Each OAuth address is for one organization too, but your approval lets that client use the address of any organization you belong to.') }}
        </flux:text>
        <flux:text>
            {{ __('Either way, too, the organization must allow AI features. If Allow AI features is off on its edit page (Settings → Organizations → Edit organization), both MCP servers answer every request with 403 and a message saying so, until someone who can change organization settings turns it back on. The REST API is not affected.') }}
        </flux:text>

        <flux:text>
            {{ __('An assistant sees only what the person behind the connection may see: you, with OAuth, or whoever created the key, with an API key, which its scopes limit further. A tool their role doesn\'t cover answers that they have no access, and payroll lines read "Payroll" for someone who can\'t open pay runs.') }}
        </flux:text>
        <flux:text>
            {{ __('Some installations keep this behind two-factor authentication. There, you need it turned on to create an API key or approve the consent screen, and an OAuth connection works only while both you and the organization\'s owner have it on (Settings → Security).') }}
        </flux:text>

        <p><strong>{{ __('To connect with an API key:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Settings → Security, scroll to API keys, and select Create API key. Name it after the assistant ("Claude desktop") so you can revoke it cleanly later, and give it read scopes only — the Q&A server never needs write.') }}</li>
            <li>{{ __('Copy the key — it is shown only once.') }}</li>
            <li>{{ __('In your MCP client, add a new server pointing at the URL below and paste the key into the Authorization header as Bearer YOUR_API_KEY.') }}</li>
        </ol>

        <pre class="bg-muted rounded p-4 overflow-x-auto text-sm"><code>{{ url('/mcp/business') }}</code></pre>

        <p><strong>{{ __('To connect with OAuth:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('In your MCP client, add a server pointing at the URL below, substituting your organization\'s slug for {company-slug}. The slug is the first segment of the organization\'s web address — demo for Demo Company Inc.') }}</li>
            <li>{{ __('Select Authorize. The client opens a browser window on the LineLedger sign-in page.') }}</li>
            <li>{{ __('Sign in with your normal LineLedger account.') }}</li>
            <li>{{ __('Approve the consent screen. It is titled Authorize followed by the client\'s name, says the application will be able to "Use available MCP functionality", shows the email you are signed in as, the address you will be sent to, and the organizations it can reach, and lists one permission, "Use MCP server" — select Authorize if you recognize the address, or Cancel to back out. The approval covers every organization you belong to, including any you join later; the slug in the URL picks which one a request is for, and every tool call is still checked against your membership and your role.') }}</li>
        </ol>

        <pre class="bg-muted rounded p-4 overflow-x-auto text-sm"><code>{{ url('/mcp/business/{company-slug}') }}</code></pre>

        <x-docs.figure
            src="{{ asset('docs/screenshots/api/mcp-agentic-consent.png') }}"
            alt="{{ __('The OAuth consent screen headed Authorize and the client name, stating the application will be able to use available MCP functionality, showing the signed-in email, the address you will be sent to, the access you are giving, your organizations and the Use MCP server permission, with Cancel and Authorize buttons') }}"
            caption="{{ __('The OAuth consent screen, shown here for Claude. Both servers show the same screen, with your client\'s name. Approve once and the client manages the tokens from then on.') }}"
        />

        <flux:text>
            {{ __('OAuth issues a 15-day access token and a 30-day refresh token, so a well-behaved client keeps working for weeks without prompting you to sign in again. The {company-slug} in the URL is resolved after you are authenticated and every call is re-checked against your live membership, so removing someone from the organization cuts off their MCP connections at once; unused tokens also lapse on their own after the windows above. To cut off a connection yourself, open Settings → Security → Authorized applications: each connected app shows when it connected and a Revoke button, and revoking signs it out immediately — it must be reconnected to be used again.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/api/authorized-apps.png') }}"
            alt="{{ __('The Authorized applications section on Settings → Security listing a connected MCP client with an mcp:use badge, when it connected, and a Revoke button') }}"
            caption="{{ __('Authorized applications on Settings → Security. Every OAuth connection you have approved appears here; Revoke signs it out on the spot.') }}"
        />

        <x-docs.callout type="note">
            {{ __('The Business Q&A server is strictly read-only — no tool on it creates, edits, posts, or voids anything. To let an assistant draft documents for you, use the separate write-enabled server described next, or give an integration an API key with the right :write scope and point it at the') }} <a class="underline" href="{{ route('docs.api') }}" wire:navigate>{{ __('REST API') }}</a>{{ __('.') }}
        </x-docs.callout>

        {{-- ───────────────── Agentic writes (propose → confirm) ───────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Agentic writes: let an assistant draft documents') }}</flux:heading>
        <flux:text>
            {{ __('A second, write-enabled MCP server lets an assistant go beyond answering questions and actually draft an invoice, a vendor bill, a paid expense, or a manual journal entry for Demo Company Inc. It is deliberately kept apart from the Q&A server and is off by default. Because an MCP client has no screen on which a human can eyeball a draft before it posts, every change runs through a mandatory two-step propose-then-confirm handshake — the assistant can never write to your books in a single call. It connects the same two ways as the Q&A server:') }}
        </flux:text>

        <pre class="bg-muted rounded p-4 overflow-x-auto text-sm"><code>{{ url('/mcp/business-actions') }}
# or, for the one-click OAuth connector:
{{ url('/mcp/business-actions/{company-slug}') }}</code></pre>

        <flux:text>
            {{ __('Proposing and confirming both need a role that can create that kind of document. An API key also needs the matching write scope: invoices:write, bills:write, or journal-entries:write for expenses and journal entries.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('The propose → confirm handshake') }}</flux:heading>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('The assistant calls a propose tool — propose invoice, propose bill, propose expense, or propose journal entry. The server validates the customer or vendor, every line account, and the amounts, computes the exact totals, and stages the draft. It returns a plain-language preview, the line "Nothing has been written yet. This is a proposal only.", and a token. Nothing is written to the ledger at this step.') }}</li>
            <li>{{ __('The assistant shows you the preview and waits for your explicit go-ahead.') }}</li>
            <li>{{ __('Once you say yes, the assistant calls the confirm-proposal tool with that token. Only this step writes: it replays the staged payload through the very same Save action and poster the web app uses, so the lock-date rule and the audit trail both apply automatically.') }}</li>
        </ol>

        <flux:text>
            {{ __('Only whoever made a proposal can confirm it: the same API key, or you, from any app you connected with OAuth. To anyone else the token is unknown.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('Amounts are in dollars here') }}">
            {{ __('Unlike the REST API, the propose tools take amounts in dollars (for example a unit price of 19.99) — the server converts to exact integer cents for you. A proposal posts to the ledger by default; the assistant can pass post=false to stage a draft document instead. Accounts accept the numeric API id, an exact account code, or a name; customers and vendors accept the numeric API id or a display name; a line\'s tax code takes only the numeric tax_code_id. The Q&A listings above are how the assistant finds them.') }}
            {{ __('A proposed invoice or bill is always in the currency its customer or vendor uses. When the assistant says the amounts are in another one, nothing is proposed and the answer says why.') }}
        </x-docs.callout>

        <flux:heading size="md" class="mt-6">{{ __('Turning it on') }}</flux:heading>
        <flux:text>
            {{ __('Agentic writes are protected by two independent switches, and both must be on. If either is off, every propose and confirm call is politely refused with a message saying which switch is missing.') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('The operator switch — the MCP_WRITE_ENABLED environment variable, set by whoever runs your LineLedger server. It is off by default and fails closed. If you run LineLedger yourself, set MCP_WRITE_ENABLED=true in the server\'s environment. It is documented with the other environment variables in the README, the operations manual that') }} <a class="underline" href="{{ route('docs.self-hosting') }}" wire:navigate>{{ __('Self-hosting & upgrades') }}</a> {{ __('points you to.') }}</li>
            <li>{{ __('The organization switch — open Settings → Organizations, select your organization, and find the AI assistant writes (MCP) box. Turn on Allow AI assistant writes; it saves as soon as you flip it. The switch applies to this organization only and is also off by default, so an operator flipping the server switch does not silently turn writing on for every organization. Until the operator switch is on, this one is disabled with a note saying so.') }}</li>
        </ul>

        <x-docs.figure
            src="{{ asset('docs/screenshots/api/agentic-writes-switch.png') }}"
            alt="{{ __('The AI assistant writes (MCP) box on the organization settings page with the Allow AI assistant writes switch turned on') }}"
            caption="{{ __('The AI assistant writes (MCP) box under Settings → Organizations. The switch is disabled, with an explanation, until the site operator has enabled writes on the server.') }}"
        />

        <x-docs.callout type="warning">
            {{ __('Treat agentic writes as a power tool. Even with both switches on, the assistant must show you each proposal and you must approve it before anything posts — never confirm a draft you have not read. Line items must use ordinary income, expense, asset, or liability accounts; control accounts (Accounts Receivable, Accounts Payable, Undeposited Funds, Retained Earnings) are rejected because the ledger resolves those itself.') }}
        </x-docs.callout>

        <flux:heading size="md" class="mt-6">{{ __('The audit trail') }}</flux:heading>
        <flux:text>
            {{ __('Every proposal is recorded as a durable row — who proposed it (the API key or the signed-in staff member), the exact payload, the preview, and its status (pending, confirmed, expired, or rejected). The row never touches the general ledger on its own; only a confirm posts, and the posted journal entry is linked back to the proposal that produced it. Confirming the same token twice is a safe no-op that returns the original result instead of double-posting, and an unconfirmed token expires after 24 hours. If a confirm fails — say the period is locked or the entry will not balance — the whole commit rolls back, nothing is written, and the assistant is told to fix the issue and propose again.') }}
        </flux:text>

    </x-pages::docs.layout>
</section>
