<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documentation — API')] class extends Component {}; ?>

<section class="w-full p-6">
    <x-pages::docs.layout
        :heading="__('API')"
        :subheading="__('Programmatic access to your organization over REST.')"
    >
        <flux:text>
            {{ __('The API lets external systems read and write an organization\'s data without using the web app — useful for connecting an e-commerce platform, a POS, a billing service, or your own scripts. All endpoints are JSON over HTTPS. The same keys also connect an AI assistant over MCP, described on the AI assistants (MCP) page. If you are not writing code yourself, you can hand this page to whoever is building the integration. Examples use our sample business, Demo Company Inc.') }}
        </flux:text>

        {{-- ───────────────────────── Create an API key ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Create an API key') }}</flux:heading>
        <flux:text>
            {{ __('Every request needs a valid API key. Each key belongs to a single organization, can be limited to specific scopes, and can be given an expiry date. Keys live in the API keys section of Settings → Security, just above Authorized applications. Only the Owner and people whose role can manage API keys (Full Access) can create, edit, rotate, or revoke keys — others see a notice instead of the Create API key button. A key can never do more than the person who created it may do now.') }}
        </flux:text>

        <p><strong>{{ __('To create an API key:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Settings → Security. The page asks you to confirm your identity first — a fresh two-factor code, or your password (or your identity provider, if you log in through one) if you have not set up two-factor authentication — then scroll to API keys.') }}</li>
            <li>{{ __('Select Create API key and give it a Label that says what it is for (for example "Storefront sync" or "Claude desktop").') }}</li>
            <li>{{ __('Choose when it Expires: Never, In 30 days, In 90 days, or In 1 year. An expired key is refused exactly like an invalid one, so pick a window that matches how often you are willing to re-issue it.') }}</li>
            <li>{{ __('Tick the Scopes the integration needs, or leave them all unchecked for full access (see Scopes below).') }}</li>
            <li>{{ __('Select Create, then copy the key shown on screen and store it securely — it is displayed only once.') }}</li>
        </ol>

        <flux:text>
            {{ __('Each key in the list shows its prefix and last four characters, a status badge (Active, Expired, or Revoked — an Active key within seven days of its expiry also carries an Expires soon badge), a Full access badge or one badge per scope, when it was created, when it was last used, and when it expires. Every key that has not been revoked has an Edit button, a Rotate button, and a red trash button. Edit changes the label or scopes without changing the key value, so the integration keeps working; it cannot change the expiry. Rotate asks you to confirm, then mints a replacement with the same label and scopes and stops the current value working immediately, so paste the new key in straight away. The replacement never expires, even if the old key had an expiry — to keep an expiry, create a new key with the window you want and revoke the old one instead. The trash button revokes the key for good once you confirm "Revoke this API key?". An expired key still shows those buttons, but none of them does anything: it cannot be edited, rotated, or revoked, so create a new one.') }}
        </flux:text>

        <flux:text>
            {{ __('A key acts with the permissions of the person who created it, so letting one do more is up to them or the Owner. Anyone who can manage API keys can take scopes away from a key, rename it, or revoke it; only its creator or the Owner can add scopes to it, or clear them for full access. The replacement you get from Rotate is yours: it keeps the scopes and acts with your permissions. Nobody can add scopes to a key that a connected app received.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/api/api-key.png') }}"
            alt="{{ __('The API keys section on Settings → Security listing an Active key with scope badges, a key marked Expires soon, and a Revoked key, with Edit, Rotate, and a red trash button on each live row, and a Manage webhooks button below the list') }}"
            caption="{{ __('The API keys section on Settings → Security. One key per integration, each with its own scopes and expiry; Edit, Rotate, and the trash (revoke) button sit on every live key.') }}"
        />

        <x-docs.callout type="warning">
            {{ __('The full key is shown once, at creation or rotation. If you lose it you cannot recover it — you rotate or create a new key and revoke the old one. Treat keys like passwords and never commit them to source control.') }}
        </x-docs.callout>

        {{-- ─────────────── Connect an app without copying a key ─────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Connect an app without copying a key') }}</flux:heading>
        <flux:text>
            {{ __('An app that supports the connect link gets its key by itself. It sends you to LineLedger, where you log in, choose the organization and see what the app is asking for: its name, the address the key will be sent to, and the scopes. Approve, and the app receives a key limited to those scopes. Nobody copies or pastes anything. Approving takes what creating a key by hand takes: a role that can create API keys, your password (or a confirmation from your identity provider if you log in through one), and a fresh two-factor code if you use two-factor authentication.') }}
        </flux:text>

        <x-docs.callout type="warning">
            {{ __('The name on the approval screen is whatever the app calls itself, and LineLedger cannot verify it. The address the key will be sent to is what counts. Approve only when you started the connection yourself, from the app. The key then appears under Settings → Security → API keys with a Connected app badge, acts with your own permissions like any key you create, and is revoked there the same way.') }}
        </x-docs.callout>

        <x-docs.callout type="warning">
            {{ __('If the approval screen warns that the key would go to a program on this computer, select Cancel unless you are a developer testing an app you are building. Never copy the address of the page that opens after you approve, and never send it to anyone.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('You can take scopes away from a connected app\'s key, but nobody can add any: it does what you approved, or less. If the app needs more, connect it again from the app, approve what it asks for, and revoke the old key.') }}
        </flux:text>

        <flux:text>
            {{ __('The people who run your LineLedger installation can turn the connect link off. The app’s link then shows a page that says so: create an API key as described above and paste it into the app instead. Apps you connected before that keep working.') }}
        </flux:text>

        <flux:text>
            {{ __('If you are building the app: send the browser to /connect/authorize with app_name, scopes, redirect_uri, state, code_challenge and code_challenge_method=S256, then swap the code your redirect address receives at POST /api/v1/connect/token, with your code_verifier. A code lasts 10 minutes and works once. Scopes are required, so a key with full access cannot be requested this way. The integration guide (docs/api-v1.md in the source, section 1.4) walks through it.') }}
        </flux:text>

        {{-- ───────────────────────── Authentication ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Authentication') }}</flux:heading>
        <flux:text>
            {{ __('Pass the key in either header on every request. The key identifies the organization, so there is no organization id in the URL:') }}
        </flux:text>
        <pre class="bg-muted rounded p-4 overflow-x-auto text-sm"><code>Authorization: Bearer YOUR_API_KEY
# or
X-Api-Key: YOUR_API_KEY</code></pre>
        <flux:text>
            {{ __('To check a key, send it with GET /me. Any valid key may call it, whatever its scopes, and it only reads, so an integration can put it behind a Test connection button. The answer names the organization the key belongs to, with its country, home currency and time zone; the key\'s label, scopes and expiry; and what the key can read, create, update and delete in each resource once its scopes and the role of the person who created it are both applied. A key that can create, update or delete something is also given the organization\'s closing date (lock_date); it is null for a key that can only read, and when no period is closed. A key that is missing, invalid, revoked or expired gets a 401 instead.') }}
        </flux:text>

        {{-- ───────────────────────────── Scopes ───────────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Scopes') }}</flux:heading>
        <flux:text>
            {{ __('Scopes come in two tiers. A domain scope is written domain:action — sales, purchases, banking, accounting, inventory, tax, or settings, each with read or write — and grants every resource under that domain. Open Refine by resource under a domain in the Create API key dialog to grant narrower resource scopes instead, such as invoices:read or invoices:write, and the badge on the key shows exactly that. Each endpoint checks its own resource scope (invoices:write for POST /invoices), and a key holding the parent domain scope satisfies it as a superset. A write scope also grants read. A key with no scopes selected has full access. Two resources are covered by no domain scope, so a key has them only when it is given them by name: webhook endpoints (webhook-endpoints:read or webhook-endpoints:write) and reports (reports:read, which opens every report). Each report also accepts the scope of its own domain, so accounting:read opens the financial statements but not the agings or sales tax. A request whose key lacks the scope returns 403.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/api/api-key-scopes.png') }}"
            alt="{{ __('The Create API key dialog with a Label, the Expires select, and the Scopes grid with the Sales domain\'s Refine by resource disclosure expanded to show per-resource read and write checkboxes, and Webhook-endpoints and Reports each in a block of its own') }}"
            caption="{{ __('The Create API key dialog. Leave every scope unchecked for full access, tick a domain to cover everything under it, or open Refine by resource for a key that can only touch, say, invoices.') }}"
        />

        <x-docs.callout type="tip">
            {{ __('Give a storefront sync invoices:write and customers:write rather than sales:write: it can then create customers and invoices but not touch receipts, sales receipts, credit memos, or sales orders, and revoking it never disturbs your other integrations. A store whose orders are paid at checkout wants sales-receipts:write instead of invoices:write.') }}
        </x-docs.callout>

        {{-- ─────────────────────── Document lifecycle ─────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Document lifecycle') }}</flux:heading>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('POST creates and posts a document by default; send "post": false to create a draft.') }}</li>
            <li>{{ __('PATCH edits a draft, or reposts a posted document in place where supported (invoices, sales receipts, credit memos, receipts, bills, bill payments, journal entries, deposits, cheques). A voided document is frozen, and so is a journal entry that another document created — an invoice\'s or a bill\'s entry, for example: PATCH /journal-entries/{id} on it returns 409, so change the invoice or bill instead.') }}</li>
            <li>{{ __('Documents without in-place repost (stock adjustments, transfers, tax-return payments) return 409 if edited after posting — void and recreate.') }}</li>
            <li>{{ __('DELETE deletes a draft, keeping a record of it, or voids a posted document with a reversing journal entry (deprecated: the response carries a Deprecation header pointing at POST …/void). DELETE …?permanent=true deletes any document as if it was never entered, whether draft, posted or voided: it returns 204, or 409 listing what still depends on it, or 422 for a closed period. POST …/void voids a posted document. Voiding an already-voided document returns 409. A filed tax return is never deleted or voided by DELETE: void it first, then ?permanent=true deletes it.') }}</li>
            <li>{{ __('DELETE /journal-entries/{id} acts on manual entries only. An entry another document created, or the reversing entry a void wrote, returns 422: void that document instead.') }}</li>
            <li>{{ __('A payroll entry (a pay run’s, a payroll cheque’s or a remittance’s, or the void of one) is withheld from a key whose creator can’t open pay runs. GET /journal-entries lists it as “Payroll” with its totals and no lines, search finds it by its number only, and reading or changing it by id returns 403.') }}</li>
            <li>{{ __('DELETE on a list record (an account, customer, vendor, employee, tax code, payment method or payment terms) returns 409 while anything still uses it, and names where; make it inactive instead. A system account can\'t be deleted.') }}</li>
            <li>{{ __('Document numbers (invoice_no, bill_no, deposit_no, cheque_no, …) are optional on create — omit one and the next number in the organization\'s own format is assigned. They are unique per organization; sending one that already exists is a 422 naming the field. Deposits, journal entries, and cheques accept a number on PATCH as well; other types keep their number once created. Two exceptions: cheque_no is required and may repeat ("EFT", "DD"), and entry_no and transfer_no are only checked by the database, so a duplicate there does not come back as a field error.') }}</li>
            <li>{{ __('While someone has a record open for editing in the web app, PATCH, DELETE, and actions such as /post on that record return 423 with a Retry-After header. Reads and creates are never refused.') }}</li>
            <li>{{ __('Amounts are integer cents; dates are YYYY-MM-DD.') }}</li>
        </ul>

        <x-docs.callout type="note" heading="{{ __('One person edits a record at a time') }}">
            {{ __('The 423 is the API side of the app\'s edit locks: whoever opens a record to edit it in the web app holds a short lease, other members see who is editing instead of the form, and anyone whose role can take over edit locks (Full Access, or the Owner) can take over. See') }}
            <a class="underline" href="{{ route('docs.settings') }}" wire:navigate>{{ __('Settings → Edit locks') }}</a>
            {{ __('for how a lock is held and released.') }}
        </x-docs.callout>

        {{-- ───────────────────────── Base URL & spec ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Base URL & spec') }}</flux:heading>
        <pre class="bg-muted rounded p-4 overflow-x-auto text-sm"><code>{{ url('/api/v1') }}</code></pre>
        <flux:text>
            {{ __('The full machine-readable OpenAPI spec (version 1.6.0, covering every resource) is available without a key at') }}
            <a href="{{ url('/api/v1/openapi.json') }}" class="underline" target="_blank" rel="noopener">{{ url('/api/v1/openapi.json') }}</a>{{ __('.') }}
            {{ __('Import it into Postman, Insomnia, or your code generator. The interactive reference at the bottom of this page is generated from it.') }}
        </flux:text>

        {{-- ────────────────────────────── Errors ────────────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Errors') }}</flux:heading>
        <flux:text>
            {{ __('Every error is an RFC 9457 problem object: type, title, status and detail, plus message, which repeats detail. The type ends in a stable name, such as period-locked, and opens a page that explains it, so check the type and never the wording. Invalid fields add an errors object keyed by field, and a refused delete can add blockers. A 500 has the same shape, so your client only has to parse one format.') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li><code>401</code> — {{ __('missing, invalid, revoked, or expired API key. A missing key returns the message "Missing API key"; an invalid, revoked, or expired key all return "Invalid API key", so the response never says which of the three it was.') }}</li>
            <li><code>403</code> — {{ __('the key lacks the required scope, the person who created it may not do this in the organization, or the organization is read-only.') }}</li>
            <li><code>404</code> — {{ __('the resource was not found in this organization.') }}</li>
            <li><code>409</code> — {{ __('the operation conflicts with the document\'s lifecycle (editing a posted, non-repostable document; editing a journal entry another document created; editing or voiding a voided one).') }}</li>
            <li><code>412</code> — {{ __('you sent If-Match and the record changed after you read it. Nothing was written: read it again, make your change again and send it with the new ETag.') }}</li>
            <li><code>422</code> — {{ __('validation failed, the period is locked, the entry is unbalanced, a document number is already taken, or a list parameter can\'t be used, such as a date that isn\'t one. The body carries a message and, for validation, a field-keyed errors object.') }}</li>
            <li><code>423</code> — {{ __('someone is editing the record in the web app right now. Nothing was written; wait the number of seconds in the Retry-After header (the time left on their lease, at most 120 by default), then try again. The message names the kind of record, never who is editing it. Bank reconciliations, stock adjustments, and tax-return payments never return 423, and a wrong-role contact (PATCH /vendors/{id} on a customer) still answers 404.') }}</li>
            <li><code>429</code> — {{ __('rate limit exceeded: 120 requests per minute per IP and 60 per minute per key, whichever is hit first. Wait the number of seconds in the Retry-After header, then try again. Answers to requests with a key, the 429 included, carry X-RateLimit-Limit and X-RateLimit-Remaining for whichever limit is closest to running out, so you can slow down before you reach it.') }}</li>
            <li><code>500</code> — {{ __('an internal error. The detail is generic on purpose; the body is a problem object like any other.') }}</li>
            <li><code>503</code> — {{ __('another write wanted the same records at the same moment, or the record changed while the request waited its turn, so this one was stopped. Nothing is wrong with the request and nothing was saved; wait the number of seconds in the Retry-After header and send it again, with the same Idempotency-Key if it had one.') }}</li>
        </ul>

        <x-docs.callout type="note">
            {{ __('The throttle runs before key authentication, so malformed keys are rate-limited too. If you hit 429, wait for Retry-After and retry; do not tighten the loop.') }}
        </x-docs.callout>

        {{-- ─────────────────── Auditing & key lifecycle ─────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Auditing & key lifecycle') }}</flux:heading>
        <flux:text>
            {{ __('Every write made through the API is recorded in the organization\'s audit log and attributed to the key that made it, not to a user — so automated activity is easy to tell apart from manual work. Creating, editing, rotating, and revoking keys are logged as security events. Removing a member or lowering their role also revokes, on the spot, every API key that person created for the organization — so hand a departing admin\'s integrations a fresh key minted by someone who stays. The API keys panel is pinned to the organization it opened for, so opening another organization in a new tab from the switcher never re-targets a key you are creating or revoking — the panel\'s heading tells you which organization it manages.') }}
        </flux:text>

        {{-- ──────────────────────────── Webhooks ──────────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Webhooks') }}</flux:heading>
        <flux:text>
            {{ __('Instead of asking over and over what changed, have LineLedger tell you. Add an address under Settings → Webhooks, or let an integration register its own with POST /webhook-endpoints, and each time a record is created, updated or deleted LineLedger sends that address a small signed message, whoever made the change: someone in the web app, the API, an import or a recurring document.') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Events') }} — {{ __('one each for created, updated and deleted on every resource, named like invoices.updated or customers.created. An endpoint takes all of them or the ones you pick.') }}</li>
            <li>{{ __('The message') }} — {{ __('names the record, its row_version and where to read it, and nothing more. The receiving system reads the record with its own API key, so the key\'s scopes and its creator\'s role still decide what it sees.') }}</li>
            <li><code>LineLedger-Signature</code> — {{ __('each message is signed with the endpoint\'s secret (an HMAC-SHA256 of the time and the body). The secret is shown once, when the endpoint is created or its secret rotated.') }}</li>
            <li>{{ __('Who is told what') }} — {{ __('an endpoint is sent only messages about records that whoever set it up may view (and, when an API key registered it, that the key\'s scopes cover). If that person is removed, has their role changed or their account disabled, or the key is revoked, the endpoint is paused and says why. Whoever turns it back on, points it at another address or adds events to it takes it over: what was still waiting is dropped, and from then on it is sent what they may view.') }}</li>
            <li>{{ __('Retries') }} — {{ __('any 2xx answer within 10 seconds counts as delivered. A failed delivery is tried again for about a day, and while an address doesn\'t answer at all, one delivery at a time tries it, at most every 15 minutes, and the rest wait. An endpoint that has failed 20 times in a row and has been failing for 24 hours is switched off, whoever set it up and the organization\'s owners are emailed, and nothing is sent until someone turns it back on.') }}</li>
            <li>{{ __('No guarantee') }} — {{ __('a message can arrive twice or out of order, and one can be lost: it waits in memory until the request that caused it ends. Compare row_version with the copy you hold, but don\'t ignore a deleted message for it: that one carries the version you already have. Keep a regular updated_since sync as well; it is required, not optional.') }}</li>
            <li>{{ __('Addresses') }} — {{ __('must start with https:// and be on the public internet. Private, local, cloud-metadata and reserved network addresses are refused, and redirects are not followed.') }}</li>
        </ul>
        <flux:text>
            {{ __('Managing webhook endpoints needs the API keys permission, and the webhook-endpoints scope over the API, where a key sees and changes only the endpoints it registered itself. Settings → Webhooks shows them all. Endpoints are not included in organization backups, so a restored copy never calls the original\'s addresses.') }}
        </flux:text>

        {{-- ────────────────────── Sync an online store ────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Sync an online store') }}</flux:heading>

        <x-docs.callout type="warning" :heading="__('The WooCommerce integration is in beta')">
            {{ __('The beta is using these parts of the API together to send a WooCommerce store\'s sales to LineLedger, not the REST API as a whole or anything you already use in the app. LineLedger doesn\'t ship a WooCommerce plug-in: these are the parts for someone writing one. They have been checked against WooCommerce\'s documentation and source but not yet against a live store, and details may still change. Connect a test organization first, and check the books for the first days of real sales.') }}
            {{ __('Tell us how it goes:') }}
            <a class="underline" href="https://github.com/lineledger/lineledger/discussions/287" target="_blank" rel="noopener">{{ __('discussion #287 on GitHub') }}</a>{{ __('.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('Writing a plug-in for WooCommerce, Shopify or a store of your own? The integration guide takes one order from checkout to the bank statement, with requests you can copy and a PHP function that turns a WooCommerce order into a sale. It covers connecting, matching the store\'s taxes and payment methods to the books, customers, paid and unpaid orders, orders that come to 0.00, refunds, card payouts, past orders, and what to do when a request is refused. It is written for people who have never kept books.') }}
        </flux:text>
        <flux:text>
            {{ __('Read it here:') }}
            <a class="underline" href="https://github.com/lineledger/lineledger/blob/main/docs/api-v1.md#56-syncing-an-online-store-beta" target="_blank" rel="noopener">{{ __('Syncing an online store (beta)') }}</a>
            {{ __('(docs/api-v1.md in the source, section 5.6)') }}{{ __('.') }}
        </flux:text>

        {{-- ───────────────────────── Best practices ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Best practices') }}</flux:heading>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Treat API keys like passwords — never check them into source control.') }}</li>
            <li>{{ __('Generate a separate, narrowly-scoped key per integration, with an expiry, so you can revoke one without breaking the others.') }}</li>
            <li>{{ __('Handle 422 by surfacing the message to the operator; do not auto-retry.') }}</li>
            <li>{{ __('Handle 423 by waiting for Retry-After and retrying a few times — not in a tight loop. If the record is still being edited, queue the change and try again later.') }}</li>
            <li>{{ __('Importing a backlog? Send it through POST /batch, up to 50 operations and 512 KB of JSON at a time, and give each operation an idempotency_key so a batch that was cut off can simply be sent again.') }}</li>
            <li>{{ __('Read the status of every entry in a batch\'s reply. 503 operation-not-run means the batch had run for 20 seconds, or its answers had reached 16 MB, before it got to that operation: send it in another batch, without the ones that ran. 422 response-too-large means a list is too large for any batch: send it on its own, or ask for fewer records with per_page.') }}</li>
            <li>{{ __('Idempotency: posting the same invoice twice creates two invoices. Send an Idempotency-Key header with every POST, a new key for each document, and send the same key again only to retry the same request: you get the first answer back and nothing is created twice. A key lasts 24 hours. Your own document number protects you after that: one that already exists is a 422.') }}</li>
            <li>{{ __('Read balance_cents off an invoice and unapplied_cents off a receipt instead of doing the arithmetic yourself; the server\'s figures already account for credits and reconciled balances.') }}</li>
        </ul>

        {{-- ──────────── UK VAT returns and the Flat Rate Scheme ──────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('UK VAT returns and the Flat Rate Scheme') }}</flux:heading>
        <flux:text>
            {{ __('A UK organization’s filed tax return carries vat_boxes: the nine boxes of the HMRC VAT return in pence, frozen when the return is filed and null on a draft. An organization on HMRC’s Flat Rate Scheme owes a flat percentage of its turnover including VAT rather than the VAT it charged less the VAT it reclaimed, and the API sets the scheme up and reports it:') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li><code>flat_rate_scheme</code> — {{ __('on a tax agency. Its rates list gives the flat rate from each date in basis points (1650 is 16.5%), and left_on is the first day back under the normal VAT rules. Send null to take the agency off the scheme, or leave the field out to keep what is saved. Only an organization that files a UK VAT return can use it; any other gets a 422.') }}</li>
            <li><code>flat_rate_income_account_id</code> / <code>flat_rate_expense_account_id</code> — {{ __('the accounts a filed return posts the scheme’s effect to. Leave them out and a Flat Rate Scheme VAT Adjustment income account and an Irrecoverable VAT expense account are found or created for you.') }}</li>
            <li><code>outside_scheme_journal_line_ids</code> — {{ __('on a tax return: the ids of the VAT account’s journal lines to account for outside the scheme, such as a single purchase of capital goods of £2,000 or more including VAT, or the sale of those goods. One line takes its whole document outside. It works like excluded_journal_line_ids: leave it out on an update to keep what is saved, or send an empty list to clear it.') }}</li>
            <li><code>flat_rate</code> — {{ __('on a filed return: the scheme’s calculation, frozen at filing. It lists the turnover, flat rate VAT, VAT charged, and input VAT not reclaimed for each stretch of the period, then their totals. It is null on a draft and on a return that was not under the scheme.') }}</li>
            <li><code>lines[].flat_rate_treatment</code> — {{ __('on a filed return: how each line was treated under the scheme. in_scheme, outside (listed, itself or through its document), outside_with_original (the void of a transaction that an earlier filed return accounted for outside the scheme, which is outside it without being listed), or always_outside (output VAT with no sales document behind it). It is null on a day off the scheme.') }}</li>
            <li><code>net_cents</code> — {{ __('under the scheme it includes the scheme’s effect, on a draft too, while collected_cents and paid_cents stay the VAT in the ledger. The three no longer add up on their own; flat_rate.effect_on_net_cents is the difference once the return is filed.') }}</li>
            <li><code>POST /tax-returns/{taxReturn}/file</code> — {{ __('also posts the scheme’s effect, in the same journal entry as the return’s adjustments, so the VAT payable account moves by what the return says is owed for the period. Voiding the return reverses it.') }}</li>
        </ul>
        <flux:text>
            {{ __('See') }}
            <a class="underline" href="{{ route('docs.united-kingdom') }}" wire:navigate>{{ __('United Kingdom & VAT') }}</a>
            {{ __('for how the scheme works in the app.') }}
        </flux:text>

        {{-- ─────────────── What's new in 1.6.0 for integrators ─────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('What\'s new in 1.6.0 for integrators') }}</flux:heading>
        <flux:text>
            {{ __('Nothing was removed or renamed. A request that worked before gets a different answer mainly if it sent fields, headers or list parameters that used to be ignored and are now read (see metadata, Line discounts, Tax as it was charged and Exact-match filters below), if it changes a payment that a deposit holds or puts a foreign-currency payment on a deposit (see deposit_id below), if it moves a refunded credit memo to another customer, if it refunds a foreign-currency credit memo (see below), if it posts tax on a tax code that has no tax agency, or saves such a code (see Tax codes need an agency below), if its lines used to be saved in another order than it sent them (see Line order below), if it invoices a sales order that has discounts or a second tax code (see Invoices from sales orders below), if it discounts a whole invoice or sends a quantity and a price that come to a fraction of a cent (see Discounts and rounding below), if it sends more than 1,000 tax return adjustments, flat rates or fulfillment lines, which had no limit, or if the record it is about changes while it waits its turn (see One write at a time below). The integration guide lists the remaining cases, which refuse changes that used to leave the books wrong, such as changing tax a filed return covers or setting a bill below its payments. Everything else new is opt-in:') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('An enforced contract') }} — {{ __('the OpenAPI 3.2.1 spec is checked against every request and response in the test suite, and gives every operation an operationId, its error responses and examples.') }}</li>
            <li>{{ __('Problem details') }} — {{ __('every error carries type, title, status and detail (RFC 9457) next to message. The type ends in a stable name, such as period-locked, that opens a page explaining it.') }}</li>
            <li>{{ __('Connect link') }} — {{ __('an app can send someone to /connect/authorize to approve it, then swap the code it gets back for an API key at POST /connect/token, so nobody copies a key. See Connect an app without copying a key, above.') }}</li>
            <li><code>Idempotency-Key</code> — {{ __('send one on any POST and a retry returns the stored response instead of creating or posting twice.') }}</li>
            <li><code>GET /me</code> — {{ __('tests a key: the organization it is for, its scopes and expiry, and what it can do with each resource once its scopes and its creator\'s role are both applied.') }}</li>
            <li><code>POST /batch</code> — {{ __('up to 50 operations in one request, each checked and run as if it had been sent on its own, with a status and a body per operation. A batch counts as one request; its operations count against the key\'s own allowance of 600 a minute.') }}</li>
            <li><code>ETag</code> / <code>If-Match</code> — {{ __('every record carries row_version; send it back as If-Match and a write that would overwrite someone else\'s change is refused with 412.') }}</li>
            <li>{{ __('One write at a time') }} — {{ __('an organization\'s writes wait for each other, so you can send several at once and none is lost to another that arrived in the same second. If the record a request is about changes while it waits, nothing is saved: the answer is 412 if the request carried If-Match, otherwise a 503. Read the record again, or send the same request again. Before, whichever came last won.') }}</li>
            <li><code>updated_since</code> — {{ __('every list can return only what changed since your last sync, paged by cursor, and GET /deletions lists what was deleted.') }}</li>
            <li><code>is_active</code> — {{ __('customers, vendors and employees now return it, so a sync can tell when someone was made inactive. An invoice or payment posted to a customer doesn\'t count as a change to them.') }}</li>
            <li>{{ __('Exact-match filters') }} — {{ __('lists can be narrowed instead of downloaded whole: type, subtype and is_active on accounts, email, account_no and is_active on customers, vendors and employees, sku, type and is_active on items, contact_id on a customer\'s or vendor\'s documents, a document\'s own number (invoice_no, sales_receipt_no and so on), reference on payments and sales receipts, vendor_reference on bills, and is_active on tax codes, tax agencies, payment terms, payment methods, assets and asset categories. A number or reference matches only in full, so a store can check whether an order is already recorded. A value a filter can\'t use is a 422 naming the parameter. These names were ignored before 1.6.0, so check that you don\'t already send one.') }}</li>
            <li><code>account_no</code> — {{ __('your own number for a customer, such as their ID in an online store. Contacts now return it, and default_expense_account_id, which they accepted but never sent back, so an update that returned the whole record cleared both. The customer form and list show the number, and search finds a customer by it.') }}</li>
            <li><code>metadata</code> — {{ __('your own facts on any record, such as your order id on a sales receipt: up to 50 keys with text values of up to 500 characters. An update that leaves it out keeps it; one that sends it replaces the whole map. LineLedger returns it with the record but doesn\'t show it on its pages, documents or emails, and the audit trail may keep a record of it, so don\'t put secrets or personal data in it, or anything staff should see. Lists can\'t be filtered by it.') }}</li>
            <li>{{ __('Reports') }} — {{ __('GET /reports/trial-balance, profit-and-loss, balance-sheet, cash-flow, general-ledger, ar-aging, ap-aging and sales-tax, with the same figures as the app and the AI assistant, and GET /invoice-lines. A new read-only reports:read scope covers the reports, and each also accepts the scope of its own domain. GET /invoice-lines needs invoices:read.') }}</li>
            <li>{{ __('Sales receipts') }} — {{ __('/sales-receipts records a sale that was paid on the spot, with no invoice, such as an online order paid at checkout. The customer is optional, reference takes the payment processor\'s transaction ID, and it has post and void like any document. It is not /receipts, which are payments against invoices. Its scopes are sales-receipts:read and sales-receipts:write.') }}</li>
            <li>{{ __('Card payouts') }} — {{ __('a deposit line accepts sales_receipt_id, so one deposit records a card payout: the sales receipts it covers, plus a negative line for the processor\'s fee.') }}</li>
            <li><code>POST /sales-receipts/{salesReceipt}/refund</code> — {{ __('gives a paid sale back in one call: whole when lines is left out, or by the lines you send (null or an empty list is refused). It posts a credit memo for what is refunded and the card refund that pays it back, and returns both. The sales receipt then reports refunded_cents and its refunds, and can\'t be voided, deleted or edited below what was refunded until the refund is undone. A receipt with no customer needs contact_id. The key needs sales-receipts:write only; the person who created it also needs Create on credit memos and on receipts.') }}</li>
            <li><code>POST /credit-memos/{creditMemo}/refund</code> — {{ __('a credit memo in a foreign currency is now refunded in that currency: amount_cents is in it, deposit_to_account_id is a bank account in it or in the home currency, and an optional fx_rate is the rate the bank used. The foreign amount used to be booked as home currency. Undeposited Funds, or an account in a third currency, is a 422.') }}</li>
            <li>{{ __('Line discounts') }} — {{ __('lines on invoices, credit memos, sales orders and sales receipts accept and return line_discount_pct (with line_discount_cents, the amount it works out to), service_date, class_id and location_id; invoices also take line_markup_pct and document_discount_pct. The web app always saved these, but the API ignored them, so an invoice discounted in the web app lost its discount when a client read it and sent it back. On a sales order a discount is a percentage only; for a fixed amount off there, add a Discount item line. If you already send these fields, they take effect now.') }}</li>
            <li>{{ __('Subtotal, Discount and Payment items') }} — {{ __('three new item types for sales documents. Items take default_rate_pct, deposit_account_id and payment_method_id, and sales lines return line_type and rate_pct. A Subtotal line has no account, so its account_id is null.') }} {{ __('A payment line on an invoice records a customer payment, so a key needs receipts:write as well as invoices:write to add, change or remove one.') }}</li>
            <li>{{ __('Bill lines') }} — {{ __('bill lines accept and return line_discount_pct (with line_discount_cents, the amount it works out to), tax_override_cents, secondary_tax_override_cents, class_id and location_id. The web app always saved these, but the API ignored them, so a bill with a discount or a typed tax amount changed its total when a client read it and sent it back. If you already send these fields, they take effect now.') }}</li>
            <li>{{ __('Invoices from sales orders') }} — {{ __('POST /sales-orders/{salesOrder}/fulfill now gives the invoice each line\'s discount, second tax code, service_date, class_id and location_id, and the order\'s customer message, which it used to leave out. An order invoiced in parts comes to exactly its total_cents: a line\'s amount or tax can be a cent or two off what its quantity, price and rate round to.') }}</li>
            <li>{{ __('Updates keep what you leave out') }} — {{ __('on invoices, sales receipts, credit memos, sales orders and bills, an optional field outside the lines that isn\'t in a PATCH keeps its value, and null clears it. Before, leaving a field out cleared it, along with fields the API doesn\'t have, such as an invoice\'s customer message and tracking number. The lines are still replaced as a whole. If you clear a field by leaving it out, send null.') }}</li>
            <li>{{ __('Discounts and rounding') }} — {{ __('an invoice\'s document_discount_pct now lowers its tax as well as its total. An invoice saved before this keeps its tax until its discount changes or an update sends document_discount_reduces_tax as true. Quantity times unit price is rounded to the cent instead of dropping the fraction; a document saved before keeps its amounts when you send it back.') }}</li>
            <li>{{ __('Tax as it was charged') }} — {{ __('for a sale another system has already taxed, such as an online order. Lines on invoices, sales receipts and credit memos take tax_override_cents and secondary_tax_override_cents, the tax for each of the line\'s tax codes to use in place of the computed amount. prices_include_tax on the document makes its prices gross, with the tax taken out of each line\'s amount. And a line\'s discount can be an amount: line_discount_cents with no percentage. All three are returned on every read, and an update that leaves prices_include_tax out keeps the setting the document has.') }}</li>
            <li>{{ __('A sale for 0.00') }} — {{ __('an invoice or a sales receipt whose total is exactly 0.00 now posts instead of being refused: an order a coupon covered in full, a free sample, or an order paid with a gift card, sent as a negative line on a liability account. Stock moves and its cost is recorded, and the invoice is paid at once. Below zero is still a 422. The integration guide shows what to send for each.') }}</li>
            <li>{{ __('Tax codes need an agency') }} — {{ __('a tax code that charges tax on sales, or recoverable tax on purchases, must have an agency_id: creating or changing one without it is a 422, and an update that leaves agency_id out now keeps the agency instead of clearing it. Posting a document with such tax on a code that has no agency is a 422 posting-rejected that names the code. Before, the document posted with that tax in an income or expense account.') }}</li>
            <li><code>deposit_id</code> — {{ __('payments and sales receipts report which deposit holds them. While one does, voiding the receipt, or changing its amount or the account it was received into, is refused with a 422 that names the deposit: take it off the deposit first. A foreign-currency payment or sales receipt can no longer be put on a deposit; receive it straight into the bank account.') }}</li>
            <li>{{ __('Invoices and bills made from an order') }} — {{ __('updating one keeps each line\'s link to the order line it came from, so the order no longer reads as not yet invoiced or billed.') }}</li>
            <li>{{ __('Paid bills') }} — {{ __('editing a bill\'s total below what payments have applied to it is refused with a 422, as it is for an invoice.') }}</li>
            <li>{{ __('Line order') }} — {{ __('lines are saved in the order you send them. A line sent without a description used to be saved after the lines that had one.') }}</li>
            <li>{{ __('List parameters') }} — {{ __('an array where one value is expected, a date that isn\'t one, a page too large for any list, or a cursor that no list returned is a 422 naming the parameter. These used to end in a server error, or were ignored.') }}</li>
            <li>{{ __('Voided tax returns') }} — {{ __('DELETE /tax-returns/{taxReturn}?permanent=true deletes a voided return and keeps a record of it. A filed return has to be voided first.') }}</li>
            <li>{{ __('Webhooks') }} — {{ __('register an address and LineLedger sends it a small signed message whenever a record is created, updated or deleted. See Webhooks above.') }}</li>
        </ul>
        <flux:text>
            {{ __('The integration guide (docs/api-v1.md in the source) has the details, and what changed for integrators in every release from 1.3.0 to 1.6.0.') }}
        </flux:text>

        {{-- ─────────────── What's new in 1.2.0 for integrators ─────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('What\'s new in 1.2.0 for integrators') }}</flux:heading>
        <flux:text>
            {{ __('Nothing was removed or renamed, so a 1.1.0 client keeps working. One request can now be refused where it used to succeed — filing a tax return that does not agree with the ledger. What changed:') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li><code>POST /invoices/{invoice}/refund</code> — {{ __('pays back a customer’s overpayment — the unapplied credit on one of their payments — as a negative receipt from a bank or Undeposited Funds account. It takes refunded_receipt_id, refund_date, amount_cents (no more than the payment’s unapplied_cents), and deposit_to_account_id.') }}</li>
            <li><code>unapplied_cents</code> — {{ __('a receipt’s unapplied credit now also nets out what has been refunded from it, and a new refunded_cents shows that amount. A refund receipt carries refunded_receipt_id and from_invoice_id, and so does a refund cheque.') }}</li>
            <li>{{ __('Negative deposit lines') }} — {{ __('an account line on a deposit may have a negative amount_cents; only 0 is refused.') }}</li>
            <li>{{ __('Tax return adjustments') }} — {{ __('a tax return takes adjustments (kind, account_id, amount_cents, memo) and excluded_journal_line_ids; leave either out on an update to keep what is saved. Returns report other_adjustments_cents, adjustment_journal_entry_id, and the reconciliation against the tax payable account.') }}</li>
            <li><code>POST /tax-returns/{taxReturn}/file</code> — {{ __('answers 422 when the return does not agree with the tax payable account, unless accepted_difference_cents names the current difference. Filing posts the adjustments coded to other accounts, and voiding the return reverses that entry.') }}</li>
            <li>{{ __('OpenAPI 1.2.0') }} — {{ __('the spec documents all of the above.') }}</li>
        </ul>

        {{-- ─────────────── What's new in 1.1.0 for integrators ─────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('What\'s new in 1.1.0 for integrators') }}</flux:heading>
        <flux:text>
            {{ __('Nothing was removed or renamed, so a 1.0.0 client keeps working. What changed:') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li><code>423 Locked</code> — {{ __('PATCH, DELETE, and every POST /{resource}/{id}/{action} return 423 with Retry-After while a member has that record open in the web app. Never for GET or for creates; never for bank-reconciliations, stock-adjustments, or tax-return-payments, which take no edit lock; and a wrong-role contact still answers 404. Nothing is written on a 423, so the same request can be sent again unchanged.') }}</li>
            <li>{{ __('Negative invoice lines') }} — {{ __('unit_price_cents may be negative on an invoice line to record a discount as its own line. The invoice must still net above zero (since 1.6.0, exactly zero is fine too), or the request fails with 422 ("Use a credit memo for a net credit"). Credit memos and sales orders keep unit_price_cents at zero or above; only the credit memo of a refunded sales receipt, which has that sale\'s lines, accepts a negative one back.') }}</li>
            <li><code>balance_cents</code> / <code>unapplied_cents</code> — {{ __('an invoice now returns balance_cents (total less receipts applied less anything reconciled away by a journal entry) and a receipt returns unapplied_cents (the customer\'s credit on that receipt). To apply that credit later, re-save the receipt with its full header and the complete applications list — the list is replaced wholesale.') }}</li>
            <li><code>sales_rep_id</code> — {{ __('accepted on invoice and credit-memo create and update, and echoed in the response. The contact must be an employee in your organization; its id is the read-only Contact ID (API) on the employee dialog — see') }} <a class="underline" href="{{ route('docs.employees') }}" wire:navigate>{{ __('Employees') }}</a>{{ __('.') }}</li>
            <li>{{ __('Cheques repost') }} — {{ __('PATCH /cheques/{id} now reposts a posted cheque in place instead of returning 409; only a voided cheque is frozen.') }}</li>
            <li><code>payee_address</code> — {{ __('cheques accept and return a payee address block (line1, line2, city, region, postal_code, and a two-letter country). Omit it and the payee contact\'s billing address is used. Either way it is snapshotted onto the cheque, so editing the contact later never changes a cheque already written.') }}</li>
            <li>{{ __('No tax on receivable or payable cheque lines') }} — {{ __('a cheque line coded to Accounts Receivable or Accounts Payable names the customer or vendor it settles in lines.*.contact_id. The API insists on it only when you create a cheque that posts or PATCH one already posted; POST /cheques/{id}/post on a draft does not check, and a line without one falls back to the cheque\'s payee — so set it before you post. Any tax code on such a line is dropped: it comes back with tax_cents of 0 and the cheque total includes no tax for it. Nothing warns you — read the response back if you rely on the tax.') }}</li>
            <li>{{ __('Document numbers') }} — {{ __('the number you send on create is saved and must be unique per organization; a duplicate is a 422 naming the field rather than a server error. PATCH /deposits/{id} accepts a new deposit_no and checks it against every other deposit.') }}</li>
            <li>{{ __('Cheque numbers may repeat') }} — {{ __('cheque_no is required but no longer unique, so "EFT", "DD", or "e-transfer" can be reused on every payment made without a physical cheque. The web form only warns; the API accepts it silently.') }}</li>
            <li>{{ __('Items no longer overwrite API lines') }} — {{ __('when someone tags a line you created with a catalog item in the web app, the line keeps its own description, unit price, and tax; only the account follows the item.') }}</li>
            <li>{{ __('OpenAPI 1.1.0') }} — {{ __('the spec now documents /transfers, so a generated client covers every resource.') }}</li>
        </ul>

        {{-- ───────────────────── AI assistants (MCP) ───────────────────── --}}
        <x-docs.callout type="tip" heading="{{ __('Connecting an AI assistant?') }}">
            {{ __('Claude and other assistants connect over MCP, not this REST API. The server URL, a step-by-step setup for Claude and every tool they can call are on') }}
            <a class="underline" href="{{ route('docs.mcp') }}" wire:navigate>{{ __('AI assistants (MCP)') }}</a>{{ __('.') }}
        </x-docs.callout>

        {{-- ─────────────────────── Interactive reference ─────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Interactive reference') }}</flux:heading>
        <flux:text>
            {{ __('Every endpoint, request body, and response, generated from the OpenAPI spec.') }}
        </flux:text>
    </x-pages::docs.layout>

    {{-- Redoc renders the spec into its own self-contained UI. Loaded from a CDN
         (no app dependency); it fetches the public /api/v1/openapi.json.
         Pinned, not `latest`: Redoc 3 ships its standalone bundle as an ES module
         that reads the <redoc> tag's attributes itself, so a classic <script>
         left the reference blank when `latest` moved to 3.x. Version 3 is also
         what renders an OpenAPI 3.2 document. Its telemetry is switched off. --}}
    <div class="mt-6 rounded-lg border border-border overflow-hidden bg-white" wire:ignore>
        <redoc spec-url="{{ url('/api/v1/openapi.json') }}" hide-download-buttons disable-telemetry></redoc>
    </div>
    <script type="module" src="https://cdn.redoc.ly/redoc/v3.3.0/bundles/redoc.standalone.js" nonce="{{ Vite::cspNonce() }}"></script>
</section>
