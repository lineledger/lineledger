# LineLedger API v1 — Integration Guide

A company-scoped REST API over a single organization's books: **full CRUD on 26
resources**, plus the lifecycle actions (post, void, fulfill, file, complete) that
drive documents through the general ledger, read-only reports, and a sync feed.

> **Two documents, one API.** This guide is the narrative — auth, conventions,
> lifecycle, and worked examples. The complete per-endpoint reference is the
> machine-readable OpenAPI 3.2 spec (version `1.5.7`), served **unauthenticated** at
> **`GET /api/v1/openapi.json`** (source: `resources/api/openapi.yaml`). It covers
> every resource in [§3](#3-the-resource-map). Point your client generator at that;
> read this to understand how the API behaves.
>
> **The spec is the contract, and it's enforced.** Every request and response in
> LineLedger's API test suite is validated against the served spec, so a field,
> status code or enum the spec documents is what the API does. The examples in this
> guide are checked the same way: each `curl` must name a documented operation and
> send a body its schema accepts, and each response and error shown must match the
> spec.
>
> **Versions (`x-api-contract`).** The spec's `info.version` follows the app's
> release number. A patch release (1.5.3 → 1.5.4) may contain no API change at
> all; what changed for integrators is listed under "What's new" below, and a
> release with nothing to list says so. Breaking changes wait for `/api/v2`.
>
> **Connecting an AI assistant instead?** Assistants use the MCP servers, not this
> API: see **Documentation → AI assistants (MCP)** in the app (`/docs/mcp`).

## What's new in 1.6.0 for integrators

**The WooCommerce integration is in beta.** That means using the additions below together
to send a WooCommerce store's sales to LineLedger, which takes a plug-in LineLedger
doesn't ship, and not the REST API as a whole. It has been checked against WooCommerce's
documentation and source but not yet against a live store, and details may still change,
so try it on a test organization first, check the books for the first days of real sales,
and tell us how it goes in
[discussion #287](https://github.com/lineledger/lineledger/discussions/287).

Nothing was removed or renamed. A request that worked before gets a different answer
in four cases only. Fields that used to be ignored are now read: the sales-line
fields under "Line discounts" below, and on a deposit line `class_id`, `location_id`
and `sales_receipt_id` (a line that names a sales receipt is a receipt line, whatever
`account_id` it also carries). A payment that a deposit holds can no longer be voided
or re-amounted, and a foreign-currency payment can no longer go on a deposit (see "A
receipt on a deposit" below). A credit memo that has been refunded can no longer move to
another customer: a new `contact_id` is a `422` until the refund is removed. Those three
used to succeed and leave the books wrong. The spec got stricter and more complete:

- **OpenAPI 3.2.** The spec is now OpenAPI `3.2.1` and names its own public URL in
  `$self`.
- **`operationId` on every operation** — `listInvoices`, `getInvoice`,
  `createInvoice`, `postInvoice`, `voidInvoice`, `completeBankReconciliation`,
  `fileTaxReturn`, … — so generated clients get stable method names.
- **`sort` and `status` are enums.** Each list documents its own `sort` values
  and, where it has one, its own `status` values. The searched columns follow
  "Searches:" in each list's description. Behaviour is unchanged: an unknown
  `sort` is still ignored, and an unknown `status` still matches nothing.
- **Every operation lists the responses it can give**: `401`, `403`, `429` and
  `500` everywhere, `404` wherever there's an id in the path, `422` on every write
  (including a delete refused by a closed period) and `423` where edit locks apply.
  The new `TooManyRequests` response documents `Retry-After` and `X-RateLimit-*`.
- **Examples** on every request body, response and error, taken from a sample
  Canadian company's real output.
- **Errors are RFC 9457 problem objects.** Every error now also carries `type`,
  `title`, `status` and `detail` next to the `message` it always had (`detail` and
  `message` are the same text). `type` is a URI ending in a stable slug
  (`period-locked`, `already-voided`, `record-being-edited`, …) that resolves to a
  page explaining it, so you can branch on the kind of error instead of its
  wording. Ask for `application/problem+json` in `Accept` to get that content
  type. See [§6](#6-error-reference).
- **RateLimit fields.** Every response carries `RateLimit-Policy` and `RateLimit`
  (the IETF httpapi syntax) alongside `X-RateLimit-*`.
- **Retries are safe: `Idempotency-Key` on every POST.** Send a unique key with a
  create or an action, and a retry returns the stored response (marked
  `Idempotent-Replayed: true`) instead of creating or posting twice. See
  [§5.4](#54-retries-and-idempotency).
- **Conditional writes: `ETag` and `If-Match`.** Every record now carries
  `row_version`, `created_at` and `updated_at`, and single-record responses send
  `ETag: "<row_version>"`. Send it back as `If-Match` on an update, delete or action
  and the write is refused with `412` if the record changed in between. See
  [§2.4](#24-versions-etag-and-if-match).
- **Incremental sync.** Every list takes `updated_since` (records changed since,
  oldest first, paged by `cursor`), and the new `GET /deletions` lists what was
  deleted. See [§2.5](#25-keeping-in-sync), which has a worked example for
  [customers](#keeping-customers-in-step-with-another-system).
- **Contacts return `is_active`.** Customers, vendors and employees always accepted
  it; now they report it too, so a sync can tell when someone was made inactive.
- **Reports over REST.** `GET /reports/trial-balance`, `profit-and-loss`,
  `balance-sheet`, `cash-flow`, `general-ledger`, `ar-aging`, `ap-aging` and
  `sales-tax` return the organization's reports as JSON, in integer cents of the
  home currency. Each computes its figures in the same code as the matching MCP
  tool (or, for the agings, the web report), so the answers agree. A new read-only
  `reports:read` scope covers them all, and each also accepts its domain's scope.
  `GET /invoice-lines` searches lines across invoices like the MCP `invoice-lines`
  tool. See [§3.1](#31-reports) and [§5.5](#55-month-end-trial-balance).
- **Sales receipts.** `/sales-receipts` records a sale that was paid on the spot, with
  no invoice and nothing owed: an online order paid at checkout, a counter sale. The
  customer is optional (a guest checkout has none), `reference` takes the payment
  processor's transaction id, and `currency_code` a sale in a foreign currency. It
  has `post` and `void`, its own `sales-receipts:read` and `sales-receipts:write`
  scopes (`sales:read` and `sales:write` cover them), and everything else a document
  has. Don't confuse it with `/receipts`, which are payments against invoices. See
  [Sales receipts](#sales-receipts).
- **Deposits take sales receipts.** A deposit line accepts and returns
  `sales_receipt_id` beside `customer_receipt_id`, so a card payout is one deposit:
  the sales receipts it covers plus a negative line for the processor's fee. See
  [Card payouts](#card-payouts). Deposit lines on an account also accept and return
  `class_id` and `location_id`.
- **Refund a sales receipt in one call.** `POST /sales-receipts/{id}/refund` gives a
  paid sale back, whole or line by line. It writes and posts two documents in one
  transaction: a credit memo for what is refunded, and the card refund that pays that
  credit memo back (a receipt with a negative amount), and returns both. Leave `lines`
  out to refund the whole sale; `null` or an empty list is a `422`. The sales
  receipt then reports `refunded_cents` and its `refunds`, refuses a refund of more
  than it has left, and can't be voided, deleted or edited below what was refunded
  until the refund is undone; a credit memo made this way reports `sales_receipt_id`.
  The key needs `sales-receipts:write` only, though its creator must be allowed to
  create credit memos and receipts. See
  [Refunding a sales receipt](#refunding-a-sales-receipt).
- **Line discounts, and the rest of what a sales line stores.** Lines on invoices,
  credit memos, sales orders and sales receipts accept and return
  `line_discount_pct` / `line_discount_cents`, `service_date`, `class_id` and
  `location_id`; invoice lines also `line_markup_pct` / `line_markup_cents`, and an
  invoice its own `document_discount_pct` / `document_discount_cents`. The web app
  has always saved these, but the API neither returned nor accepted them, so an
  invoice discounted in the web app lost its discount, and changed its total, when a
  client read it and sent it back. A discount or markup is a percentage, and its
  `_cents` field the amount that works out to. **If you already send any of these
  fields**, they were ignored before: they take effect now, and a value out of range,
  or an amount with no percentage where only a percentage is taken (see the next
  item), is a `422`. See
  [What a sales line carries](#what-a-sales-line-carries).
- **Tax as it was charged.** For a sale another system has already taxed, such as an
  online order, invoices, sales receipts and credit memos take the tax as that system
  worked it out. A line's `tax_override_cents` and `secondary_tax_override_cents` are
  the tax for each of its tax codes, used in place of the computed amount.
  `prices_include_tax` on the document makes its prices gross, with the tax taken out of
  each line's amount, so a line's total is exactly quantity × price. And a line's
  discount can be an amount, as a coupon is: `line_discount_cents` with no percentage,
  which on these three documents is no longer a `422`. All three are returned on every
  read. See [Recording tax as it was charged](#recording-tax-as-it-was-charged).
- **A receipt on a deposit is protected.** Customer payments (`/receipts`) and sales
  receipts report a read-only `deposit_id`: the deposit that has moved them from
  Undeposited Funds to the bank. While it is set, voiding the receipt, or changing
  its amount or `deposit_to_account_id`, is a `422` naming the deposit; take it off
  the deposit (or delete the deposit) first. Its other fields can still change.
  Before, those requests succeeded and left the bank holding money for a sale that
  was gone or another size. `row_version` and `updated_at` now move when a deposit
  takes or releases a receipt, so `If-Match` and `updated_since` see it.
- **Foreign-currency receipts don't go through Undeposited Funds.** Putting a
  foreign-currency payment or sales receipt on a deposit is a `422`: the deposit
  could only clear the foreign figure, not the home value Undeposited Funds holds, and
  the difference stayed there for good. Receive foreign money straight into the bank
  account. A sales receipt into a bank account in a foreign currency must be in that
  currency.
- **Sales orders can be sent back as read.** A sales order line takes `qty_ordered`
  (what a read returns) as its quantity when `quantity` is left out; before, an item
  line sent back fell to a quantity of 1. On sales orders and credit memos a Discount
  item line accepts the negative `unit_price_cents` it is returned with.
- **Impossible figures are a `422`, not a `500`.** On invoices, sales receipts, credit
  memos and sales orders: a quantity × unit price above 9,999,999,999.99; a line
  discount, markup or invoice discount that comes to more than 21,474,836.47; and an
  `fx_rate` that gives the document no home value. Each names the field.
- **Lines keep the order you send them.** On an invoice, bill, credit memo, sales
  order or deposit, a line that left out the first optional field (`description`,
  on the documents with priced lines) was saved after the lines that sent it. With a
  Subtotal or percentage Discount line, which work on the lines above them, that
  could change the amounts. Lines are now saved in the order of the request.
- **Three refusals got clearer.** An account's type change refused because it's a
  system account or has transactions is now a validation error on `subtype`
  (still `422`, same message, now with `errors`). A zero-total invoice, sales
  receipt, credit memo or cheque reaching the poster is a client-safe `zero-total`
  problem rather than the generic "This document could not be posted." text.
- **Spec corrections.** The list `meta` now documents everything it always
  returned (`from`, `to`, `path` and the pager `links`); a `409` refusing a delete
  documents its `blockers`; and an item's `income_account_id` is documented as
  nullable — it's still required when you create or update an item, but an item
  stored without one (an import, or older data) returns `null`.

## What's new in 1.5.6 for integrators

- **Mixed-use expenses.** Bill and cheque lines on an Expense account accept
  `business_use_percent` (above 0, at most 100) and book only that share of the
  line and of each tax; they report the receipt's pre-tax amount as
  `full_amount_cents`. Accounts accept and report a default `business_use_percent`,
  which the API never applies for you. The organization's Features switch only
  hides the field in the web app; the API honours the percent either way. See
  [Business use](#business-use-mixed-use-expenses).
- **Fixed assets take `prior_depreciation_cents`.** Depreciation already in the books
  before the asset was registered, at most `cost_cents − salvage_value_cents`. It
  covers the schedule's earliest months, so automatic depreciation never books them,
  and nothing is posted. Omitted on update, it stays as it was.

## What's new in 1.5.5 for integrators

- **Accounts take a second default tax code.** Accounts accept and report
  `default_secondary_tax_code_id` beside `default_tax_code_id` (for example QST
  beside GST). It must differ from the first, and when an account ends up with no
  `default_tax_code_id` the second code moves into that slot.
- **Invoices carry `contract_contact`.** Who at the customer the contract was signed
  with (up to 100 characters), printed beside the P.O. number. Leaving it out of an
  update clears it.
- **Invoice numbers can carry a fixed suffix.** An invoice created without
  `invoice_no` is numbered like one from the form: when the organization sets a
  suffix under Settings → Invoices → Numbering, the number is a counter followed by
  that suffix (`877/027`).

## What's new in 1.5.4 for integrators

- **Payments take their own exchange rate.** Receipts and bill payments accept an
  optional `fx_rate` (home units per foreign unit, sent as a string) and report it.
  Left out on create, a payment takes the rate on file when it first posts; left
  out on update, the saved rate is kept. See [§5.3](#53-invoice--payment-end-to-end).
- **So do documents.** Invoices, bills, credit memos, cheques and deposits in a
  foreign currency accept and report `fx_rate` the same way. On a home-currency
  document it's a `422`.
- **UK VAT Flat Rate Scheme** on tax agencies, and the VAT return's boxes under it.
  See [§4.2](#42-uk-vat-returns-and-the-flat-rate-scheme).
- **MCP only:** an organization that turns off **Allow AI features** refuses both
  MCP servers with `403`. The REST API is not affected.

## What's new in 1.5.1 – 1.5.3 for integrators

Nothing changed in the API.

## What's new in 1.5.0 for integrators

- **A key can do no more than its creator.** A key is capped at what the person
  who created it may do in the organization now, and loses whatever they lose
  (`403 insufficient-permission`). A key whose creator's account is deleted or
  removed from the organization stops working.
- **Delete posted documents.** `DELETE /{resource}/{id}?permanent=true` deletes a
  draft, posted or voided invoice, receipt, credit memo, bill, bill payment, cheque,
  deposit, transfer or journal entry as if it was never entered (`204`, optional
  `reason`), or answers `409` with `blockers`, or `422` for a closed period. New
  `POST …/void` endpoints void; a plain `DELETE` of a posted document still voids,
  with a `Deprecation` header. See [§4](#4-document-lifecycle).
- **Deleting a list record is permanent, and refused while it's used.** `DELETE`
  on an item, asset category, account, contact, tax code, payment method or terms
  removes it for good, or answers `409` naming where it's used. Contacts used to be
  soft-deleted.
- **Journal entries a document or a void created are protected.** A `PATCH` of a
  void's reversing entry is a `409`; a `DELETE` of it, or of an entry an invoice,
  bill or filed return posted, is a `422`. Void the document instead.
- **Read-only organizations.** A hosting layer can make an organization read-only;
  every write then answers `403 organization-read-only`.
- **Two-factor for API keys.** With `api` in the server's `TWO_FACTOR_REQUIRED_FOR`,
  creating a key needs two-factor authentication. Existing keys keep working.

## What's new in 1.4.6 for integrators

Nothing changed in the API.

## What's new in 1.4.5 for integrators

- **`customer_po` on invoices.** `POST` and `PATCH /invoices` accept it (up to 100
  characters) and the invoice returns it; it used to be dropped silently.
- **Credit memo lines take a negative quantity**, for a re-charged substitute.
- **A credit memo's total must be above zero**: `422` on `lines` before anything
  is saved.

## What's new in 1.4.4 for integrators

- **Payment accounts are checked.** A receipt's `deposit_to_account_id` must be a
  bank or Undeposited Funds account and a bill payment's `paid_from_account_id` a
  bank or credit card; anything else is a `422`. **An integration that posted to a
  clearing account must switch.**
- **Transfers** accept accounts switched on with *Include in transfers*, and
  refuse receivable and payable accounts.

## What's new in 1.4.1 – 1.4.3 for integrators

Nothing changed in the API.

## What's new in 1.4.0 for integrators

- **Journal lines on foreign-currency accounts carry their foreign amount.** See
  [§2.3](#23-journal-lines-on-foreign-currency-accounts).
- **Applications are checked against the database.** Every invoice or bill a
  payment applies to, and every receipt on a deposit, must be posted, belong to the
  organization and match the payment's contact and currency (`422` otherwise).
- **Restored organizations get their keys back revoked.** A backup never holds a
  key's secret: after a restore, create new keys.

## What's new in 1.3.0 – 1.3.1 for integrators

Nothing changed in the API.

## What's new in 1.2.0 for integrators

No endpoint or field was removed or renamed. Two responses change meaning and one action
can now refuse a request it used to accept; everything else is additive.

- **Filing a tax return checks it against the ledger.** `POST /tax-returns/{id}/file`
  answers `422` when the return's net differs from the agency's tax payable account,
  unless the body's `accepted_difference_cents` names that exact difference in cents
  (the `422` doesn't carry the figure; work it out from the return and the payable
  account, and send it only once a person has accepted it). `POST /tax-returns/{id}/void`
  also reverses the journal entry filing posted for the return's adjustments.
- **Tax returns take `adjustments`** on create and update: each has a `kind`
  (`collected`, `paid` or `other`), an `account_id`, a non-zero `amount_cents` and an
  optional `memo`. Coded to the agency's tax payable account, an adjustment only changes
  the return; coded to any other account, filing posts it against the payable account.
  Responses add `adjustments`, `other_adjustments_cents`,
  `adjustment_journal_entry_id` and `reconciliation`. On a `PATCH`, leaving out
  `adjustments` or `excluded_journal_line_ids` keeps the saved values (1.1.0 cleared
  the excluded lines).
- **`unapplied_cents` on a receipt nets out refunds**, and a refund receipt reports 0
  rather than its negative amount. Receipts add `refunded_cents`, `credit_memo_id`,
  `refunded_receipt_id` and `from_invoice_id`; cheques add `refunded_receipt_id` and
  `from_invoice_id`.
- **`POST /invoices/{id}/refund`** refunds a customer's overpayment by card. See
  [§5.3](#53-invoice--payment-end-to-end).
- **Deposit lines accept a negative `amount_cents`** (a card refund or a fee); only 0 is
  refused. A deposit whose refunds outweigh its receipts posts with a negative total.
- **Journal entries.** `DELETE` refuses a draft that another document created (`422`).
  Updating a posted entry checks both its old and new date against the lock date and
  refuses one with a line a completed reconciliation ticked.
- **Paid and refunded documents.** Editing an invoice below what its receipts applied,
  editing a credit memo below its refunds, and voiding a refunded credit memo or
  payment all answer `422`.
- **The OpenAPI spec is version `1.2.0`.** The MCP servers report 1.2.0 and speak
  protocol revision 2026-07-28, with no `Mcp-Session-Id` header.

## What's new in 1.1.0 for integrators

No endpoint or field was removed or renamed. One requirement was added: a cheque line
coded to Accounts Receivable or Payable now needs `lines.*.contact_id` to post (see
[Cheques](#cheques)); everything else is additive. Each item is checked against the
1.1.0 controllers, requests and resources.

- **`423 Locked` on a record someone is editing.** `PATCH`/`PUT`, `DELETE` and every
  `POST /{resource}/{id}/{action}` return `423` with a `Retry-After` header while a
  member has that record open in the web app. Never for `GET` or for creates; never
  for `bank-reconciliations`, `stock-adjustments` or `tax-return-payments`, which
  take no edit lock; and a wrong-role contact (`/vendors/{id}` on a customer) still
  answers `404`, not `423`. See [Being edited (423)](#being-edited-423).
- **Negative invoice lines.** `unit_price_cents` may be negative on an invoice line
  (a discount or credit). The invoice must still net **above zero**, or the request
  fails with `422` — a net credit is a credit memo. Credit memos and sales orders
  keep `unit_price_cents >= 0`. See [§2](#2-conventions).
- **`balance_cents` on invoices, `unapplied_cents` on receipts.** The server's own
  figures for what is still owed and what a receipt has not yet applied — stop
  computing `total_cents - amount_paid_cents`. See
  [§5.3](#53-invoice--payment-end-to-end).
- **`sales_rep_id` on invoices and credit memos.** Accepted on create and update and
  echoed in the response. The contact must be an employee (`is_employee = true`) in
  the calling key's company. See [§8](#8-reference-foreign-key-tables-per-company).
- **`PATCH /cheques/{id}` reposts a posted cheque** instead of returning `409`; only a
  voided cheque is frozen. Cheques also take `payee_address`, carry no tax on Accounts
  Receivable / Payable lines, and accept a `cheque_no` that may repeat. The one new
  requirement: `lines.*.contact_id` on an AR/AP line when the cheque posts. See
  [Cheques](#cheques).
- **Document numbers are now validated everywhere.** A duplicate `bill_no`,
  `deposit_no` or bill-payment `payment_no` is a `422` naming the field, as
  `invoice_no`, `credit_memo_no` and `receipt_no` already were, and
  `PATCH /deposits/{id}` checks the same way. Server-assigned numbers skip any that
  already exist. See [§2.2](#22-document-numbers).
- **The OpenAPI spec is version `1.1.0`** and now documents `/transfers`, which was
  missing, so a generated client covers every resource in [§3](#3-the-resource-map).

Rate limits are unchanged: 120 requests/minute per IP and 60 per key
([§1.2](#12-rate-limits)).

---

## 1. Authentication

All requests authenticate with a **company-scoped API key**.

- A key belongs to exactly one company. The key implies the company on
  every request — there is **no** `{company}` in the URL.
- A user with the **Owner** or **Admin** role on a company can mint, rotate,
  and revoke keys from **Settings → Security → API keys** in the web UI.
- Keys are shown **once** at creation. We store only a SHA-256 hash, plus
  the prefix and last 4 characters for display. Lost keys must be rotated.

Send the key on every request as a bearer token:

```http
Authorization: Bearer ll_live_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

`X-Api-Key: <token>` is accepted as a fallback if you can't set a bearer
header.

**Auth failures** return `401` with an `unauthenticated` problem ([§6](#6-error-reference)):

```json
{
  "type": "https://ledger.example.com/docs/api/problems/unauthenticated",
  "title": "Unauthenticated",
  "status": 401,
  "detail": "Invalid API key",
  "message": "Invalid API key"
}
```

Reasons: missing header, unknown token, revoked key.

**Rotation:** rotating a key in the UI creates a new key and immediately
revokes the old one. Plan for short-lived overlap by deploying the new
key first, then rotating (or accept brief 401s during rollout).

### 1.1 Scopes

A key can be restricted to a set of **abilities**. There are two grains:

| Grain | Example | Meaning |
|---|---|---|
| Domain | `sales:write` | Everything under sales — customers, sales orders, invoices, receipts, sales receipts, credit memos. |
| Resource | `invoices:read` | Just that one resource. |

The seven domains are `sales`, `purchases`, `banking`, `accounting`, `inventory`,
`tax`, and `settings`. Resolution rules, most to least specific:

- **A key with no abilities has full access.** This is the default for keys minted
  before scopes existed, and for keys created without selecting any.
- An exact grant matches.
- A `:write` grant satisfies the matching `:read` requirement.
- A **domain** grant is a superset of every resource under it — `sales:write`
  satisfies `invoices:write`, `customers:read`, and so on.

Every read endpoint requires `{resource}:read`; every write and every action
endpoint requires `{resource}:write`. `reports` is a read-only resource under
`accounting`: there is no `reports:write`. Each report also accepts the scope of
its own domain ([§3.1](#31-reports)).

A resource's `:write` covers its actions, and some actions write more than that
resource. **A key with `sales-receipts:write` can refund**: `POST
/sales-receipts/{id}/refund` posts a credit memo and pays the money out of the account
it names, which can be a bank account, without `credit-memos:write` or
`receipts:write`. In the same way `invoices:write` and `credit-memos:write` cover their
own `refund`, and `sales-orders:write` covers `fulfill`, which creates an invoice. Give
those scopes only to a key that should be able to.

A key without the scope gets a `403` `insufficient-scope` problem:

```json
{
  "type": "https://ledger.example.com/docs/api/problems/insufficient-scope",
  "title": "Insufficient scope",
  "status": 403,
  "detail": "This API key is not permitted to perform the \"invoices:write\" action.",
  "message": "This API key is not permitted to perform the \"invoices:write\" action."
}
```

A key never does more than the person who created it may do in the organization:
when their role doesn't allow it, the `403` is `insufficient-permission` instead.

### 1.2 Rate limits

Two limits apply, whichever is hit first:

| Limit | Bucket |
|---|---|
| **120 / minute** | per client IP |
| **60 / minute** | per API key |

Exceeding either returns `429` with `Retry-After` and `X-RateLimit-*` headers. The
throttle runs *before* key authentication, so requests with bad keys are limited too
— which is the point: it caps brute-forcing the key lookup.

Every response also carries the IETF httpapi fields, so a client can pace itself
before it hits the limit:

```http
RateLimit-Policy: "key";q=60;w=60, "ip";q=120;w=60
RateLimit: "key";r=57
```

`r` is what's left of this key's minute. On a `429`, `RateLimit` adds `t`, the
seconds until the window resets (the same as `Retry-After`).

---

## 2. Conventions

| Aspect | Rule |
|---|---|
| Base URL | `/api/v1` |
| Content type | `application/json` for both request and response |
| Money | All money fields are **integer cents** (e.g. `total_cents: 10500` = $105.00). Never floats. |
| Quantities | Strings, up to 4 decimal places (e.g. `"quantity": "1.5"`). |
| Negative lines | `unit_price_cents` may be **negative** on an invoice or sales receipt line to record a discount or credit as its own line (e.g. a coupon, or a member discount posted to a contra-revenue account). `quantity` stays positive — the sign lives on the price. The document's **total must stay above zero**; a net credit is a credit memo, not an invoice. Credit memos and sales orders reject a negative price, except when you edit the credit memo of a [refunded sales receipt](#refunding-a-sales-receipt), which has that sale's lines. For a discount on one line, see [What a sales line carries](#what-a-sales-line-carries). |
| Negative quantities | `quantity` may be **negative** on a credit memo line, but not zero (`"0"` and `"0.00"` are both refused). Use it when a credit memo refunds one item and re-charges the customer for a substituted one: `"quantity": "-1"` × `unit_price_cents: 19500` is a −$195.00 line, Sales by Item counts it as one sold, and it posts as a **credit** to its account (and to tax payable, if it is taxed). `unit_price_cents` stays at 0 or above. The credit memo **total must stay above zero**; the check runs on the lines' pre-tax subtotal, draft or not. |
| Prices that include tax | On an invoice, sales receipt or credit memo, `prices_include_tax: true` makes every `unit_price_cents` a price **including** tax. A line's total is then exactly quantity × price (plus its markup, less its discount), the tax is taken out of that amount instead of added to it, and `amount_cents` is the gross amount. `line_subtotal_cents`, `subtotal_cents`, `tax_cents` and `total_cents` mean what they always do. Default `false`; an update that leaves it out keeps the document's setting. See [Recording tax as it was charged](#recording-tax-as-it-was-charged). |
| Tax as charged | On a line of those three documents, `tax_override_cents` and `secondary_tax_override_cents` are the tax for `tax_code_id` and `secondary_tax_code_id` exactly as another system charged it, used in place of the computed amount. Each needs its tax code on the same line and takes the line's sign (zero is always allowed). Left out, the tax is worked out from the rate, as it always was. |
| Document numbers | Optional on create for every numbered document except sales orders (`invoice_no`, `bill_no`, `deposit_no`, …); omit the field and the server assigns the next free number. **Unique per organization** — a duplicate is a `422` naming the field. See [§2.2](#22-document-numbers). |
| Dates | ISO `YYYY-MM-DD`. |
| Timestamps | ISO 8601 in the response. |
| Single resource | `{ "data": { … } }`. |
| Collection | `{ "data": [ … ], "meta": { … }, "links": { … } }`. |
| Created | `201` with the resource. |
| Updated / action | `200` with the resource. |
| Deleted (draft) | `204` with an empty body. |
| Voided (posted) | `200` with the voided resource — **not** 204. See [§4](#4-document-lifecycle). |

> **Why cents and string quantities?** The whole accounting engine is
> integer-cents end-to-end to avoid float drift. Quantities are strings
> so `"0.0001"` round-trips correctly.

### 2.1 Listing, filtering, sorting, pagination

Every `index` endpoint accepts the same query parameters. Which columns are
searchable and sortable varies per resource. In the OpenAPI spec each list's
`sort` and `status` parameters carry an `enum` of the values it accepts, and its
description names the searched columns after "Searches:".

| Param | Effect |
|---|---|
| `page` | Page number (1-based). |
| `per_page` | Page size. Default **25**, capped at **100** — larger values are clamped, not rejected. |
| `search` | Case-insensitive `LIKE` across that resource's text columns (e.g. `invoice_no`, `memo`). |
| `status` | Exact match on the status column, where the resource has one. |
| `from` / `to` | Inclusive date range on the resource's document date, where it has one. |
| `sort` + `direction` | Sort by a **whitelisted** column, `asc` or `desc`. An unrecognized `sort` is silently ignored and the resource's default ordering applies. |
| `updated_since` | Sync feed: only records changed at or after this moment, oldest change first, paged by `cursor` — see [§2.5](#25-keeping-in-sync). `sort` and `direction` are ignored with it. |
| `cursor` | With `updated_since`: the previous page's `meta.next_cursor`. |

```http
GET /api/v1/invoices?status=posted&from=2026-01-01&to=2026-03-31&sort=invoice_date&direction=desc&per_page=50
```

```json
{
  "data": [ { "id": 901, "invoice_no": "INV-000123", "…": "…" } ],
  "meta": { "current_page": 1, "from": 1, "to": 50, "per_page": 50, "total": 214, "last_page": 5, "path": "…", "links": [ … ] },
  "links": { "first": "…", "last": "…", "prev": null, "next": "…" }
}
```

### 2.2 Document numbers

Every numbered document except sales orders takes its number on create. Omit the
field and the server assigns the next free number in the organization's own format
(`INV-000124`, `DEP-000012`, …), skipping any that already exist.

| Resource | Field | On `PATCH`/`PUT` |
|---|---|---|
| `invoices` | `invoice_no` | ignored |
| `bills` | `bill_no` | ignored |
| `credit-memos`, `POST /sales-receipts/{id}/refund` | `credit_memo_no` | ignored |
| `receipts`, `POST /credit-memos/{id}/refund`, `POST /invoices/{id}/refund`, `POST /sales-receipts/{id}/refund` | `receipt_no` | ignored |
| `sales-receipts` | `sales_receipt_no` | ignored |
| `sales-orders` | `order_no` | not accepted on create or update; always server-assigned |
| `bill-payments`, `tax-return-payments` | `payment_no` | ignored |
| `deposits` | `deposit_no` | accepted |
| `journal-entries` | `entry_no` | accepted |
| `transfers` | `transfer_no` | ignored |
| `cheques` | `cheque_no` (**required**) | accepted |
| `assets` | `asset_no` | ignored |
| `stock-adjustments` | `adjustment_no` | ignored |
| `tax-returns` | `tax_return_no` | ignored |

Numbers are **unique per organization**. Sending one that already exists fails
validation with a `422` naming the field — on `PATCH /deposits/{id}` too, which
checks against every deposit but the one being edited. Two exceptions:

- **`cheque_no` may repeat.** "DD", "EFT" or "e-transfer" are ordinary labels for a
  payment made without a physical cheque, and the API accepts a reused number
  silently (the web form only warns).
- **`entry_no` and `transfer_no` are not checked by validation.** The database's own
  unique index refuses a duplicate instead, so it does not come back as a field
  error. Supply these only from a source you know is unique.

Where the table says *ignored*, the number is fixed once the document exists —
sending the field on an update neither errors nor changes anything. Invoices, credit
memos, receipts, sales receipts, bills, bill payments and deposits can be renumbered in the web app;
transfers, assets, stock adjustments, tax returns and tax-return payments keep the
number they were created with. Because a number you supply is unique, it also works
as a retry guard: create with your own number, and a retried request that would
duplicate it gets a `422` instead of a second document (see
[§5.4](#54-retries-and-idempotency)).

### 2.3 Journal lines on foreign-currency accounts

A journal entry balances in **home** cents (`debit_cents` / `credit_cents`). A line on
a foreign-currency account — a foreign bank or credit card, or a per-currency Accounts
Receivable / Payable control — also records what it moved in that account's currency,
so the period-end revaluation restates real foreign balances and the AR/AP
reconcilers see the line. Send what you know and the server works out the rest:

| You send | The server works out |
|---|---|
| home cents + `foreign_debit_cents`/`foreign_credit_cents` + `fx_rate` | nothing; the three must agree: home within `max(1, round(fx_rate ÷ 2))` cents of foreign × rate, per side |
| home cents + foreign cents | `fx_rate`, from the two amounts |
| home cents (+ `fx_rate`) | the foreign amount |
| `debit_cents: 0, credit_cents: 0` + foreign cents (+ `fx_rate`) | the home amount, rounded half-up |

A missing `fx_rate` is the rate on file for `entry_date` — the one a foreign document
dated that day would lock (manual rate first, then the daily fetched rate). With none
on file the line fails with a `422` on `lines.N.fx_rate`. Rates are home units per 1
foreign unit (`"1.35"`: one USD is 1.35 CAD), above zero, at most 8 decimal places.
`currency_code` is optional and must be the account's own currency. Home amounts
worked out from foreign ones are rounded line by line; when the entry balances exactly
before that rounding but not after, the difference goes a cent at a time onto the
largest of those lines. Nothing is worked out for a line on a home-currency account: it
keeps a foreign memo only when the memo comes complete — `currency_code`, `fx_rate` and
a foreign amount on the same side as the home amount, the way a foreign document's legs
carry one — and anything less is a `422`. Responses carry `currency_code`, `fx_rate`, `foreign_debit_cents` and
`foreign_credit_cents` on every line — `null`/`0` on a line without a memo.

Opening a USD bank account (id 42) with 10,000.00 USD at 1.35 against Opening Balance
Equity (id 17); the bank line comes back with `debit_cents: 1350000`:

<!-- openapi: POST /journal-entries request -->
```json
{
  "entry_date": "2026-03-01",
  "memo": "Opening balance — USD Chequing",
  "lines": [
    { "account_id": 42, "debit_cents": 0, "credit_cents": 0, "foreign_debit_cents": 1000000, "fx_rate": "1.35" },
    { "account_id": 17, "debit_cents": 0, "credit_cents": 1350000 }
  ]
}
```

### 2.4 Versions, ETag and If-Match

Every record carries a **`row_version`**, a number that moves whenever the record
changes: its own fields, its lines, its status (posted, paid, voided), whether the
change came from the API, the web app or another document (a payment applied to an
invoice moves the invoice). `created_at` and `updated_at` (UTC) come with it.
Cached balances recomputed from the ledger don't move it on their own:

- **A contact's balance** moves neither `row_version` nor `updated_at`. Posting an
  invoice or a payment isn't a change to the customer.
- **An account's `balance_cents`** moves `updated_at` but not `row_version`, so the
  account comes back in an `updated_since` list with its new balance while an
  `If-Match` you hold for it stays good.

Responses that carry one record (show, create, update and actions) send it as the
**`ETag`**:

```http
HTTP/1.1 200 OK
ETag: "7"
```

Send it back as **`If-Match`** on `PATCH`/`PUT`, `DELETE` or an action, and the write
only happens if nobody changed the record since you read it:

```bash
curl -s -X PATCH "https://your-host/api/v1/invoices/901" \
  -H "Authorization: Bearer $KEY" \
  -H 'If-Match: "7"' \
  -H "Content-Type: application/json" \
  -d @invoice.json
```

- **Unchanged:** the write runs and the response carries the new `ETag`.
- **Changed:** `412` `precondition-failed`, nothing is written, and the response's
  `ETag` is the current version. Read the record again, reapply your change, retry.
- `If-Match: *` matches any version; weak tags (`W/"7"`) never match. Without
  `If-Match` nothing changes: the last write wins, as before.
- An organization's writes are taken one at a time, so you can send several at once. If
  the record in the URL changes while your request waits its turn, or waits for someone
  saving it in the web app, the request is stopped and nothing is saved: a `412` when it
  carried `If-Match`, otherwise a `5xx`. Send it again.
- Posting in a foreign currency with no `fx_rate`, and no rate on file, looks the rate up
  first, and your other writes wait for that. Send `fx_rate` if you have it.
- The check runs when the request starts and again inside the write's transaction
  with the record locked, so a change that lands in between is still caught.
- Two API clients, or an API client and someone in the web app, are covered alike —
  including the resources edit locks don't cover (`bank-reconciliations`,
  `stock-adjustments`, `tax-return-payments`).
- Don't read meaning into the numbers beyond "different means changed": a new
  record may start above 1, and one save can move it by more than one.

### 2.5 Keeping in sync

To keep a copy of the organization's records in step, poll each list with
**`updated_since`** and the deletions feed with **`since`**:

```bash
# First run: everything, oldest change first.
curl -s "https://your-host/api/v1/invoices?updated_since=1970-01-01&per_page=100" -H "Authorization: Bearer $KEY"

# Follow meta.next_cursor until it's null:
curl -s "https://your-host/api/v1/invoices?updated_since=1970-01-01&per_page=100&cursor=eyJpbnZvaWNlcy…" -H "Authorization: Bearer $KEY"

# Next run: from the newest updated_at you stored.
curl -s "https://your-host/api/v1/invoices?updated_since=2026-05-21T09:30:00Z" -H "Authorization: Bearer $KEY"

# And what was deleted since your last run:
curl -s "https://your-host/api/v1/deletions?since=2026-05-21T09:30:00Z" -H "Authorization: Bearer $KEY"
```

- `updated_since` takes an ISO 8601 date or date-time; without an offset it's UTC.
  The bound is **inclusive**, so the record you stopped at comes back once: compare
  `row_version` and skip it (for accounts compare `balance_cents` too, see
  [§2.4](#24-versions-etag-and-if-match)).
- A sync page carries `meta.next_cursor` (and `prev_cursor`) instead of page counts,
  and the order is fixed (`updated_at`, then `id`), so rows can't shift between
  pages while you read. Other filters (`status`, `from`/`to`, `search`) still apply.
- **`GET /deletions`** lists `{resource, id, document_number, deleted_at}` for every
  record deleted at or after `since`, oldest first, paged by `cursor` (`per_page` up
  to 500). Deleting a posted document lists the journal entries it posted too, and
  a contact that was both a customer and a vendor appears once for each. Each row
  appears only if your key could read that resource.
- **After an organization is restored from a backup**, ids change and the deletions
  feed starts empty: resync from scratch.

#### Keeping customers in step with another system

A shop or CRM that holds the same customers needs two things on a schedule: the
customers that changed here, and the ones that are gone.

```bash
# First run: every customer, oldest change first.
curl -s "https://your-host/api/v1/customers?updated_since=1970-01-01&per_page=100" -H "Authorization: Bearer $KEY"

# The next page, until meta.next_cursor is null:
curl -s "https://your-host/api/v1/customers?updated_since=1970-01-01&per_page=100&cursor=eyJjb250YWN0cy…" -H "Authorization: Bearer $KEY"

# Every run after that: from the newest updated_at you stored.
curl -s "https://your-host/api/v1/customers?updated_since=2026-05-21T09:30:00Z&per_page=100" -H "Authorization: Bearer $KEY"

# And the customers deleted or merged away since your last run:
curl -s "https://your-host/api/v1/deletions?since=2026-05-21T09:30:00Z" -H "Authorization: Bearer $KEY"
```

- **Match on `id`.** Store it with your own record when you create or first match the
  customer. Names and emails change.
- **Only real changes appear.** An edit to the customer's details does; an invoice or
  payment posted to them doesn't.
- **Your own writes appear too.** After you `PATCH` a customer it's in the next run's
  list. Store the `row_version` from the response and skip the row if it still
  matches, or the two systems will keep updating each other. A `PATCH` that changes
  nothing moves nothing.
- **A customer made inactive stays in the list**, with `is_active: false`.
- **A deleted customer** is no longer listed and answers `404`; it's in
  `GET /deletions` with `resource: "customers"`. So is one merged into another
  customer: its invoices and payments now belong to the one that was kept.

---

## 3. The resource map

Every resource follows the **same five-route shape**:

```
GET    /api/v1/{resource}             index    → {resource}:read
GET    /api/v1/{resource}/{id}        show     → {resource}:read
POST   /api/v1/{resource}             store    → {resource}:write
PUT    /api/v1/{resource}/{id}        update   → {resource}:write
PATCH  /api/v1/{resource}/{id}        update   → {resource}:write
DELETE /api/v1/{resource}/{id}        destroy  → {resource}:write
```

Some resources add **action** endpoints, always `POST {resource}/{id}/{action}` and
always requiring `{resource}:write`:

| Domain | Resource | Extra actions |
|---|---|---|
| `sales` | `customers` | — |
| `sales` | `sales-orders` | `fulfill`, `cancel` |
| `sales` | `invoices` | `post`, `refund`, `void` |
| `sales` | `receipts` | `post`, `void` |
| `sales` | `sales-receipts` | `post`, `refund`, `void` |
| `sales` | `credit-memos` | `post`, `refund`, `void` |
| `purchases` | `vendors` | — |
| `purchases` | `employees` | — |
| `purchases` | `bills` | `post`, `void` |
| `purchases` | `bill-payments` | `post`, `void` |
| `banking` | `cheques` | `post`, `void` |
| `banking` | `deposits` | `post`, `void` |
| `banking` | `transfers` | `post`, `void` |
| `banking` | `bank-reconciliations` | `complete` |
| `accounting` | `accounts` | — |
| `accounting` | `journal-entries` | `post`, `void` |
| `accounting` | `assets` | — |
| `accounting` | `asset-categories` | — |
| `inventory` | `items` | — |
| `inventory` | `stock-adjustments` | `post`, `void` |
| `tax` | `tax-codes` | — |
| `tax` | `tax-agencies` | — |
| `tax` | `tax-returns` | `file`, `void` |
| `tax` | `tax-return-payments` | `post`, `void` |
| `settings` | `payment-terms` | — |
| `settings` | `payment-methods` | — |

**`receipts` and `sales-receipts` are different things.** A receipt is a customer's
payment against invoices; a sales receipt is a paid sale with no invoice at all
([Sales receipts](#sales-receipts)).

One endpoint sits outside that shape: **`GET /api/v1/deletions`**, the feed of
deleted records for sync clients ([§2.5](#25-keeping-in-sync)). Any key may call it;
it shows only the resources the key can read.

### 3.1 Reports

Reports are read-only `GET` endpoints, computed from the posted general ledger. Every
figure is in integer cents of the home currency, and the envelope is
`{data, meta}` with `meta.company.name`, `meta.currency`, `meta.generated_at`, and
either `meta.as_of` or `meta.start`/`meta.end`. Dates are `YYYY-MM-DD`; `as_of` and
`end` default to today in the organization's time zone, and `start` to the first day
of the fiscal year that contains `end`.

| Endpoint | Parameters | Scope (either) | The key's creator needs |
|---|---|---|---|
| `/reports/trial-balance` | `as_of` | `reports:read`, `accounting:read` | View on financial reports |
| `/reports/profit-and-loss` | `start`, `end` | `reports:read`, `accounting:read` | View on financial reports |
| `/reports/balance-sheet` | `as_of` | `reports:read`, `accounting:read` | View on financial reports |
| `/reports/cash-flow` | `start`, `end` | `reports:read`, `accounting:read` | View on financial reports |
| `/reports/general-ledger` | `account_id`, `start`, `end`, `page`, `per_page` (≤ 500) | `reports:read`, `accounting:read` | View on financial reports and View balance on accounts |
| `/reports/ar-aging` | `as_of`, `owing_only` | `reports:read`, `sales:read` | View on sales reports |
| `/reports/ap-aging` | `as_of`, `owing_only` | `reports:read`, `purchases:read` | View on purchases reports |
| `/reports/sales-tax` | `start`, `end` | `reports:read`, `tax:read` | View on tax returns |
| `/invoice-lines` | `customer`, `item`, `description`, `account`, `status`, `start`, `end`, `page`, `per_page` (≤ 200) | `invoices:read` | View on invoices |

Each report runs the same calculation as the MCP tool of the same name; the agings
use the same buckets as the web A/R and A/P aging reports (current, 1–30, 31–60,
61–90 and over 90 days past due). The general ledger keeps its running balance right
across pages, and shows a payroll line's memo as `Payroll` unless the key's creator
may open pay runs. `/invoice-lines` totals every match per currency in
`meta.totals`, not just the page.

**Contacts share one table.** `customers`, `vendors`, and `employees` are the same
`Contact` model filtered by role flag. A contact can hold more than one role, but a
`GET /api/v1/vendors/{id}` for a contact that isn't a vendor returns `404` — each
endpoint only sees its own role.

---

## 4. Document lifecycle

This is the part that differs most from a plain CRUD API. Documents that hit the
general ledger (invoices, bills, receipts, cheques, deposits, journal entries, …)
have a posted state, and the HTTP verbs map onto it:

| Verb | Draft document | Posted document |
|---|---|---|
| `POST /{resource}` | Creates **and posts** by default. Send `"post": false` to leave a draft. | — |
| `PATCH /{resource}/{id}` | Edits the draft. | **Reposts in place** where supported; `409` where not. |
| `POST /{resource}/{id}/post` | Posts it. | Reposts invoices, sales receipts, bills, receipts, credit memos and bill payments. `409` for cheques, deposits and journal entries (edit those with `PATCH`) and for the types that never repost. |
| `DELETE /{resource}/{id}` | **Deletes**, returns `204`; the audit log and the Voided/Deleted Transactions report keep a record. | **Voids** with a reversing journal entry, returns `200` and the voided document, with a `Deprecation: true` header and a `Link` to `POST /{resource}/{id}/void` (API v2 makes `DELETE` delete). |
| `DELETE /{resource}/{id}?permanent=true` | Deletes, `204`. | **Deletes** it as if never entered (posted or voided): the document, its lines and its journal entries leave the books and every report; the audit log keeps the record. `204`, or `409` with a `blockers` array when something still depends on it (a payment applied, a deposit holding it, …), or `422` for a closed period or a filed tax return. An optional `reason` is kept with the record. |
| `POST /{resource}/{id}/void` | `409` (nothing to reverse; delete it). | **Voids**, returns `200` and the voided document; `409` once voided. |

Tax returns are the exception to the `DELETE` rows. A filed return is a legal filing,
so `DELETE /tax-returns/{id}` deletes only a draft: `204`, with the same record kept
in the audit log and on the Voided/Deleted Transactions report, and an optional
`reason`. A filed or voided return answers `409`, with or without `permanent=true`;
void a filed return with `POST /tax-returns/{id}/void`.

`PATCH`/`PUT`, `DELETE` and `POST /{resource}/{id}/{action}` on an existing record
return **`423`** while someone has that record open for editing in the web app
(bank reconciliations, stock adjustments and tax-return payments excepted) — see
[Being edited (423)](#being-edited-423).

### Sales receipts

A **sales receipt** is a sale that was paid on the spot, with no invoice: an online
order paid at checkout, a counter sale. (A **receipt**, at `/receipts`, is something
else: a customer's payment against invoices.) One sales receipt posts one entry —
the money into `deposit_to_account_id`, income for each line, and sales tax — with
no receivable, so nothing is ever owed on it and there is nothing to apply.

```bash
curl -X POST https://your-host/api/v1/sales-receipts \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1042" \
  -d '{
    "sales_receipt_no": "WEB-1042",
    "receipt_date": "2026-12-12",
    "deposit_to_account_id": 4,
    "payment_method_id": 6,
    "reference": "ch_3QXk2eLkdIwHu7ix0tJ9aB1c",
    "memo": "Online order #1042",
    "lines": [
      {"description":"Ceramic mug","quantity":"2","unit_price_cents":2400,"line_discount_pct":"10","account_id":34,"tax_code_id":1},
      {"description":"Shipping","quantity":"1","unit_price_cents":1200,"account_id":34,"tax_code_id":1}
    ]
  }'
```

- **`contact_id` is optional.** A guest checkout has no customer account, so leave
  it out; the receipt reports `contact_id: null` and shows as a cash sale in the web
  app. When you send one it must be a customer.
- **`sales_receipt_no` and `reference`.** The number (up to 40 characters, unique in
  the organization) is a good place for the order number of the system the sale came
  from; omit it for the next number in sequence. `reference` (up to 100 characters)
  takes the payment's own reference, such as the processor's transaction id. Both
  are searched by `?search=`.
- **`deposit_to_account_id`** is where the money landed: a bank account, or
  Undeposited Funds when it reaches the bank later as part of a batch (see
  [Card payouts](#card-payouts)). It takes the accounts the web form offers, and a
  receipt being updated may keep the one it has; anything else is a `422`.
- **Lines are invoice lines.** `unit_price_cents` may be negative for a coupon or fee
  taken off as its own line, the total must stay above zero, and Subtotal and
  Discount item lines work as they do on an invoice (a Payment item is refused). A
  line also takes everything in
  [What a sales line carries](#what-a-sales-line-carries), plus `fund_id`, which is
  kept with the line and returned but does not split the ledger entry by fund.
- **Foreign currency.** `currency_code` on create is the home currency or a foreign
  currency the organization has turned on; left out, it is the customer's currency,
  or the home currency when there is no customer. A receipt keeps its currency: an
  update may send the same code back, and another is a `422`. `fx_rate` works as on
  an invoice ([§5.3](#53-invoice--payment-end-to-end)), and the receipt reports
  `currency_code`, `fx_rate` and `home_total_cents`. A different `fx_rate` while a
  deposit holds the receipt is a `422`.
- **A foreign-currency bank account takes its own currency only.** A sales receipt
  received into a USD bank account must be a USD receipt (`422` otherwise). A foreign
  receipt may also go into a home-currency account, where it lands at its home value.
- **The rest is the lifecycle above.** `"post": false` leaves a draft,
  `PATCH`/`PUT` is a full update that reposts a posted receipt in place,
  `POST …/void` reverses it, and `DELETE …?permanent=true` removes it.
- **While a deposit holds it, the money has moved.** `deposit_id` names the deposit
  (a draft or posted one). Until the receipt is taken off that deposit, or the
  deposit is deleted, it can't be voided (`422`), its total and
  `deposit_to_account_id` can't change (`422`), and it can't be deleted (`409`). Each
  answer names the deposit. Everything else about the receipt can still be edited.

#### Card payouts

A card processor pays out many sales at once, less its fee, so the bank statement
shows one amount that matches no single sale. Receive each sales receipt into
Undeposited Funds, then record the payout as one deposit: a line per sales receipt
it covers, and a negative line on your fees account.

```bash
curl -X POST https://your-host/api/v1/deposits \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{
    "bank_account_id": 1,
    "deposit_date": "2026-12-14",
    "memo": "Card payout po_1Qa7",
    "lines": [
      {"sales_receipt_id": 1},
      {"sales_receipt_id": 2},
      {"account_id": 39, "amount_cents": -419, "description": "Card processing fee"}
    ]
  }'
```

The deposit's `amount_cents` is the receipts less the fee, which is the figure on the
statement. Each sales receipt must be posted, received into Undeposited Funds and on
no other deposit; `amount_cents` on its line may be left out, and if sent must equal
the receipt's `total_cents`. A line names one of `sales_receipt_id`,
`customer_receipt_id` (a payment against invoices, which a payout can also contain)
or `account_id`; one that names a receipt is a receipt line, and anything else on it
but `description` and `amount_cents` is ignored. Updating the deposit without a
receipt's line puts that receipt back in Undeposited Funds.

Only home-currency receipts can be deposited this way. A sale or payment in a foreign
currency on a deposit line is a `422`: receive it straight into the bank account
(`deposit_to_account_id`) instead of Undeposited Funds.

#### Refunding a sales receipt

A sales receipt has no receivable, so there is nothing on it to credit. Its refund is
the two documents LineLedger already uses for money given back, written and posted
together by one call:

1. a **credit memo** for what is refunded, tied to the sales receipt by its
   `sales_receipt_id`. It takes the income and the sales tax back out and credits the
   customer's receivable;
2. a **card refund** that pays that credit memo back in full: a receipt (`/receipts`)
   with a negative `amount_cents` and the credit memo's id in `credit_memo_id`. It
   clears the receivable again and takes the money out of `deposit_to_account_id`.

Between them the refunded income and tax are gone, the money has left the account,
and the customer owes and is owed nothing. If either can't be posted (a closed
period, a filed tax period), neither is written.

**The whole sale.** Leave `lines` out. The credit memo takes the receipt's own lines,
with their discounts, tax codes, stated taxes and `prices_include_tax`, so it comes
to the receipt's `total_cents` to the cent. This works only while nothing has been
refunded yet. Only a missing `lines` means the whole sale: `null`, `""` and `[]` are a
`422`, so a client that lost its lines doesn't give everything back. The receipt below was a guest checkout, so the refund names the
customer the credit memo is recorded against:

```bash
curl -X POST https://your-host/api/v1/sales-receipts/1/refund \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1042-refund-1" \
  -d '{
    "refund_date": "2026-12-15",
    "contact_id": 1,
    "reference": "re_3QXk2eLkdIwHu7ix1mN4pQ7r"
  }'
```

```json
{
  "data": {
    "credit_memo": {
      "id": 2,
      "credit_memo_no": "CM-000002",
      "contact_id": 1,
      "sales_receipt_id": 1,
      "credit_memo_date": "2026-12-15",
      "status": "posted",
      "subtotal_cents": 5520,
      "tax_cents": 276,
      "total_cents": 5796,
      "memo": "Refund of sales receipt WEB-1042",
      "journal_entry_id": 19
    },
    "receipt": {
      "id": 2,
      "receipt_no": "REC-000002",
      "contact_id": 1,
      "receipt_date": "2026-12-15",
      "deposit_to_account_id": 4,
      "payment_method_id": 6,
      "reference": "re_3QXk2eLkdIwHu7ix1mN4pQ7r",
      "amount_cents": -5796,
      "credit_memo_id": 2,
      "memo": "Refund of sales receipt WEB-1042",
      "status": "posted",
      "journal_entry_id": 20
    }
  }
}
```

The response is `201` with both documents in full, as `GET /credit-memos/{id}` and
`GET /receipts/{id}` return them; the example keeps the fields that matter here.

**Part of a sale.** Send `lines`, shaped like a sales receipt's, for what is going
back. Here one of the two mugs on a later order, `WEB-2001`, which has a customer:

```bash
curl -X POST https://your-host/api/v1/sales-receipts/5/refund \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-2001-refund-1" \
  -d '{
    "refund_date": "2026-12-15",
    "reference": "re_3QXm8fLkdIwHu7ix0c2VbN5t",
    "lines": [
      {"description":"Ceramic mug","quantity":"1","unit_price_cents":2400,"line_discount_pct":"10","account_id":34,"tax_code_id":1}
    ]
  }'
```

The sales receipt then shows what has gone back and which documents did it:

<!-- openapi: GET /sales-receipts/5 response -->
```json
{
  "data": {
    "id": 5,
    "sales_receipt_no": "WEB-2001",
    "status": "posted",
    "total_cents": 5796,
    "refunded_cents": 2268,
    "refunds": [
      {"credit_memo_id": 5, "credit_memo_no": "CM-000005", "total_cents": 2268, "receipt_id": 5}
    ]
  }
}
```

- **The lines are credited exactly as you send them.** Nothing is worked out from the
  receipt's own lines, so a line's share of a coupon or of a stated tax is yours to
  send: `line_discount_cents` for the part of an amount discount that goes back,
  `tax_override_cents` for the tax the shop refunded. They are priced the way the
  receipt is: where the receipt's `prices_include_tax` is true, `unit_price_cents`
  here includes tax too.
- **No more than the sale has left.** The lines may come to at most the receipt's
  `total_cents` less its `refunded_cents`; more is a `422` on `lines`, and nothing is
  written. Once part of a receipt has been refunded, a call with no `lines` is a
  `422` too: name what is left.
- **Refund a sale one way only.** What counts as refunded is what this call refunded. A
  credit memo created with `POST /credit-memos` is never tied to a sales receipt, even
  when it is for the same goods, so it isn't in `refunded_cents`, and the sale could
  still be refunded whole on top of it.
- **The customer.** A credit memo is recorded against a customer. A receipt that has
  one is refunded to that customer: leave `contact_id` out, or send the same id
  (another is a `422`). A receipt with none, such as a guest checkout, needs
  `contact_id` (`422` without it); the receipt itself stays without a customer.
- **Where the money leaves.** `deposit_to_account_id` is a home-currency bank account
  or Undeposited Funds; left out, it is the account the sale was received into, and
  `payment_method_id` likewise defaults to the receipt's. A sale received into
  Undeposited Funds is then refunded out of Undeposited Funds, and the refund goes
  on the next payout's deposit as a line with its `customer_receipt_id`, which takes
  the refund's negative amount ([Card payouts](#card-payouts)). A deposit that
  already holds the sale doesn't stop the refund.
- **Its own numbers and references.** `reference` (the processor's refund id) is kept
  on the refund receipt. `credit_memo_no` and `receipt_no` number the two documents;
  left out, each takes the next number in its sequence. `memo` is kept on both, and
  defaults to "Refund of sales receipt" and the receipt's number. `refund_date` is
  the date of both, and can't be before the sale. That holds afterwards too: moving the
  credit memo to a day before the sale, or the sale to a day after its refund, is a `422`
  on `credit_memo_date` or `receipt_date` that names the other document.
- **Scopes and permissions.** The key needs `sales-receipts:write`, and nothing for
  the credit memo and the receipt the call writes: any key that can create sales receipts
  can also post a credit memo here and pay money out of a bank account
  ([§1.1](#11-scopes)). (Reading the two documents back later needs
  `credit-memos:read` and `receipts:read`, or `sales:read`.) The person who created
  the key needs Modify on sales receipts, Create on credit memos and Create on
  receipts; without all three the answer is `403` `insufficient-permission`.
- **Retries and versions.** Send an `Idempotency-Key`: a retry returns the same two
  documents and refunds nothing twice. `If-Match` and the edit lock (`423`) are
  checked against the sales receipt, whose `row_version` and `updated_at` move
  whenever one of its refunds is made, changed, voided or deleted.
- **Afterwards.** While a refund stands (`refunds` is not empty), voiding the sales
  receipt, or editing its total below `refunded_cents`, is a `422` that names the
  credit memo, and `DELETE …?permanent=true` is a `409`. To undo a refund, void its
  receipt (`POST /receipts/{id}/void`) and then its credit memo
  (`POST /credit-memos/{id}/void`); the sales receipt is free again. Voiding the
  receipt alone leaves the credit memo standing, as credit on the customer's
  account: it still counts in `refunded_cents`, with `receipt_id` null, until you void
  it too or pay it back again (`POST /credit-memos/{id}/refund`). To delete the sales
  receipt for good, delete those two for good first.
- **The credit memo is an ordinary one.** It can be read, printed and edited like any
  other, except that its total can't be raised past what the sale has left to refund
  (`422`), nor its date moved before the sale's. Like any refunded credit memo, it can't
  move to another customer while its refund stands (`422` on `contact_id`). A sale with a
  coupon or gift-card line gives it a line with a negative `unit_price_cents`, and unlike
  other credit memos it accepts one back on `PUT`/`PATCH`.
- **Stock is not moved.** A credit memo changes what is owed, not what is on the
  shelf. When the goods come back too, record a stock adjustment
  (`POST /stock-adjustments`) for the quantity at what it cost: that puts it back on
  hand and takes its cost out of cost of goods sold.
- **What can't be refunded this way.** A draft or voided sales receipt (`409`), and
  one in a foreign currency (`422`): the card refund pays back in the home currency
  only.

### What a sales line carries

Besides its quantity, price, account, item and tax codes, a line on an invoice,
sales receipt, credit memo or sales order stores the fields below. Each is returned
on every read and accepted on create and update, so a document you read and send
back with its lines unchanged stays exactly as it was. Leave one out of an update
and it is cleared, like any other optional field.

> **One exception: an invoice that came from a sales order** (`sales_order_id` is
> set). Each of its lines is tied to the order line it invoices. The API neither
> returns nor accepts that tie, and any update of the invoice rewrites its lines
> without it: the order then shows those quantities as not yet invoiced and can be
> fulfilled a second time. **Don't update the lines of an invoice made by
> `POST /sales-orders/{id}/fulfill`.** Post it as it is, or delete it (void it, once
> posted) and fulfil the order again. (Editing such an invoice in the web app does
> the same.)

| Field | On | Meaning |
|---|---|---|
| `line_discount_pct` | all four | A discount on this line: a percentage (0–100, up to 4 decimal places) of quantity × unit price, taken off before tax. On an invoice line with a markup it is taken on the marked-up amount. A line with a negative unit price takes no discount: the percentage is kept and returned, and `line_discount_cents` is 0. |
| `line_discount_cents` | all four | The amount that percentage works out to. It is returned on every read, and accepted beside `line_discount_pct` so you can send a line back as you read it; the percentage is what is used. On its own, on an invoice, sales receipt or credit memo, it is a fixed amount off the line (see below). |
| `tax_override_cents`, `secondary_tax_override_cents` | invoices, sales receipts, credit memos | The tax for the line's first and second tax code as it was charged, in place of the computed amount. See [Recording tax as it was charged](#recording-tax-as-it-was-charged). |
| `service_date` | all four | When the work or goods on the line were provided. |
| `class_id`, `location_id` | all four | The class and location the line is tracked under. No endpoint lists classes or locations yet, so use ids read from lines that already have them. |
| `line_markup_pct`, `line_markup_cents` | invoices | A markup added before the discount and tax: a percentage (up to 999.9999), and the amount it works out to, on the same terms as the discount. |
| `fund_id` | sales receipts | The fund recorded on the line. |

`line_subtotal_cents` is already net of the discount and includes the markup, and tax
is worked out on that. An invoice also has a discount on the whole document:
`document_discount_pct`, a percentage of the lines' subtotal, with
`document_discount_cents` the amount it works out to. It comes off `total_cents`,
not `subtotal_cents`, and posts to Sales Discounts.

**A discount as an amount.** An online shop's coupon is an amount off a line, and no
percentage reproduces it to the cent. On an invoice, sales receipt or credit memo, send
`line_discount_cents` with no `line_discount_pct` and that amount comes off the line
before tax. It is never more than the line is worth, and a line that comes to zero or
less takes none. It reads back with `line_discount_pct: null`, and the web forms show
it under Disc % and keep it when the document is edited there. Send both and the
percentage is the one used.

**Where only a percentage is taken.** A sales order's line discount, an invoice line's
markup and an invoice's own discount are percentages, because that is how their web
forms hold them. An amount with no percentage there (`line_discount_cents` on a sales
order, `line_markup_cents` or `document_discount_cents` above zero on its own) is a
`422`: the web app could not show it, and saving the document there would drop it. For
a fixed amount off, add a Discount item line (`item_id` of a Discount item, with
`unit_price_cents`), or on an invoice or sales receipt a line with a negative
`unit_price_cents`.

A discount or markup applies to standard lines; a Subtotal, Discount or Payment item
line ignores one sent with it.

A Subtotal line is returned with `account_id: null`, and a Discount line with a
negative `unit_price_cents` (the amount off); both are accepted back as they are. A
sales order returns each line's quantity as `qty_ordered`, beside `qty_invoiced` and
`qty_backordered`, and takes `qty_ordered` as the quantity when `quantity` is left out.

Quantity × unit price can't come to more than 9,999,999,999.99 on one line, and a
discount or markup percentage can't come to more than 21,474,836.47; either is a
`422` naming the field.

### Recording tax as it was charged

An online shop has already charged its customer by the time the order reaches
LineLedger. Worked out again from net prices, the tax can land a cent away from what
the shop charged, and a price that includes tax may have no exact net price to send.
Invoices, sales receipts and credit memos therefore take the shop's own figures, in
three fields. Sales orders, and everything on the purchase side, are unchanged.

- **`prices_include_tax`** on the document, default `false`. Each `unit_price_cents`
  is the price the customer paid, tax included. A line's amount (quantity × price,
  plus its markup, less its discount) is its `line_total_cents`, exactly. The tax is
  taken out of it: the net is the amount ÷ (1 + the line's tax rates), rounded half up
  to the cent, the tax is the rest, and two tax codes share it in proportion to their
  rates, with any odd cent going to the first. Subtotal and Discount item lines work on
  the gross amounts, and so does an invoice's `document_discount_pct`. What is stored
  and posted is what it always was: `line_subtotal_cents` is the net, and
  `line_tax_cents` and `secondary_tax_cents` the tax. Reports and tax returns read
  those, so they need nothing new. `amount_cents` is the gross amount, and the printed
  document and the customer portal say "Prices include tax."
- **`tax_override_cents`** and **`secondary_tax_override_cents`** on a line: the tax
  for `tax_code_id` and for `secondary_tax_code_id`, to the cent, in place of the
  computed amount. Where prices include tax, the net is then the line's amount less
  the taxes. A stated tax needs its tax code on the same line, because the tax code is
  what names the agency the tax is owed to. It takes the line's sign: zero or more on
  a line with a positive amount, zero or less on a negative one (a Discount item line,
  a negative price, a credit memo's negative quantity), and zero on a line that comes
  to nothing. Where prices include tax, the two together can't be more than the line's
  amount. Anything else is a `422` on that field.
- **`line_discount_cents`** with no `line_discount_pct`: a coupon, as an amount off
  the line ([above](#what-a-sales-line-carries)). Where prices include tax it includes
  tax, like the price it comes off.

All three come back on every read, so a document you read and send back stays as it
was. On an update, a `prices_include_tax` you leave out keeps the document's setting,
so a client written before the field existed can't flip a document and change every
amount on it. A line's stated tax is a line field like any other: leave it out of an
update and that line's tax is worked out from the rate again. In the web app, changing
a line's quantity, price, discount or tax code has that line's tax worked out again;
editing anything else keeps it.

A sales receipt that a deposit holds keeps its total (see
[Sales receipts](#sales-receipts)), so a change to any of the three is a `422` when
it would move the total and is accepted when it would not. A stated tax on a line
whose price includes tax, for instance, only moves a cent between income and tax.

An order for two mugs at 14.99 with a 3.00 coupon, plus 8.50 shipping, every price
including 5% GST and 7% PST (tax code 19 here). The shop's own tax lines for the mugs
are 1.21 and 1.68; it sent none for shipping:

```bash
curl -X POST https://your-host/api/v1/sales-receipts \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-2001" \
  -d '{
    "sales_receipt_no": "WEB-2001",
    "receipt_date": "2026-12-12",
    "deposit_to_account_id": 4,
    "reference": "ch_3QXk2eLkdIwHu7ix0tJ9aB2d",
    "memo": "Online order #2001",
    "prices_include_tax": true,
    "lines": [
      {"description":"Ceramic mug","quantity":"2","unit_price_cents":1499,"line_discount_cents":300,"account_id":34,"tax_code_id":1,"secondary_tax_code_id":19,"tax_override_cents":121,"secondary_tax_override_cents":168},
      {"description":"Shipping","quantity":"1","unit_price_cents":850,"account_id":34,"tax_code_id":1,"secondary_tax_code_id":19}
    ]
  }'
```

```json
{
  "data": {
    "id": 1,
    "sales_receipt_no": "WEB-2001",
    "contact_id": null,
    "receipt_date": "2026-12-12",
    "deposit_to_account_id": 4,
    "deposit_id": null,
    "payment_method_id": null,
    "reference": "ch_3QXk2eLkdIwHu7ix0tJ9aB2d",
    "status": "posted",
    "subtotal_cents": 3168,
    "tax_cents": 380,
    "total_cents": 3548,
    "prices_include_tax": true,
    "currency_code": null,
    "fx_rate": null,
    "home_total_cents": null,
    "memo": "Online order #2001",
    "posted_at": "2026-12-18T22:45:15+00:00",
    "journal_entry_id": 46,
    "lines": [
      {"id":1,"line_type":"standard","description":"Ceramic mug","service_date":null,"quantity":"2.0000","unit_price_cents":1499,"rate_pct":null,"line_discount_cents":300,"line_discount_pct":null,"amount_cents":2698,"account_id":34,"item_id":null,"tax_code_id":1,"secondary_tax_code_id":19,"class_id":null,"location_id":null,"fund_id":null,"line_subtotal_cents":2409,"line_tax_cents":121,"secondary_tax_cents":168,"tax_override_cents":121,"secondary_tax_override_cents":168,"line_total_cents":2698},
      {"id":2,"line_type":"standard","description":"Shipping","service_date":null,"quantity":"1.0000","unit_price_cents":850,"rate_pct":null,"line_discount_cents":0,"line_discount_pct":null,"amount_cents":850,"account_id":34,"item_id":null,"tax_code_id":1,"secondary_tax_code_id":19,"class_id":null,"location_id":null,"fund_id":null,"line_subtotal_cents":759,"line_tax_cents":38,"secondary_tax_cents":53,"tax_override_cents":null,"secondary_tax_override_cents":null,"line_total_cents":850}
    ],
    "row_version": 3,
    "created_at": "2026-12-18T22:45:15+00:00",
    "updated_at": "2026-12-18T22:45:15+00:00"
  }
}
```

`total_cents` is what the card was charged: (2 × 14.99 − 3.00) + 8.50 = 35.48. The
mugs carry the shop's 1.21 and 1.68 of tax (worked out here, the same 2.89 would have
split 1.20 and 1.69), which leaves 24.09 as income. Shipping stated no tax, so its
0.91 was taken out of the 8.50 at the two rates: 0.38 and 0.53. A credit memo takes
the same three fields, so a return can be recorded in the terms of the sale.

### Cheques

`POST`/`PATCH /api/v1/cheques` accept an optional `payee_address` object —
`line1`, `line2`, `city`, `region`, `postal_code`, `country` (a two-letter code):

```json
"payee_address": { "line1": "500 New Avenue", "city": "Winnipeg", "region": "MB", "postal_code": "R3C 1A1", "country": "CA" }
```

Omit it and the address defaults from `payee_contact_id`'s billing address.
Either way it is **snapshotted onto the cheque**, so editing the contact later
never changes a cheque already written, and it is what prints on the cheque. The
response echoes it back under `data.payee_address`. Updating the contact's own
record is a separate call to `/api/v1/vendors/{id}` or `/customers/{id}`.

Four more cheque rules, enforced by the same code path the web form uses:

- **`bank_account_id` must be a bank account** — an account whose subtype is `bank`.
  Any other account of yours is a `422`.
- **A line coded to Accounts Receivable or Accounts Payable names its contact.**
  `lines.*.contact_id` is the customer (AR) or vendor (AP) whose balance the line
  settles — a refund cheque, say — and it may differ from the header payee. It is
  required when the cheque is posted: on `POST /cheques` unless `"post": false`, and
  on `PATCH` of a cheque that is already posted. The response echoes it per line.
- **Those lines carry no tax.** A receivable or payable already includes the tax its
  invoice or bill recorded, so `tax_code_id` and `secondary_tax_code_id` on an AR/AP
  line pass validation (the id must still be one of yours) but are dropped: the line
  is saved with no tax code, `tax_cents` and `secondary_tax_cents` come back `0`, and
  the cheque's `amount_cents` includes no tax for that line. Nothing warns you — read
  the response back if you rely on the tax.
- **`cheque_no` is required and may repeat.** See [§2.2](#22-document-numbers).

### Business use (mixed-use expenses)

A bill, reimbursement or cheque line coded to an **Expense** account may carry
`business_use_percent` (above 0, at most 100), for a cost that is only partly
business, such as a home phone used 60% for work. Send the figures as they appear
on the receipt (the amount, or quantity × price). The line keeps that pre-tax
amount as `full_amount_cents` and books only the share: its `amount_cents` (cheques)
or `line_subtotal_cents` (bills), each tax, and so the input tax credit and the
amount paid or owed are all that share. The personal share is not booked
anywhere. A percent on any other kind of account, or on a bill line for an
inventory item, is a `422`. Omit it, or send `null` or `100`, and the line is
wholly business. Accounts expose and accept a default `business_use_percent`; the
web app pre-fills it on lines, but the API never applies it for you, so send it on
each line that needs it.

Three consequences worth designing around:

- **Plain `DELETE` is not idempotent in the usual sense.** On a posted document it
  writes a reversing entry and returns the resource; calling it again returns `409`
  (`"Invoice is already voided."`). Check the status code, not just success. Prefer
  `POST …/void` to void, and `DELETE …?permanent=true` to delete.
- **Repost support is per document type.** Invoices, sales receipts, credit memos,
  receipts, bills, bill payments, journal entries, deposits and — since 1.1.0 —
  cheques repost in place. Stock adjustments, transfers and tax-return payments do **not** — editing
  one after posting returns `409` (`"This posted document cannot be edited; void and
  recreate."`). Two more `409`s to expect: a voided document of any type can't be
  edited, and a journal entry another document owns (an invoice's, a bill's, …)
  can't be edited from `/journal-entries` — edit the source document instead.
- **A record open in the web app is off-limits.** While a member is editing an
  invoice, contact, account, … in LineLedger, writes to that record through the API
  return `423` with a `Retry-After` header. Reads and creates are never affected.

Posting is atomic with creation: if the post fails (locked period, unbalanced
entry, zero total), the document the request just created is rolled back too.
Nothing partial persists.

### 4.1 Drafts

`"post": false` on any create leaves the document unposted:

```bash
curl -X POST https://your-host/api/v1/invoices \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{
    "post": false,
    "contact_id": 42,
    "invoice_date": "2026-05-20",
    "lines": [{"quantity":"1","unit_price_cents":50000,"account_id":14}]
  }'
```

The response has `status: "draft"` and a null `journal_entry_id`. Post it later with
`POST /api/v1/invoices/{id}/post`.

### 4.2 UK VAT returns and the Flat Rate Scheme

A UK organization's filed tax return also carries **`vat_boxes`**: the nine boxes of
HMRC's VAT return (`box1` … `box9`, in pence; Boxes 6–9 are whole pounds), frozen at
filing. It is `null` on a draft and outside the UK. `box5` always equals `net_cents`.

A business on HMRC's **Flat Rate Scheme** still charges VAT on its invoices but owes
HMRC a flat percentage of its VAT-inclusive turnover, and reclaims no input VAT. The
scheme belongs to the VAT registration, so it is set on the **tax agency**:

```bash
# Put the agency on the scheme at 16.5% from 1 April 2026.
# PATCH is a full update: name and payable_account_id are still required.
curl -X PATCH https://your-host/api/v1/tax-agencies/3 \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{
    "name": "HM Revenue & Customs",
    "payable_account_id": 21,
    "flat_rate_scheme": {
      "rates": [{"from": "2026-04-01", "basis_points": 1650}],
      "left_on": null
    }
  }'
```

- **`flat_rate_scheme.rates`** lists the flat rate from each date, in basis points
  (`1650` = 16.5%; above 0 and below 10000). Add a row when the rate changes — the end
  of the first-year reduction, say. Each date may appear once; rows are stored and
  returned oldest first. **`left_on`** is the first day back under the normal VAT
  rules (the scheme applies through the day before) and must fall after the last
  rate's date. Send `"flat_rate_scheme": null` to take the agency off the scheme;
  leave the key out and what is saved stays as it is.
- **`flat_rate_income_account_id`** and **`flat_rate_expense_account_id`** are where
  filing posts the scheme's effect. Leave them out and LineLedger finds or creates a
  "Flat Rate Scheme VAT Adjustment" income account and an "Irrecoverable VAT" expense
  account. An account you name must be one of yours and in your home currency, and
  can't be an Accounts Receivable or Payable control account or the agency's own
  payable account. The same holds the other way round: while the agency is on the
  scheme, a `payable_account_id` that is one of its two scheme accounts answers `422`.
- Only an organization that files a UK VAT return can use the scheme. Any other
  answers `422` with an error on `flat_rate_scheme`.

A period that holds a change of rate, or the day the business joined or left, is
worked out in parts, one each side of the date. Each day of the period is on the
scheme at one rate or off it, and on a day on the scheme:

| Line on the VAT payable account | By default | In `outside_scheme_journal_line_ids` |
|---|---|---|
| Output VAT from an invoice, sales receipt or credit memo | In the scheme: the flat rate VAT replaces it. | Due in full (Box 1) — the sale of capital goods whose VAT was reclaimed. |
| Any other output VAT (a manual journal entry) | Outside the scheme, due in full. | No effect. |
| Input VAT, whatever posted it | Not reclaimed; filing moves it to the expense account. | Reclaimed (Box 4) — a single purchase of capital goods of £2,000 or more including VAT. |
| The void of a transaction that an earlier **filed** return accounted for outside the scheme | Outside the scheme with it: the VAT reclaimed is repaid, the VAT paid in full comes back in full. | No effect. |

A void whose transaction is in the same period follows that transaction's line, and
any other void is in the scheme unless you list it. A vendor credit or credit memo
carries no link to the bill or invoice it corrects, so list it yourself when that
document was accounted for outside the scheme.

**`outside_scheme_journal_line_ids`** on a tax return is that list: ids of journal
lines on the agency's payable account. Read them from the document's journal entry
(`GET /api/v1/journal-entries/{journal_entry_id}` → the line whose `account_id` is the
agency's `payable_account_id`). One line takes its whole document outside the scheme.
The key behaves like `excluded_journal_line_ids`: leave it out on an update to keep
the saved list, send `[]` to clear it. It is ignored when the agency isn't on the
scheme, and so is an id that isn't a VAT line of the period.

```bash
# A £5,000 + £1,000 VAT equipment purchase posted journal line 812 on the VAT account.
RETURN_ID=$(curl -sX POST https://your-host/api/v1/tax-returns \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{
    "tax_agency_id": 3,
    "period_start": "2026-04-01",
    "period_end": "2026-06-30",
    "outside_scheme_journal_line_ids": [812]
  }' | jq '.data.id')

curl -sX POST "https://your-host/api/v1/tax-returns/$RETURN_ID/file" \
  -H "Authorization: Bearer $KEY" | jq '.data | {net_cents, vat_boxes, flat_rate}'
```

What the return reports under the scheme:

- **`collected_cents` and `paid_cents` stay the VAT in the ledger**, and
  **`net_cents` includes the scheme's effect** — on a draft too — so `net_cents` is no
  longer `collected_cents − paid_cents + other_adjustments_cents`. The gap is
  `flat_rate.effect_on_net_cents` once filed (also `reconciliation.return_flat_rate_cents`).
- **`flat_rate`** is the calculation, frozen at filing (`null` on a draft and on a
  return that wasn't under the scheme): one entry in `segments` per stretch of the
  period (`from`, `to`, `basis_points` — `null` for days off the scheme —
  `turnover_cents`, `flat_rate_vat_cents`, `vat_charged_cents`,
  `input_vat_not_reclaimed_cents` and the four `outside_*` figures), then the same
  figures summed, plus `income_effect_cents`, `expense_effect_cents`,
  `effect_on_net_cents`, `sales_value_cents` and `purchases_value_cents`.
- **`vat_boxes`** follow the scheme: Box 1 is the flat rate VAT plus VAT due outside
  the scheme, Box 4 only the input VAT reclaimed outside it, Box 6 the flat rate
  turnover **including VAT** plus the ex-VAT value of sales outside the scheme, and
  Box 7 only the purchases accounted for outside it.
- **`lines[].flat_rate_treatment`** on a filed return is how each line was treated:
  `in_scheme`, `outside` (listed, itself or through its document),
  `outside_with_original` (the void of a transaction an earlier filed return
  accounted for outside the scheme) or `always_outside` (output VAT with no sales
  document behind it). It is `null` on a day off the scheme and on a return that
  wasn't under it.

Worked through: £10,000 + £2,000 VAT invoiced in the period is £12,000 of turnover;
at 16.5% the flat rate VAT is £1,980, so `net_cents` is `198000`, `vat_boxes.box1` is
`198000`, `vat_boxes.box6` is `1200000` and `flat_rate.income_effect_cents` is `-2000`
— the £20 kept.

**Filing** posts the scheme's effect in the same journal entry as the return's
adjustments (`adjustment_journal_entry_id`), dated the period's last day:
`income_effect_cents` against the income account and `expense_effect_cents` against
the expense account, each against the VAT payable account, so that account moves by
what the return says is owed for the period. Filing answers `422` if either account is
missing from the agency, and for a period the books are closed for.
`POST /tax-returns/{id}/void` reverses the entry.

Turnover is counted on the invoice date (HMRC's basic turnover method). The cash-based
and retailer's methods, the limited cost business test and Boxes 2, 8 and 9 are not
worked out. A void is treated by its own date, so one dated across a change of rate,
or across the day the business joined or left the scheme, comes off at the rules of
the void's date; correct the difference with an adjustment on the return.

---

## 5. Worked examples

### 5.1 Mint a key

In the web UI: **Settings → Security → API keys → Create API key**. Choose the
abilities the integration needs — an invoicing integration wants `sales:write` and
nothing else. Copy the plaintext value (`ll_live_…`); you won't see it again.

### 5.2 Create a customer

```bash
curl -X POST https://your-host/api/v1/customers \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "display_name": "Acme Corp",
    "email": "billing@acme.com",
    "invoice_emails_enabled": true,
    "reminder_emails_enabled": true
  }'
```

> **Customer emails are opt-in.** `invoice_emails_enabled` and
> `reminder_emails_enabled` both default to **false**, and LineLedger will not email
> a customer an invoice or a payment reminder until one is turned on. If you're
> migrating customers in and expect the dunning run to reach them, set these
> explicitly.

`invoice_email_message` (up to 2,000 characters) is the customer's own default message
on invoice emails. `null` uses the organization's default message from Settings →
Invoices. Leaving it out of an update keeps the current one. `estimate_email_message`
is the same for estimate emails.

To copy later changes to another system, see
[Keeping customers in step with another system](#keeping-customers-in-step-with-another-system).

### 5.3 Invoice → payment, end to end

```bash
# 1. create a customer
CUSTOMER_ID=$(curl -sX POST https://your-host/api/v1/customers \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"display_name":"Acme"}' | jq '.data.id')

# 2. invoice them (income account 14 is from your chart of accounts)
INVOICE_ID=$(curl -sX POST https://your-host/api/v1/invoices \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d "{
    \"contact_id\": $CUSTOMER_ID,
    \"invoice_date\": \"2026-05-20\",
    \"lines\": [
      {\"quantity\":\"1\",\"unit_price_cents\":50000,\"account_id\":14}
    ]
  }" | jq '.data.id')

# 3. record a payment that fully applies to that invoice
curl -X POST https://your-host/api/v1/receipts \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d "{
    \"contact_id\": $CUSTOMER_ID,
    \"receipt_date\": \"2026-05-21\",
    \"deposit_to_account_id\": 5,
    \"amount_cents\": 50000,
    \"applications\": [
      {\"invoice_id\": $INVOICE_ID, \"amount_cents\": 50000}
    ]
  }"

# 4. read it back
curl -s "https://your-host/api/v1/invoices/$INVOICE_ID" \
  -H "Authorization: Bearer $KEY" | jq '.data.status'   # → "paid"
```

An invoice also takes an optional `customer_po` — the customer's purchase-order
number, up to 100 characters, shown as "Customer PO #" on the invoice — on create and
update, and returns it. Like every optional field on `PATCH`, leaving it out clears it.

An invoice reports `balance_cents` — what is still owed by the server's own
arithmetic (total, less receipts applied, less anything reconciled away by a
journal entry) — so clients need not compute `total_cents - amount_paid_cents`.
A receipt reports `unapplied_cents`, the part neither applied to an invoice nor
refunded (`refunded_cents`). To apply that credit later, `PUT`/`PATCH` the receipt
with its full header and the **complete** `applications` list (the existing rows
plus the new one): the list is replaced wholesale, and only the invoices in it are
recomputed. Credit already refunded can't be applied — the update is a `422`.

To pay an overpayment back instead — a customer who paid the same invoice twice —
`POST /api/v1/invoices/{id}/refund` with the payment holding the credit as
`refunded_receipt_id`, plus `refund_date`, `amount_cents` and
`deposit_to_account_id`. It records and posts a card refund (a receipt with a
negative `amount_cents`, linked back through `refunded_receipt_id` and
`from_invoice_id`) and needs no credit memo; the invoice itself is unchanged. The
refund nets out of the next deposit like any card receipt, and a deposit whose
refunds outweigh its receipts posts with a negative total, as money out of the bank.

**A payment in a foreign currency converts at its own rate.** A receipt from a
customer in a foreign currency, and a bill payment to a vendor in one, take an
optional `fx_rate`: the rate the bank used, home units per 1 foreign unit, above
zero, at most 8 decimal places (`"1.35"`; send a string to keep every digit). It is
saved on that payment alone and never changes the organization's exchange rates.
The bank leg posts at it, each invoice or bill is cleared at the rate it was booked
at, and the difference posts to Exchange Gain or Loss. Without `fx_rate` the payment
takes the rate on file for its date the first time it posts (manual rate first, then
the daily fetched rate). Unlike other optional fields, leaving `fx_rate` out of a
`PATCH` keeps the saved rate, even when the date changes; sending it replaces the
rate, and a posted payment is reposted at the new one. On a home-currency payment
`fx_rate` is a `422`. Receipts and bill payments report `currency_code`, `fx_rate`
and `home_amount_cents` (the amount at that rate), all `null` in the home currency.

**So does a foreign-currency document.** Invoices, bills and credit memos to a
customer or vendor in a foreign currency, and cheques and deposits on a foreign bank
account, take the same optional `fx_rate`, saved on that document alone. Without it
the document takes the rate on file for its date the first time it posts, as before.
Left out of an update, the saved rate is kept, even when the date changes; sent, it
replaces the rate and a posted document is reposted at it. A cheque or deposit moved
to a bank account in another currency drops the old rate. While posted payments are
applied to an invoice or bill, they clear it at its rate, so a different `fx_rate` is
a `422` (remove the invoice or bill from those payments first; the same rate again is
accepted). On a home-currency document `fx_rate` is a `422`. These resources report
`currency_code`, `fx_rate` and the home value: `home_total_cents` on invoices, bills
and credit memos, `home_amount_cents` on cheques and deposits.

### 5.4 Retries and idempotency

A network error after you send a `POST` leaves you not knowing whether it ran.
Send an **`Idempotency-Key`** header with every create and every action
(`post`, `void`, `refund`, `fulfill`, `cancel`, `file`, `complete`), and retrying
becomes safe:

```bash
KEY_ID=$(uuidgen)   # one per logical request; reuse it only to retry this request

curl -s -X POST "https://your-host/api/v1/invoices" \
  -H "Authorization: Bearer $KEY" \
  -H "Idempotency-Key: $KEY_ID" \
  -H "Content-Type: application/json" \
  -d '{"contact_id": 12, "invoice_date": "2026-05-20", "lines": [{"quantity": "1", "unit_price_cents": 5000, "account_id": 34}]}'
```

- **A retry with the same key and the same request** (method, path, query and
  body; the order of object keys doesn't matter) gets the stored response back:
  same status, same body, plus `Idempotent-Replayed: true`. Nothing runs again.
  That holds for a final refusal too — a `422` for a closed period is replayed even
  if the period has since been reopened. Send a new key to try again.
- **The same key with a different request** is a `422` `idempotency-key-reused`
  problem, and nothing runs.
- **While the first request is still running**, a retry gets a `409`
  `idempotency-request-in-progress` with `Retry-After: 1`. Wait and retry with the
  same key.
- **Not stored, so a retry runs again:** `412`, `423`, `429` and every `5xx`. Their
  write either never happened or was rolled back.
- **Keys last 24 hours** and belong to the API key that sent them: two API keys
  can use the same value without meeting.
- **Format:** 1 to 255 visible ASCII characters (`!` through `~`, no spaces). A UUID
  is ideal. Anything else is a `422` `validation-failed` on `Idempotency-Key`.
- **Only `POST` takes it.** `PATCH`, `PUT` and `DELETE` ignore the header; send the
  full payload again (an update with the same payload is harmless), and see
  [§4](#4-document-lifecycle) for deletes.

**If the server fails after your write was saved** (the process dies between
saving the document and storing its response), LineLedger knows the write
committed and never runs the request again: the key keeps answering `409`
until it expires. Read the record — search by your reference or document number,
below — to see what was saved before sending it again under a new key.

**Without a key**, a retry may create a duplicate. The fallbacks still work:
put your own reference in `memo` and search for it before retrying,

```bash
curl -s "https://your-host/api/v1/invoices?search=YOUR-REF-123" \
  -H "Authorization: Bearer $KEY" | jq '.meta.total'
```

or supply the document number yourself (`invoice_no`, `bill_no`, `deposit_no`, … —
[§2.2](#22-document-numbers)). Numbers are unique per organization, so a retry
that would create the document a second time fails with `422` on that field, and
that `422` tells you the first attempt went through.

### 5.5 Month-end trial balance

```bash
curl -s "https://your-host/api/v1/reports/trial-balance?as_of=2026-05-31" \
  -H "Authorization: Bearer $KEY"
```

```json
{
  "data": {
    "rows": [
      { "account": { "id": 1, "code": "1000", "name": "Chequing" }, "debit_cents": 1250000, "credit_cents": 0 },
      { "account": { "id": 3, "code": "1100", "name": "Accounts Receivable" }, "debit_cents": 91200, "credit_cents": 0 },
      { "account": { "id": 11, "code": "2200", "name": "GST/HST Payable" }, "debit_cents": 0, "credit_cents": 5100 },
      { "account": { "id": 30, "code": "3000", "name": "Owner's Equity" }, "debit_cents": 0, "credit_cents": 500000 },
      { "account": { "id": 34, "code": "4000", "name": "Sales" }, "debit_cents": 0, "credit_cents": 836100 }
    ],
    "total_debit_cents": 1341200,
    "total_credit_cents": 1341200
  },
  "meta": {
    "company": { "name": "Maple Leaf Consulting Inc." },
    "currency": "CAD",
    "as_of": "2026-05-31",
    "generated_at": "2026-06-01T14:05:00+00:00"
  }
}
```

An account appears only when its balance isn't zero, in the column of the side it
sits on. The two totals are equal in a balanced ledger. To drill into an account,
page its lines with `GET /reports/general-ledger?account_id=1&start=2026-05-01&end=2026-05-31`.

---

## 6. Error reference

Every error is an [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problem object:

```json
{
  "type": "https://ledger.example.com/docs/api/problems/period-locked",
  "title": "Period locked",
  "status": 422,
  "detail": "The accounting period for this date is locked; posting is blocked.",
  "message": "The accounting period for this date is locked; posting is blocked."
}
```

- **`type`** says what kind of problem it is. Its last path segment is a stable slug,
  and the URI opens a page explaining the problem and what to do. **Branch on
  `type`**, never on the wording of `detail`, which can change.
- **`title`** is a fixed summary of the type; **`detail`** says what happened this
  time and is safe to show a person.
- **`message`** is the same text as `detail`. It is what v1 errors always carried,
  so clients written before 1.6 keep working.
- **Extensions:** `errors` on a validation failure, `blockers` on a refused delete.
- **Content type:** `application/problem+json` when your `Accept` header includes it,
  otherwise `application/json`. The body is the same either way.

The spec lists the types each error response can carry in `x-problem-types`.

| Status | `type` slug | Meaning |
|---|---|---|
| `400` | `bad-request` | The request couldn't be understood (a body that isn't JSON). |
| `401` | `unauthenticated` | Missing, unknown, revoked or expired API key. |
| `403` | `insufficient-scope` | The key is valid but lacks the required scope. |
| `403` | `insufficient-permission` | The key's creator may not do this in the organization. |
| `403` | `organization-read-only` | The organization is read-only; its keys can only read. |
| `404` | `not-found` | No such record **in this company** (also returned for a wrong-role contact). |
| `405` | `method-not-allowed` | The path doesn't take this method. |
| `409` | `already-posted` | The document is already posted. |
| `409` | `already-voided` | The document is already voided. |
| `409` | `invalid-state` | The document's state doesn't allow this (voiding a draft, editing a filed return, an edit to a posted document that can't repost, …). |
| `409` | `deletion-blocked` | Something still depends on the record; the body may list `blockers`. |
| `422` | `validation-failed` | Fields missing or invalid; see `errors`. |
| `422` | `period-locked` | The date is on or before the organization's closing date. |
| `422` | `tax-period-filed` | A filed tax return covers the date. |
| `422` | `unbalanced-entry` | Debits and credits differ. |
| `422` | `zero-total` | No lines, or a total of zero. |
| `422` | `posting-rejected` | Another posting rule, named in `detail`. |
| `422` | `posting-failed` | Posting failed for an internal reason; `detail` is generic. |
| `422` | `insufficient-stock` | Not enough of a tracked item on hand. |
| `422` | `reconciliation-out-of-balance` | The marked items don't match the statement. |
| `422` | `reconciled-line` | The transaction has a reconciled bank line. |
| `422` | `tax-return-out-of-balance` | The return doesn't agree with the tax payable account. |
| `422` | `linked-journal-entry` | The entry belongs to a document; change it there. |
| `422` | `posted-document-not-deletable` | A posted document can't be deleted this way. |
| `422` | `organization-read-only` | A write reached the books of a read-only organization. |
| `422` | `two-factor-required` | The feature needs two-factor authentication. |
| `409` | `idempotency-request-in-progress` | A request with this `Idempotency-Key` is still running. Wait `Retry-After` seconds. |
| `412` | `precondition-failed` | `If-Match` names a version the record no longer has. The response's `ETag` is the current one. |
| `422` | `idempotency-key-reused` | The `Idempotency-Key` was already used for a different request. |
| `423` | `record-being-edited` | Someone is editing the record in the web app. Wait `Retry-After` seconds. |
| `429` | `rate-limited` | Rate limit exceeded. Wait `Retry-After` seconds. |
| `500` | `internal-error` | Unexpected server error. `detail` is deliberately generic. |

Another status not listed here (a `413` from a proxy-sized body, say) comes as
`http-error`.

### Validation (`422`)

Laravel's `message` and `errors`, inside the problem:

```json
{
  "type": "https://ledger.example.com/docs/api/problems/validation-failed",
  "title": "Validation failed",
  "status": 422,
  "detail": "The display name field is required.",
  "message": "The display name field is required.",
  "errors": {
    "display_name": ["The display name field is required."]
  }
}
```

Common causes:

- Missing required field.
- A foreign key from a **different company** (`contact_id`, `account_id`,
  `tax_code_id`, `terms_id`, `item_id`, `payment_method_id`,
  `deposit_to_account_id`). Every `*_id` is validated against the calling key's
  company — an id from another company is a validation error, not a 404.
- `contact_id` exists but doesn't hold the required role (`is_customer = false`).
- `lines.*.contact_id` missing or wrong-role on a line coded to the Accounts
  Receivable / Accounts Payable control account (journal entries and cheques).
  Those lines move a customer's or vendor's sub-ledger, so AR requires a
  customer and AP a vendor. Checked only when the document is being posted —
  a cheque sent with `"post": false` may leave it out.
- `sales_rep_id` points at a contact that isn't an employee (`is_employee = false`).
- A document number that already exists in the organization (`invoice_no`,
  `bill_no`, `deposit_no`, … — [§2.2](#22-document-numbers)).
- `bank_account_id` on a cheque that isn't a `bank`-subtype account.
- `applications.*.invoice_id` doesn't belong to the same `contact_id`, or is in
  `draft` / `void` / `paid`.
- Sum of `applications[].amount_cents` exceeds `amount_cents`.
- Invoice lines that net to zero or to a credit (`lines`: `"The invoice total must
  be greater than zero. Use a credit memo for a net credit."`).
- Credit memo lines that net to zero or less (`lines`: `"The credit memo total must
  be greater than zero."`), or a credit memo line with a quantity of zero
  (`lines.N.quantity`).
- A change of an account's `subtype` on a system account, or on an account that
  already has transactions (`subtype`).

### Posting (`422`, no `errors` key)

```json
{
  "type": "https://ledger.example.com/docs/api/problems/period-locked",
  "title": "Period locked",
  "status": 422,
  "detail": "The accounting period for this date is locked; posting is blocked.",
  "message": "The accounting period for this date is locked; posting is blocked."
}
```

The `type` tells you which rule refused the post: `period-locked`, `tax-period-filed`,
`zero-total`, `unbalanced-entry`, `insufficient-stock`, `reconciled-line`, or
`posting-rejected` for the rest (`detail` names it).

> **Error messages are deliberately conservative.** Only messages explicitly marked
> client-safe reach you. An internal failure — a missing control account, a
> misconfigured item — is logged server-side and returned as a `posting-failed`
> problem with the generic detail `"This document could not be posted."` rather
> than leaking account names, balances, or ids.

### Not found (`404`)

```json
{
  "type": "https://ledger.example.com/docs/api/problems/not-found",
  "title": "Not found",
  "status": 404,
  "detail": "Resource not found.",
  "message": "Resource not found."
}
```

The model class is never named, by design.

### Being edited (`423`)

LineLedger lets one person edit a record at a time. While a member has a record
open in an edit form or edit dialog in the web app, the API refuses to change it:

```http
HTTP/1.1 423 Locked
Retry-After: 87
Content-Type: application/json

{
  "type": "https://ledger.example.com/docs/api/problems/record-being-edited",
  "title": "Record being edited",
  "status": 423,
  "detail": "This invoice is being edited by someone else in LineLedger. Try again shortly.",
  "message": "This invoice is being edited by someone else in LineLedger. Try again shortly."
}
```

- **`Retry-After`** is the number of seconds left on the web user's current lease
  (at least 1, at most 120 with the default `EDIT_LOCKS_TTL_SECONDS`). Their open
  page renews the lease while they work, so the record may still be busy when it
  runs out.
- **The message names the kind of record** (invoice, customer, vendor, employee,
  account, …) and never the person editing it.
- **Affected:** `PATCH`/`PUT` (update), `DELETE`, and every `POST /{resource}/{id}/{action}`
  (`post`, `fulfill`, `cancel`, `refund`, `file`, `void`) on every resource in
  [§3](#3-the-resource-map) **except** `bank-reconciliations`, `stock-adjustments` and
  `tax-return-payments`, which edit locks don't cover and which never return `423`.
  (A member can be working on a bank reconciliation in the web app at the same time
  as your request — send `If-Match` ([§2.4](#24-versions-etag-and-if-match)) so a change
  made in between refuses your write instead of being overwritten.)
- **Never affected:** `GET` requests and creates (`POST /{resource}`). A new receipt
  applied to an invoice that someone is editing still succeeds.
- **A wrong-role contact is a `404`, not a `423`.** `PATCH /vendors/{id}` on a contact
  that is only a customer answers `404` even while someone is editing it — the lock
  never reveals that the record exists.
- **Nothing is written** when you get a `423` — the request can be sent again unchanged.
- **Your write invalidates a stale web page.** Once a request gets past the lock
  check, the record's edit version is replaced whether or not the write succeeds, so
  a member whose page loaded the record earlier can no longer save over it — they
  have to reopen it.
- **The operator can turn edit locks off** (`EDIT_LOCKS_ENABLED=false` on the server).
  Then nothing ever returns `423`, and the last write wins everywhere.

**What to do:** wait at least `Retry-After` seconds, then retry the same request a
limited number of times. Don't loop tightly on it — a person may keep the record
open for a while. If it's still locked after a few attempts, queue the change and
come back later, or surface it to an operator.

---

## 7. Things v1 does **not** do

Intentional omissions — call them out if a coder asks. Changes that would break v1
clients (a `DELETE` that deletes instead of voiding, true partial updates, and
others) are collected for an API v2 and won't arrive in v1.

- **No bulk endpoints.** One document per request.
- **No webhooks.** Payment state changes won't push to you; poll with
  `updated_since` and `GET /deletions` ([§2.5](#25-keeping-in-sync)).
- **No cross-company access.** One key, one company, always. To integrate with
  several organizations, mint a key per organization.
- **No key rotation over the API.** Keys are created, given an optional expiry,
  rotated and revoked in the web app (Settings → Security → API keys). An expired
  or revoked key gets `401`.
- **No way to override a web edit.** An API key can't take over a record someone is
  editing in the web app, and it can't see who is editing — only an Owner or Admin
  in the web app can take over. Retry after the `423`'s `Retry-After`.
- **No true partial updates.** `PATCH` and `PUT` are the same operation: send the
  document's full payload. Required fields stay required on update, and for line
  documents `lines` is **required and replaces the entire set** — the existing lines
  are deleted and rebuilt from what you send. Read the record first, modify, send it
  back whole.

---

## 8. Reference: foreign-key tables per company

When validating `*_id` fields you'll see referenced in payloads:

| Field | Table | Where it comes from |
|---|---|---|
| `account_id`, `default_income_account_id`, `deposit_to_account_id` | `accounts` | Chart of Accounts. Seeded per-company at creation. Manageable under **Accounts**, or via `/api/v1/accounts`. To read the ids off the web UI, enable **Columns → Account ID (API)** on the Accounts page; the MCP `chart-of-accounts-tool` reports the same id as `API id`. |
| `tax_code_id`, `default_tax_code_id`, `default_secondary_tax_code_id` | `tax_codes` | Seeded per-company. **Settings → Lists → Tax codes**, or `/api/v1/tax-codes`. The MCP `tax-codes-tool` reports the id as `API id`. |
| `terms_id`, `default_terms_id` | `payment_terms` | **Settings → Lists → Payment terms**, or `/api/v1/payment-terms`. |
| `item_id` | `items` | **Settings → Lists → Items**, or `/api/v1/items`. The MCP `items-catalog-tool` reports the id as `API id`. |
| `payment_method_id` | `payment_methods` | **Settings → Lists → Payment methods**, or `/api/v1/payment-methods`. The MCP `payment-methods-tool` reports the id as `API id`. |
| `contact_id` | `contacts` | `/api/v1/customers`, `/vendors`, `/employees`, or the web UI. The MCP `contacts-directory-tool` reports the id as `API id`. |
| `sales_rep_id` | `contacts` | `/api/v1/employees`, or the **Employees** page in the web UI — edit an employee and read **Contact ID (API)**. Only a contact with `is_employee` qualifies; a customer id here is a validation error. |
| `sales_receipt_id`, `customer_receipt_id` (deposit lines) | `sales_receipts`, `customer_receipts` | `/api/v1/sales-receipts` and `/api/v1/receipts`. |
| `class_id`, `location_id`, `fund_id` | `classifications`, `locations`, `funds` | **Settings → Lists** in the web UI. No endpoint lists them yet: read the id from a line that already carries one. |

All of these are scoped per company; an ID is only valid for the
company that owns the API key making the call.
