# LineLedger API v1 — Integration Guide

A REST API over a single organization's books: **full CRUD on 27
resources**, plus the lifecycle actions (post, void, fulfill, file, complete) that
drive documents through the general ledger, read-only reports, a sync feed, webhooks
that tell you when a record changes, and a batch endpoint that takes up to 50 of
those requests in one call.

> **Two documents, one API.** This guide is the narrative — auth, conventions,
> lifecycle, and worked examples. The complete per-endpoint reference is the
> machine-readable OpenAPI 3.2 spec (version `1.6.4`), served **unauthenticated** at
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

## What's new in 1.6.5 for integrators

- **Stock adjustment lines take and return `class_id` and `location_id`**, and post them. The
  API ignored both before, with no error. If you already send them, they take effect now, and
  an id that isn't one of your organization's is a `422`. Adjustments already posted without
  them are not changed.

## What's new in 1.6.4 for integrators

- **List classes, locations and funds**: `GET /classes`, `GET /locations` and `GET /funds`
  give the ids that `class_id`, `location_id` and `fund_id` take, so nobody has to copy them
  out of the web app. They are read only, filter by `is_active` and search by `name`. A key
  with `settings:read` has them; for a narrower key, add `classes:read`, `locations:read` or
  `funds:read`. The person who made the key needs View on *Classes, locations and funds*.
- **Journal entry lines take and return `class_id`, `location_id` and `fund_id`**, and
  **cheque lines `class_id` and `location_id`**. The web app always saved these, but the API
  ignored them: a tag you sent was dropped with no error, and updating an entry or a cheque
  tagged in the web app cleared its tags. If you already send these fields, they take effect
  now, and an id that isn't one of your organization's is a `422`. As with every line field,
  an update replaces the lines, so send each tag back as you read it: a line sent without one
  has none.
- **A bill can be paid from any account that can pay an expense.** A bill payment's
  `paid_from_account_id` now also takes an account switched on with *Use to pay expenses*,
  such as a Shareholder Loan when an owner paid the bill personally. It used to be a `422`.

## What's new in 1.6.0 for integrators

**The WooCommerce integration is in beta.** That means using the additions below together
to send a WooCommerce store's sales to LineLedger, which takes a plug-in LineLedger
doesn't ship, and not the REST API as a whole. It has been checked against WooCommerce's
documentation and source but not yet against a live store, and details may still change,
so try it on a test organization first, check the books for the first days of real sales,
and tell us how it goes in
[discussion #287](https://github.com/lineledger/lineledger/discussions/287).
[§5.6](#56-syncing-an-online-store-beta) walks through it, request by request.

Nothing was removed or renamed. A request that worked before gets a different answer
in these cases only:

- **It sent something that used to be ignored and is now read**: the list filters
  ("Exact-match filters on lists" below) and `updated_since`; the discount, markup,
  date, class and location fields of a sales line and an invoice's own discount
  ("Line discounts"); `metadata` ("`metadata` on every record", also refused with a
  `422` when it breaks the rules in [§2.8](#28-metadata)); a stated tax, `prices_include_tax` or a discount amount on an
  invoice or credit memo ("Tax as it was charged"); `currency_code` on an invoice or
  bill, which must be its customer's or vendor's currency ([§5.3](#53-invoice--payment-end-to-end)); `qty_ordered` on a sales order
  line with no `quantity`; `class_id`, `location_id` and `sales_receipt_id` on a
  deposit line (a line that names a sales receipt is a receipt line, whatever
  `account_id` it also carries); or an `If-Match` or `Idempotency-Key` header.
- **It sent an array as `per_page`**, which is refused where it was read as 1 (see
  "A malformed list parameter").
- **It sent more than 1,000 items in one of three lists that had no limit** (see "A
  list over its limit").
- **The record it is about changed while it waited its turn.** The request is stopped
  and nothing is saved: a `412` if it carried `If-Match`, otherwise a `503`. Before,
  whichever write came last won (see "One write at a time").
- **It changed a payment that a deposit holds, or put a foreign-currency payment on a
  deposit.** A held payment can no longer be voided, re-amounted or moved to another
  account, and a foreign-currency payment can no longer go on a deposit (already so in
  1.5.8). Both used to succeed and leave the books wrong (see "A receipt on a deposit").
- **It moved a refunded credit memo to another customer.** A new `contact_id` is a
  `422` until the refund is removed. It used to leave the refund with the old customer.
- **It moved a paid invoice or bill to another customer or vendor, or any document to
  one who uses another currency.** Both are a `422` on `contact_id`. The first used to
  leave the payments with the old customer or vendor, the second let an amount in one
  currency be paid with the same amount in another (see
  [§5.3](#53-invoice--payment-end-to-end)).
- **It applied a payment to an invoice or bill in another currency than the payment's.**
  That is a `422` naming both currencies. It used to count one currency's cents as the
  other's. New invoices and bills are in their customer's or vendor's currency, as their
  payments are, so only one an earlier version left in another currency is affected.
- **It refunded a credit memo in a foreign currency.** The refund now posts in that
  currency, and out of Undeposited Funds it is a `422`. It used to book the foreign
  amount as home currency (see "Refunding a foreign-currency credit memo"). Already so
  in 1.5.8.
- **It put tax on a tax code that has no tax agency, or saved such a code.** Both are a
  `422` now (see "Tax codes need an agency"). Already so in 1.5.8.
- **It took a journal entry out of the books a second time.** A second reversal, or a
  void of an entry whose reversal is posted, is a `422` (see "A journal entry is
  reversed once").
- **Its lines were saved in another order than it sent them** (see "Lines keep the
  order you send them").
- **It changed tax that a filed return covers.** Posting, editing, voiding or deleting a
  journal entry with a line on that agency's tax code or tax payable account, dated in the
  filed period, is a `422` `tax-period-filed`, and so is an edit that takes the tax off a
  posted document there. Both used to go through and leave the filed return out of step
  with the books.
- **It set a bill's total below its payments** (see "A paid bill can't go below its
  payments").
- **It took back stock that is needed elsewhere, or changed the type or inventory account
  of an item with stock on hand.** Both are a `422` (see
  [§4](#4-document-lifecycle)).
- **It ticked a line that another bank reconciliation had already cleared**, or took back
  a reconciliation whose service charge or interest is dated in a closed period. Both are a
  `422` now (see "Bank reconciliations").
- **It sent a transfer with two different amounts between accounts in the same
  currency.** That is a `422` now. The difference used to post as an exchange gain or
  loss. Between accounts in different currencies the two amounts still differ.
- **It invoiced a sales order that has discounts or a second tax code.** The invoice has
  them now (see "An invoice made from a sales order").
- **It discounted a whole invoice, or sent a quantity and a price that come to a fraction
  of a cent** (see "An invoice's discount lowers its tax" and "Quantity × unit price").

The spec also got stricter and more complete. Everything that changed:

- **OpenAPI 3.2.** The spec is now OpenAPI `3.2.1` and names its own public URL in
  `$self`.
- **`operationId` on every operation** — `listInvoices`, `getInvoice`,
  `createInvoice`, `postInvoice`, `voidInvoice`, `completeBankReconciliation`,
  `fileTaxReturn`, … — so generated clients get stable method names.
- **`sort` and `status` are enums.** Each list documents its own `sort` values
  and, where it has one, its own `status` values. The searched columns follow
  "Searches:" in each list's description. Behaviour is unchanged: an unknown
  `sort` is still ignored, and an unknown `status` still matches nothing.
- **Exact-match filters on lists.** Ask for what you need instead of paging through
  everything: `GET /accounts?type=income,expense`, `GET /customers?email=…`,
  `GET /items?sku=…`, `GET /invoices?contact_id=…`,
  `GET /sales-receipts?sales_receipt_no=…`. Every numbered document takes its own
  number (`invoice_no`, `bill_no`, `entry_no`, …); receipts, sales receipts, bill
  payments and tax return payments take `reference`, and bills `vendor_reference`, so
  "is this order already recorded?" no longer needs `search`, which also matches part
  of a number. Accounts take `type`, `subtype`
  and `is_active`; customers, vendors and employees take `email`, `account_no` and
  `is_active`; items take `sku`, `type` and `is_active`; invoices, receipts, sales
  receipts, credit memos, sales orders, bills and bill payments take `contact_id`;
  tax codes, tax agencies, payment terms, payment methods, assets and asset
  categories take `is_active`. They combine with `search`, `sort`, paging and
  `updated_since`. A value a filter can't use is a `422` naming the parameter,
  where `status` and `sort` stay lenient. **Check this if you upgrade:** these
  parameter names were ignored before 1.6.0, so a request that already sent one
  (`?is_active=1`, say) now gets the filtered list, or a `422` if the value isn't
  valid. See [§2.1](#21-listing-filtering-sorting-pagination).
- **A malformed list parameter is a `422`, not a `500`.** An array for `status`,
  `search`, `sort`, `direction`, `from`, `to` or `updated_since`
  (`?status[]=posted`), for `bill_type` on bills or for `since` on `/deletions`, or
  a `from` / `to` that isn't a date, used to end in a server error. Each is now a
  `validation-failed` problem naming the parameter, and so is an array `per_page`
  on a list, which was read as 1. A single value behaves as before. A `page` too large
  for any list, an array as `page`, `cursor` or a `bank-reconciliations` `account_id`,
  and a `cursor` that isn't a `next_cursor` or `prev_cursor` a list returned are a `422`
  too.
- **A voided tax return can be deleted.** `DELETE /tax-returns/{id}?permanent=true` deletes
  one and keeps a record of it. Without `permanent=true` it is a `409`, and a filed return is
  a `409` either way: void it first. See [§4](#4-document-lifecycle).
- **A list over its limit is refused at once.** `lines` and `applications` take at
  most 1,000 items, and a longer list is a `422` on that field, as before. The items
  are no longer checked as well, so `errors` has the one message instead of one or
  more for every item, and the answer takes milliseconds instead of seconds. A tax
  return's `adjustments`, a Flat Rate Scheme's `rates` and the `lines` of
  `POST /sales-orders/{id}/fulfill` had no limit; they take at most 1,000 now too.
- **Every operation lists the responses it can give**: `401`, `403`, `429` and
  `500` everywhere, `404` wherever there's an id in the path, `422` and `503` on every
  write (a delete refused by a closed period is a `422`) and `423` where edit locks
  apply.
  The new `TooManyRequests` response documents `Retry-After` and `X-RateLimit-*`.
- **Examples** on every request body, response and error, taken from a sample
  Canadian organization's real output.
- **Errors are RFC 9457 problem objects.** Every error now also carries `type`,
  `title`, `status` and `detail` next to the `message` it always had (`detail` and
  `message` are the same text). `type` is a URI ending in a stable slug
  (`period-locked`, `already-voided`, `record-being-edited`, …) that resolves to a
  page explaining it, so you can branch on the kind of error instead of its
  wording. Ask for `application/problem+json` in `Accept` to get that content
  type. See [§6](#6-error-reference).
- **RateLimit fields.** Every response carries `RateLimit-Policy` and `RateLimit`
  (the IETF httpapi syntax) alongside `X-RateLimit-*`.
- **Test a key: `GET /me`.** One call tells an integration whether its key works,
  which organization it is for (name, country, home currency, time zone, and the
  closing date for a key that can write) and what the key can read, create, update
  and delete in each resource once its scopes and its creator's role are both
  applied. Any valid key may call it. See [§1.3](#13-check-a-key).
- **Retries are safe: `Idempotency-Key` on every POST.** Send a unique key with a
  create or an action, and a retry returns the stored response (marked
  `Idempotent-Replayed: true`) instead of creating or posting twice. See
  [§5.4](#54-retries-and-idempotency).
- **Batch: `POST /batch`.** Send up to 50 operations in one request. Each is a
  method, a path and a body, and runs exactly as it would on its own: the same
  scopes, permissions, validation, idempotency, `If-Match` and edit lock, and the
  same answer. Each succeeds or fails by itself, and the response lists a status,
  headers and body per operation. A batch counts as one request against the rate
  limits; its operations count against the key's own allowance of 600 a minute.
  A batch stops starting operations after 20 seconds, or once its answers add up
  to 16 MB, and answers `503` `operation-not-run`, a new problem type, for each one
  it didn't reach. A read whose own answer is over 16 MB gets `422`
  `response-too-large`, another new one: send it on its own. The batch itself can be
  at most 512 KB of JSON.
  See [§2.7](#27-batch-many-operations-in-one-request).
- **Adding scopes to a key is for its creator or an owner.** Anyone who may manage
  API keys can still take scopes away. See [§1.1](#11-scopes).
- **Connect link: a key without copy and paste.** Your app can send a person to
  `/connect/authorize` to approve it, then swap the one-time code it gets back for
  an API key at the new `POST /connect/token` (an authorization-code flow with
  PKCE). The key is an ordinary one, limited to the scopes they approved and to
  their own role. Scopes are required: a full-access key can't be requested this
  way. `POST /connect/token` is the one operation that takes no API key, and its
  refusals carry the new `connect-code-invalid` problem type, or
  `connect-link-disabled` where an installation has the link turned off. See
  [§1.4](#14-connect-link-a-key-without-copy-and-paste).
- **Conditional writes: `ETag` and `If-Match`.** Every record now carries
  `row_version`, `created_at` and `updated_at`, and single-record responses send
  `ETag: "<row_version>"`. Send it back as `If-Match` on an update, delete or action
  and the write is refused with `412` if the record changed in between. See
  [§2.4](#24-versions-etag-and-if-match).
- **One write at a time.** An organization's writes wait for each other, so you can
  send several at once: two orders arriving in the same second could both reach for
  the next number, and one of them was lost. If the record a request is about changes
  while it waits (someone saves it in LineLedger, or another request gets there
  first), nothing is saved: read the record again after a `412`, or send the same
  request again after a `503`. See [§2.4](#24-versions-etag-and-if-match).
- **Incremental sync.** Every list takes `updated_since` (records changed since,
  oldest first, paged by `cursor`), and the new `GET /deletions` lists what was
  deleted. See [§2.5](#25-keeping-in-sync), which has a worked example for
  [customers](#keeping-customers-in-step-with-another-system).
- **Webhooks.** Register an address with `POST /webhook-endpoints` (or under
  Settings → Webhooks) and LineLedger POSTs a small signed event to it whenever a
  record is created, updated or deleted, whoever made the change:
  `invoices.updated`, `customers.created`, `bills.deleted`, and so on for every
  resource your key can read. The event names the record and its `row_version`;
  you read the record with your key. Delivery is retried but not guaranteed, so
  keep your `updated_since` sync as well. A key needs the `webhook-endpoints:write`
  scope by name (no domain scope covers it) and reaches only the endpoints it
  registered itself. See [§2.6](#26-webhooks).
- **Changing the email of someone who signs in to a portal needs each portal's scope.**
  A contact's email signs them in to the customer portal (a customer) or the employee
  one (an employee), whichever endpoint the change comes through. For a contact who is
  both, the key needs `customers:write` **and** `employees:write`; otherwise a changed
  or left-out `email` is a `422` on `email`. Send the saved address back and the rest of
  the contact still updates.
- **Contacts return `is_active`.** Customers, vendors and employees always accepted
  it; now they report it too, so a sync can tell when someone was made inactive.
- **Fixed: contacts return `account_no` and `default_expense_account_id`.** Both
  were accepted but never returned, so the read-then-update this guide recommends
  cleared them: you couldn't send back what you were never shown. They are in every
  contact response now. If you update contacts with 1.5.x or earlier, send both
  fields yourself. Tax returns likewise now return `excluded_journal_line_ids`
  (nothing was lost there: an update that leaves it out keeps the saved list).
- **`account_no` is your number for a customer.** Put the customer's ID in your own
  system there (a shop's customer number, a CRM id) and look them up with
  `GET /customers?account_no=…`; `search` matches it too. The web app now shows it
  on the customer form and, as an optional column, in the customer list, and people
  can search by it. See [§5.2](#52-create-a-customer).
- **`metadata` on every record.** A map of up to 50 keys with text values, for your
  own facts about a record: the order id on a sales receipt, the customer's id in
  your shop. Every create and update takes it, the refunds and
  `POST /sales-orders/{id}/fulfill` take it for the record they make, and every record
  returns it. An update that leaves it out keeps it. The web app's pages, documents
  and emails don't show it, and lists can't be filtered by it. See
  [§2.8](#28-metadata).
- **Two writes at once get a `503`, not a `422`.** When the database stops a write
  because another one wanted the same records at the same moment, the answer is now a
  `503` with `Retry-After`: nothing was saved, so send the same request again, with the
  same `Idempotency-Key`. A write stopped because its record changed while it waited is
  answered the same way ("One write at a time" above). On a document this used to be a `422` `posting-failed`, as if
  the document were at fault. See [§6](#6-error-reference).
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
- **Refunding a foreign-currency credit memo posts the right amounts (since 1.5.8).**
  `POST /credit-memos/{id}/refund` takes `amount_cents` in the credit memo's currency
  and an optional `fx_rate`, the rate the bank used, and the refund receipt reports its
  `currency_code`, `fx_rate` and `home_amount_cents`. `deposit_to_account_id` must be a
  bank account in that currency, which used to be refused, or in the home currency;
  Undeposited Funds and any other currency are a `422`. Before, 1,000.00 USD was booked
  as 1,000.00 CAD and the USD credit was never cleared. On a home-currency credit memo
  nothing changes, except that an `fx_rate`, which used to be ignored, is a `422`. See
  [§5.3](#53-invoice--payment-end-to-end).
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
- **Subtotal, Discount and Payment items.** Three new item `type` values shape the lines
  around them on sales documents: a `subtotal` line adds up the lines above it and posts
  nothing, a `discount` line takes an amount or a percentage off the line just above, and
  a `payment` line, on invoices only, records money paid at the time of sale, so the key
  needs `receipts:write` as well as `invoices:write` to add, change or remove one. They
  can't go on a purchase. Items accept and return `default_rate_pct`, `deposit_account_id`
  (required on a Payment item) and `payment_method_id`; `income_account_id` isn't needed
  on a Subtotal or Payment item. Sales lines return `line_type` and `rate_pct`, and a
  Subtotal line's `account_id` is `null`, so a client that expects an account on every
  line must allow for that.
- **A bill line's discount, tax, class and location.** Bill lines accept and return
  `line_discount_pct` / `line_discount_cents`, `tax_override_cents`,
  `secondary_tax_override_cents`, `class_id` and `location_id`. The web app has always
  saved these, but the API neither returned nor accepted them, so a bill with a discount
  or a typed tax amount changed its total, and was posted again at it, when a client read
  it and sent it back. **If you already send any of these fields**, they were ignored
  before: they take effect now. See [Bill lines](#bill-lines).
- **An invoice made from a sales order says what the order says.**
  `POST /sales-orders/{id}/fulfill` left out each line's `line_discount_pct`, second tax
  code, `service_date`, `class_id` and `location_id`, so an order with a discount or two
  taxes was invoiced at another amount. The invoice has them all now, and the order's
  customer message. An order invoiced in parts comes to exactly its `total_cents`: each
  invoice is worked out on its own quantities, and a line's amount or tax can be a cent or
  two off what its quantity, price and rate round to, to make the parts add up.
  **If you added the discount or the tax yourself** by updating the invoice, stop: it is
  already there. Invoices already made are not changed.
- **An invoice's discount lowers its tax.** `document_discount_pct` came off an invoice's
  total but not its tax: 1,000.00 less 10% with 13% HST was charged 130.00 of HST
  instead of 117.00. The discount is now shared over the lines and each line's tax worked
  out on what is left. **An invoice saved before this keeps its tax and total** when you
  read it and send it back; `document_discount_reduces_tax` says which way an invoice was
  worked out, and sending it as `true` on an update moves an older one. See
  [What a sales line carries](#what-a-sales-line-carries).
- **An update keeps the header fields it leaves out.** On an invoice, sales receipt,
  credit memo, sales order or bill, an optional field of the document itself that isn't in
  the request stays as it was, and `null` clears it. Before, leaving one out cleared it, and
  so did every update of what only the web app has: an invoice's or credit memo's customer
  message, an invoice's and sales order's shipping date, method, FOB and tracking number,
  and a sales order's sales rep, customer PO number and contract contact. An item keeps its
  category the same way. **If you clear a field by leaving it out, send `null`.** A line is
  still replaced whole. See [§7](#7-things-v1-does-not-do).
- **Quantity × unit price is rounded to the cent.** On every document, half a cent rounds
  up (away from zero when it is negative); before, the fraction was dropped, so
  2.5 × 33.33 was 83.32 and is now 83.33. **Check this if you work totals out yourself.**
  A document saved before keeps its amounts when you send it back with everything you read:
  only a line whose quantity or price is new to it is rounded.
- **Tax as it was charged.** For a sale another system has already taxed, such as an
  online order, invoices, sales receipts and credit memos take the tax as that system
  worked it out. A line's `tax_override_cents` and `secondary_tax_override_cents` are
  the tax for each of its tax codes, used in place of the computed amount.
  `prices_include_tax` on the document makes its prices gross, with the tax taken out of
  each line's amount, so a line's total is exactly quantity × price. And a line's
  discount can be an amount, as a coupon is: `line_discount_cents` with no percentage.
  All three are returned on every read. **If you already send any of these fields** on
  an invoice or a credit memo, they were ignored before: they take effect now. See
  [Recording tax as it was charged](#recording-tax-as-it-was-charged).
- **A sale can come to 0.00.** An invoice or a sales receipt whose total is exactly 0.00
  posts, where it was refused: an order a coupon covered in full (a discount on its lines), a
  free sample, an order paid with a gift card. Stock leaves the shelf and its cost is
  recorded, the invoice is `paid` at once, and the sales receipt brings no money to deposit or
  refund. A total below zero is still a `422`, and its message on `lines` now says so ("The
  invoice total can't be below zero. Use a credit memo for a net credit."). The check now
  counts tax, so a gift card that covers the tax too is accepted, and a taxed coupon that takes
  an exempt sale below zero is refused before anything is saved. So that nothing is given away
  by mistake, a sale that comes to 0.00 because a line left out the price of an item with no
  default one is still a `422`, now on that line's `unit_price_cents`: send `0` to give the
  item away. Bills, credit memos and other documents still need a total above zero. See
  [An order that comes to 0.00](#an-order-that-comes-to-000).
- **Tax codes need an agency (since 1.5.8).** Tax posts to the payable account of its code's tax
  agency. On a code with no agency it used to post to income on a sale, and to one of
  the expense accounts on a purchase, and no tax return showed it. Now posting an invoice,
  sales receipt or credit memo with such tax, or editing a posted one, is a `422`
  `posting-rejected` whose `detail` names the code, and so is a purchase whose tax is
  recoverable. A draft can still be saved. Tax that comes to zero, and purchase tax that
  isn't recoverable (it is part of the cost), need no agency. So that you don't meet this
  later, creating or updating an active tax code that charges sales tax, or recoverable
  tax on purchases, with no `agency_id` is a `422` on that field. **Check this if you
  create tax codes:** send `agency_id` (`GET /tax-agencies`). On an update, an `agency_id`
  you leave out is now kept; before, it cleared the agency. `null` still clears it where
  the code needs none.
- **A receipt on a deposit is protected.** Customer payments (`/receipts`) and sales
  receipts report a read-only `deposit_id`: the deposit that has moved them from
  Undeposited Funds to the bank. While it is set, voiding the receipt, or changing
  its amount or `deposit_to_account_id`, is a `422` naming the deposit; take it off
  the deposit (or delete the deposit) first. Its other fields can still change.
  Before, those requests succeeded and left the bank holding money for a sale that
  was gone or another size. `row_version` and `updated_at` now move when a deposit
  takes or releases a receipt, so `If-Match`, `updated_since` and webhooks see it.
- **A sales receipt line's `fund_id` reaches the ledger.** The income of the line posts to
  its fund, and so do the cost of a tracked item and the credit memo of a refund. Before,
  the fund was kept with the line only. A receipt posted before this keeps its entry as it
  was until it is updated, and until then its refunds post outside the fund too.
- **A journal entry is reversed once.** Posting a draft made with **Reverse** is a
  `422` when the entry it reverses has been voided or another reversal of it is posted,
  and so is voiding an entry while its reversal is posted: void the reversal first.
  Before, each went through and took the entry out of the books twice.
- **Foreign-currency receipts don't go through Undeposited Funds (since 1.5.8).** Putting
  a foreign-currency payment or sales receipt on a deposit is a `422`: the deposit
  could only clear the foreign figure, not the home value Undeposited Funds holds, and
  the difference stayed there for good. Receive foreign money straight into the bank
  account. A sales receipt into a bank account in a foreign currency must be in that
  currency.
- **Bank reconciliations keep to their own lines and period.** `marked_line_ids` refuses
  (`422`) a line that another reconciliation has cleared, or that isn't posted; it used to
  accept one, and completing then took the line from the reconciliation that cleared it.
  `DELETE /bank-reconciliations/{id}` reverses the service charge and interest on their
  own dates instead of today's, and answers `422` when one is dated in a closed period
  (`period-locked`) or is on a filed tax return (`tax-period-filed`).
- **Sales orders can be sent back as read.** A sales order line takes `qty_ordered`
  (what a read returns) as its quantity when `quantity` is left out; before, an item
  line sent back fell to a quantity of 1. On sales orders and credit memos a Discount
  item line accepts the negative `unit_price_cents` it is returned with.
- **Impossible figures are a `422`, not a `500`.** On invoices, sales receipts, credit
  memos and sales orders: a quantity × unit price above 9,999,999,999.99; a line
  discount, markup or invoice discount that comes to more than 21,474,836.47; and an
  `fx_rate` that gives the document no home value. Each names the field. A bill line too
  large to work out is a `422` on `lines`.
- **Invoices and bills made from an order keep their links.** Updating an invoice made by
  `POST /sales-orders/{id}/fulfill`, or a bill made from a purchase order in the web app,
  used to rewrite its lines without their link to the order's lines, so the order showed
  those quantities as not yet invoiced or billed. The links are now kept. See
  [What a sales line carries](#what-a-sales-line-carries).
- **A paid bill can't go below its payments.** Updating a bill to a total below what its
  payments have applied is a `422`, as it already was for an invoice. Reduce the amount
  applied on the bill payment first.
- **Lines keep the order you send them.** On an invoice, bill, credit memo, sales
  order or deposit, a line that left out the first optional field (`description`,
  on the documents with priced lines) was saved after the lines that sent it. With a
  Subtotal or percentage Discount line, which work on the lines above them, that
  could change the amounts. Lines are now saved in the order of the request.
- **A missing exchange rate says so.** A document in a foreign currency with no
  `fx_rate`, when no rate is on file and none can be fetched, is a `422`
  `posting-rejected` with the message "No exchange rate available for USD→CAD on or
  before 2026-12-01." Send `fx_rate` to post it. It used to be a generic `422`, or a
  `500` when the rate service was down.
- **Three refusals got clearer.** An account's type change refused because it's a
  system account or has transactions is now a validation error on `subtype`
  (still `422`, same message, now with `errors`). A zero-total credit memo or cheque, or
  an invoice or sales receipt with nothing on it, reaching the poster is a client-safe
  `zero-total` problem rather than the generic "This document could not be posted." text.
- **Spec corrections.** The list `meta` now documents everything it always
  returned (`from`, `to`, `path` and the pager `links`); a `409` refusing a delete
  documents its `blockers`; and an item's `income_account_id` is documented as
  nullable — it's still required when you create or update an item, unless it's a
  Subtotal or Payment item, but an item stored without one (an import, or older data)
  returns `null`.

## What's new in 1.5.8 for integrators

- **Contacts take a second default tax code.** Customers, vendors and employees accept and
  report `default_secondary_tax_code_id` beside `default_tax_code_id` (for example QST
  beside GST). It must differ from the first. An update that sends only
  `default_tax_code_id` keeps the second code unless the first one changes.
- **A filed return protects a line's second tax too.** A document whose
  `secondary_tax_code_id` belongs to an agency with a filed return for its date is a `422`,
  as one whose `tax_code_id` does already was.
- **Payroll entries follow the key creator's role.** For a key whose creator can't open pay
  runs, `/journal-entries` lists the entries of pay runs, payroll cheques and remittances as
  `Payroll` with their totals and no lines, and reading or changing one by id is a `403`.
- Refunds of foreign-currency credit memos, tax codes that need an agency, and
  foreign-currency receipts on deposits also changed in 1.5.8. They are described under
  1.6.0 above, marked "since 1.5.8".

## What's new in 1.5.7 for integrators

- **Contacts take their own email messages.** `invoice_email_message` and
  `estimate_email_message` (up to 2,000 characters each) replace the organization's default
  message on that customer's invoice and estimate emails. `null` uses the organization's
  default, and leaving one out of an update keeps it. See
  [§5.2](#52-create-a-customer).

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
  (a discount or credit). The invoice must still net **above zero** (since 1.6.0, exactly
  zero is fine too), or the request fails with `422` — a net credit is a credit memo. Credit memos and sales orders
  keep `unit_price_cents >= 0`. See [§2](#2-conventions).
- **`balance_cents` on invoices, `unapplied_cents` on receipts.** The server's own
  figures for what is still owed and what a receipt has not yet applied — stop
  computing `total_cents - amount_paid_cents`. See
  [§5.3](#53-invoice--payment-end-to-end).
- **`sales_rep_id` on invoices and credit memos.** Accepted on create and update and
  echoed in the response. The contact must be an employee (`is_employee = true`) in
  the calling key's organization. See [§8](#8-reference-foreign-key-tables-per-organization).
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

All requests authenticate with an **API key scoped to one organization**.

- A key belongs to exactly one organization. The key implies the organization on
  every request — there is **no** `{company}` in the URL.
- The **Owner**, or a member whose role includes **API keys** (**Full Access**, or a role
  of your own that grants it), can mint, rotate, and revoke keys from
  **Settings → Security → API keys** in the web UI.
- Keys are shown **once** at creation. We store only a SHA-256 hash, plus
  the prefix and last 4 characters for display. Lost keys must be rotated.
- An app can also collect its own key, with nobody copying one: the
  [connect link](#14-connect-link-a-key-without-copy-and-paste).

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

Reasons: missing header, unknown token, revoked key, expired key.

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
- **`webhook-endpoints` is under no domain.** A restricted key has it only if it was
  given `webhook-endpoints:read` or `webhook-endpoints:write` by name: `settings:write`
  doesn't include it, so a settings key made before 1.6.0 can't start registering
  addresses.
- **`reports` is under no domain either.** `reports:read` opens every report. Without
  it, each report accepts only the scope of its own domain ([§3.1](#31-reports)):
  `accounting:read` opens the trial balance, profit and loss, balance sheet, cash flow
  and general ledger, but not the A/R aging (`sales:read`), the A/P aging
  (`purchases:read`) or sales tax (`tax:read`).

Every read endpoint requires `{resource}:read`; every write and every action
endpoint requires `{resource}:write`. For `webhook-endpoints`, the person who created
the key must also be allowed to manage API keys in the organization. `reports` is
read-only: there is no `reports:write`. `classes`, `locations` and `funds` have no `:write`
either.

A resource's `:write` covers its actions, and some actions write more than that
resource. **A key with `sales-receipts:write` can refund**: `POST
/sales-receipts/{id}/refund` posts a credit memo and pays the money out of the account
it names, which can be a bank account, without `credit-memos:write` or
`receipts:write`. In the same way `invoices:write` and `credit-memos:write` cover their
own `refund`, and `sales-orders:write` covers `fulfill`, which creates an invoice. Give
those scopes only to a key that should be able to.

**A payment line on an invoice needs `receipts:write` too**, because posting the invoice
records a customer payment. With only `invoices:write`, adding, changing or removing a line
with a Payment item is a `403` `insufficient-scope`, on a draft as well. The person who
created the key also needs the matching permission on payments received (Create to add a
line, Modify to change its item or amount, Delete to remove it), or the answer is a `403`
`insufficient-permission`. Send a saved payment line back with the same item and amount and
the rest of the invoice can still be updated, except its customer, date and exchange rate:
those are the payment's too, so changing them needs Modify. Voiding or deleting the whole
invoice needs `invoices:write` only.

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

**A key can do no more than the person who created it.** Whatever its scopes, it is
held to what that person may do in the organization today (**Settings → Users and
roles**): an action they can't take answers `403`
`insufficient-permission`, and what they can't see is left out
(`balance_cents` on accounts is `null` without View balance; see also
[Payroll entries](#payroll-entries)). It stops working when they leave. A key with no
recorded creator, such as one made from the server's console, has its scopes as its
only limit.

**Changing a key's scopes.** Editing a key under **Settings → Security → API keys**
changes what it may do without changing the token. Anyone who may manage API keys can
take scopes away from a key. Adding some, or clearing them all for full access, is for
the person who created it or an owner of the organization. Nobody can add scopes to a
key that came from the [connect link](#14-connect-link-a-key-without-copy-and-paste).
Rotating a key makes a new one with the same scopes, created by whoever rotated it and
so capped at *their* role.

### 1.2 Rate limits

Two limits apply, whichever is hit first:

| Limit | Bucket |
|---|---|
| **120 / minute** | per client IP |
| **60 / minute** | per API key |

Exceeding either returns `429` with `Retry-After` and `X-RateLimit-*` headers. The
throttle runs *before* key authentication, so requests with bad keys are limited too
— which is the point: it caps brute-forcing the key lookup.

A `POST /batch` ([§2.7](#27-batch-many-operations-in-one-request)) counts as **one**
request against both limits, however many operations it carries. Its operations
count against a third limit instead:

| Limit | Bucket |
|---|---|
| **600 operations / minute** | per API key, for the operations inside batches |

The whole batch is weighed before anything runs. If it has more operations than the
key has left for the minute, the batch gets `429` with `Retry-After`, and none of
its operations ran. An operation the batch had no time or room left to start
([§2.7](#27-batch-many-operations-in-one-request)) doesn't count. (The person who
runs your LineLedger can change the 600, the 50 operations and the 512 KB of JSON a
batch may hold, the 20 seconds it may run and the 16 MB it may answer with.)

Every response also carries the IETF httpapi fields, so a client can pace itself
before it hits the limit:

```http
RateLimit-Policy: "key";q=60;w=60, "ip";q=120;w=60
RateLimit: "key";r=57
```

`r` is what's left of this key's minute. On a `429`, `RateLimit` adds `t`, the
seconds until the window resets (the same as `Retry-After`).

A batch's response reports the operations allowance next to the request limit:

```http
RateLimit-Policy: "key";q=60;w=60, "ip";q=120;w=60, "operations";q=600;w=60
RateLimit: "key";r=57, "operations";r=550
```

When it is the operations allowance that refused a batch, `t` is on `"operations"`.

`POST /connect/token` ([§1.4](#14-connect-link-a-key-without-copy-and-paste)) takes
no key and has a limit of its own: **10 / minute** per client IP, with
`Retry-After` and `X-RateLimit-*` on its `429` and no `RateLimit` fields.

### 1.3 Check a key

`GET /me` tests the key you send with it. Any valid key may call it, whatever its
scopes, and it only reads, so it's the call to put behind a "Test connection"
button:

```bash
curl -s https://your-host/api/v1/me -H "Authorization: Bearer $KEY"
```

```json
{
  "data": {
    "organization": {
      "name": "Maple Leaf Consulting Inc.",
      "slug": "maple-leaf-consulting",
      "country": "CA",
      "region": "BC",
      "currency_code": "CAD",
      "timezone": "America/Vancouver",
      "fiscal_year_start_month": 1,
      "lock_date": "2025-12-31"
    },
    "key": {
      "label": "Storefront sync",
      "last_four": "R823",
      "scopes": ["customers:write", "invoices:write", "items:read", "reports:read"],
      "full_access": false,
      "expires_at": "2027-05-01T00:00:00+00:00",
      "created_at": "2026-05-01T16:20:00+00:00"
    },
    "access": {
      "customers": { "read": true, "create": true, "update": true, "delete": false },
      "invoices": { "read": true, "create": true, "update": true, "delete": false },
      "receipts": { "read": false, "create": false, "update": false, "delete": false },
      "items": { "read": true, "create": false, "update": false, "delete": false },
      "reports": { "read": true, "create": false, "update": false, "delete": false }
    },
    "report_access": {
      "trial-balance": false,
      "profit-and-loss": false,
      "balance-sheet": false,
      "cash-flow": false,
      "general-ledger": false,
      "ar-aging": true,
      "ap-aging": false,
      "sales-tax": false
    },
    "application": {
      "version": "1.6.4",
      "openapi_url": "https://ledger.example.com/api/v1/openapi.json"
    }
  }
}
```

`access` has an entry for every resource in [§3](#3-the-resource-map); five are shown
here.

- **`organization`** is where every request made with this key lands. `country` is
  `CA`, `US` or `GB`; `region` is the province, state or nation from its address, or
  `null`. `currency_code` is the home currency and `timezone` an IANA name.
- **`organization.lock_date`** is the closing date: the books are closed through it.
  For a document dated on or before it, three things are refused with a `422`
  `period-locked` problem: posting it (as it is created, or with `POST …/post`) and,
  once it is posted, editing it or deleting it for good with `?permanent=true`.
  Two things are not. A draft can be created, edited and deleted whatever its date;
  it is checked when it is posted. A void (`POST …/void`, or a plain `DELETE` of a
  posted document) writes a reversing entry dated today, so today's date is checked,
  not the document's. Read `lock_date` before you post an order from an earlier
  period. It is `null` when no period is closed, and also when the key can't create,
  update or delete anything: only a key that can write is shown the date.
- **`key`** is the key itself: its label, last four characters, `scopes` exactly as
  they were given, and `expires_at` and `created_at` in UTC (`expires_at` is `null`
  for a key that never expires). `full_access` is `true` when the key has no scopes,
  so its scopes limit nothing; its creator's role still does, which is what `access`
  is for. Nothing identifies the person who created it.
- **`access`** is what the key can do with each resource: `read` (list, and get one),
  `create`, `update` and `delete`. Each is `true` only when the key's scopes
  ([§1.1](#11-scopes)) **and** the role of the person who created it both allow it,
  as they stand when you ask. In the example the key holds `invoices:write`, but it
  was made by someone whose role can't delete invoices, so `invoices.delete` is
  `false` and a `DELETE` would get a `403` `insufficient-permission` problem. The
  actions follow these: `post`, `file` and `complete` need what `update` needs, and
  `void` and `cancel` what `delete` needs. `refund` and `fulfill` write other
  documents as well (a [sales receipt's refund](#refunding-a-sales-receipt) writes two),
  so the creator's role must also allow creating those; `access` doesn't answer for
  those two actions. For `webhook-endpoints` it means the endpoints this key
  registered itself ([§2.6](#26-webhooks)), and all four are `false` while webhooks are
  turned off on the installation.
- **`report_access`** lists the reports one by one, because each has its own scope
  and permission ([§3.1](#31-reports)). `access.reports.read` is `true` when at least
  one of them is.
- **`application`** is the LineLedger release that answered, and where it serves its
  OpenAPI document.

A key that is missing, unknown, revoked or expired gets the `401` `unauthenticated`
problem shown under [Authentication](#1-authentication): that is the "test failed"
answer. `GET /me` counts toward the rate limits like any other request.

### 1.4 Connect link: a key without copy and paste

Instead of asking someone to create a key and paste it into your app, send them to
LineLedger to approve your app, and collect the key yourself. It is an
authorization-code flow with PKCE ([RFC 7636](https://www.rfc-editor.org/rfc/rfc7636))
whose result is an ordinary API key. There is nothing to register first: no client
id and no client secret.

1. **Make a verifier and its challenge**, and keep the verifier on your server.
2. **Send the person's browser** to `/connect/authorize` on the LineLedger
   installation. That address is in the web app, not under `/api/v1`.
3. **They log in, choose the organization and approve.** The screen shows your
   app's name (marked as not verified: it is whatever you sent), your whole
   `redirect_uri` with its host in bold, the scopes in plain words, and where
   their own role allows less than you asked for. For an address on their own
   computer it also warns them that this is for developers testing an app.
4. **Their browser comes back** to your `redirect_uri` with `code` and `state`, or
   with `error=access_denied` and `state` if they cancelled.
5. **Your server swaps the code** at `POST /api/v1/connect/token` and receives the
   key.

LineLedger never calls an address you supply. The code travels in the person's
browser; the key travels only in the answer to a request your own server makes, and
the verifier proves that the server asking is the one that started.

**An installation may have it turned off.** Whoever runs a LineLedger installation can
switch the connect link off, so keep a field where someone can paste an API key they
created themselves. Where it is off:

- `/connect/authorize` answers `404` with a short page telling the person that
  connecting an app by link is turned off and where to create a key. They aren't asked
  to log in, and their browser never comes back to your `redirect_uri`, so you hear
  nothing: offer the pasted key on the screen they left from.
- `POST /connect/token` answers `404` `connect-link-disabled`, also for a code handed
  out before it was turned off.
- Keys your app already has keep working until somebody revokes them.

#### The verifier, the challenge and the link

```php
// 32 random bytes, base64url-encoded: a 43-character verifier.
$verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

// S256: SHA-256 of the verifier (the raw bytes, not hex), base64url-encoded, no padding.
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

// Yours, to recognise the answer when the browser comes back.
$state = bin2hex(random_bytes(16));

// Keep $verifier and $state with this person's session on your side, then redirect to:
$url = 'https://your-host/connect/authorize?'.http_build_query([
    'app_name' => 'Maple Street Shop',
    'scopes' => 'sales:write,items:read',
    'redirect_uri' => 'https://shop.example/lineledger/callback',
    'state' => $state,
    'code_challenge' => $challenge,
    'code_challenge_method' => 'S256',
]);
```

| Parameter | Required | Rules |
|---|---|---|
| `app_name` | yes | Up to 80 characters of plain text, no line breaks or invisible characters. It becomes the key's label. The person is told LineLedger hasn't verified it. |
| `scopes` | yes | Comma-separated scopes from [§1.1](#11-scopes), at either grain: `sales:write,items:read`. |
| `redirect_uri` | yes | A complete `https://` address of at most 2,000 characters: a host name, an optional port, a path and a query. The host must be a DNS name (not an IP address, in any notation) and not the LineLedger installation's own. No fragment (`#…`), no user name or password, no `.` or `..` segment in the path (encoded or not), no `code`, `state` or `error` parameter of its own (after `&` or `;`), and only ASCII (write an international domain in its `xn--` form). Plain `http://` is accepted for `localhost`, `127.0.0.1` and `[::1]` only, for development. The person is shown all of it, so keep it short and recognisable. |
| `state` | no | Up to 512 printable ASCII characters, returned to you unchanged. |
| `code_challenge` | yes | Base64url of the SHA-256 of your verifier: exactly 43 characters, no `=` padding. A hexadecimal hash is refused. |
| `code_challenge_method` | yes | `S256`. There is no `plain`, and leaving it out is refused. |

A link that breaks a rule gets a page listing what is wrong with it, for you to read
while you build. The browser is never sent to the `redirect_uri` of a link that
failed, so you get no `error` for a malformed link.

**Why scopes are required.** A key with no scopes has full access
([§1.1](#11-scopes)), and a link is something anyone can make and send to anyone, so
a link can't ask for that. Name what your app needs, as narrowly as it will do the
job. Whatever you ask for, the key is also capped at what the person who approves
may do in the organization, now and later; the screen tells them where their role
allows less, and those calls answer `403` `insufficient-permission`.

**Who can approve.** Someone who may create API keys in the organization: the Owner,
or a member whose role allows creating API keys. They confirm who they are on the
screen (their password, or their identity provider where they log in through single
sign-on, and a fresh two-factor code if they use two-factor authentication). Where
the installation keeps API access behind two-factor authentication, they and the
organization's owner must have it on. Someone in several organizations chooses one.
Someone who can create keys in none is told so, and your `redirect_uri` hears
nothing.

#### Back at your redirect address

```http
GET /lineledger/callback?code=9YqT0mWl2cXv7RkPz4nB8dHs1gJf6uAe3oLiCtNyQwEx5ZrMbVaKpDhG0SjUo7Ia&state=5f3c…
```

or, when the person cancelled:

```http
GET /lineledger/callback?error=access_denied&state=5f3c…
```

Check that `state` is the one you sent before you do anything with `code`. If your
`redirect_uri` had a query of its own, the answer is added to it.

#### Swapping the code for the key

```bash
curl -X POST https://your-host/api/v1/connect/token \
  -H "Content-Type: application/json" \
  -d '{
    "code": "9YqT0mWl2cXv7RkPz4nB8dHs1gJf6uAe3oLiCtNyQwEx5ZrMbVaKpDhG0SjUo7Ia",
    "code_verifier": "dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk",
    "redirect_uri": "https://shop.example/lineledger/callback"
  }'
```

```json
{
  "data": {
    "api_key": "ll_live_4hT9cQ2mXw7Lr0Zb5VnK8sJd1FgP6yAe3uRiCoNt",
    "key": {
      "label": "Maple Street Shop",
      "last_four": "CoNt",
      "scopes": ["sales:write", "items:read"],
      "expires_at": null
    },
    "organization": {
      "name": "Demo Company Inc.",
      "slug": "demo",
      "country": "CA",
      "currency_code": "CAD",
      "timezone": "America/Vancouver"
    },
    "api_base_url": "https://ledger.example.com/api/v1"
  }
}
```

There is no `Authorization` header: this is the one call made without a key. The
answer is `201` and is never cached. `api_key` is the key, shown this once; store it
as you would a password and send it as `Authorization: Bearer <key>` from then on.
It is an ordinary key: labelled with your `app_name`, limited to the approved
scopes, created by the person who approved and so capped at their role, with no
expiry.

- A code lasts **10 minutes** and works **once**.
- `redirect_uri` must be the one you sent to `/connect/authorize`, character for
  character.
- **Don't retry the exchange.** Any attempt that reaches the code uses it up, a
  failed one included. And if the same complete exchange (the code, its
  `redirect_uri` and its `code_verifier`) arrives a second time within the code's
  10 minutes, the key the first one made is **revoked**: two parties holding all
  three means they leaked. A code on its own, seen in a log or a browser's history,
  can't revoke anything. That is also why this call takes no `Idempotency-Key`. If
  you didn't get the `201`, send the person through the link again.
- At most 10 exchanges a minute from one address ([§1.2](#12-rate-limits)).

| Status | `type` slug | Meaning |
|---|---|---|
| `400` | `connect-code-invalid` | The code is unknown, expired or already used, or the `redirect_uri` or `code_verifier` isn't the approved one. The answer never says which. A wrong `redirect_uri` or `code_verifier` on a good code is recorded in the organization's security log. Start again. |
| `403` | `insufficient-permission` | The code was right, but the person who approved has since left the organization, been disabled, or lost the permission to create API keys. No key was made. |
| `403` | `organization-read-only` | The organization became read-only. No key was made. |
| `404` | `connect-link-disabled` | The connect link is turned off on this installation. No key was made and starting again won't help: ask the person for an API key. |
| `422` | `validation-failed` | A field is missing or malformed; `errors` says which. The code is untouched, so fix the request and send it again. |
| `422` | `two-factor-required` | The installation keeps API access behind two-factor authentication and the approver or the organization's owner no longer has it on, or the organization requires it of the approver and they have turned it off. |
| `429` | `rate-limited` | More than 10 exchanges a minute from your address. Wait `Retry-After` seconds; the code keeps ageing meanwhile. |

```json
{
  "type": "https://ledger.example.com/docs/api/problems/connect-code-invalid",
  "title": "Connect code not valid",
  "status": 400,
  "detail": "This code can't be exchanged: it is unknown, expired or already used, or the redirect_uri or code_verifier doesn't match the connection that was approved.",
  "message": "This code can't be exchanged: it is unknown, expired or already used, or the redirect_uri or code_verifier doesn't match the connection that was approved."
}
```

#### Afterwards

The key appears under **Settings → Security → API keys** marked "Connected app" with
your redirect host. The person can revoke it there at any time, and it is revoked
with their other keys if they are removed from the organization or their role is
narrowed. There is no refresh token: when the key starts answering `401`, run the
connect link again.

Scopes can be taken away from the key there, but nobody can add any, the person who
approved it included: it never does more than the screen showed them. If your app needs
another scope, run the connect link again with the full list, start using the new key,
and ask them to revoke the old one.

- **Check it with `GET /me`** ([§1.3](#13-check-a-key)). It names the organization
  and the key as the answer above does, and adds what the key can do in each
  resource once the approver's role is applied, which can be less than the scopes
  they approved.
- **A webhook endpoint the key registers** ([§2.6](#26-webhooks)) stops with the
  key: it is paused when the key is revoked, by the person or by a repeated
  exchange. To register one, the link has to ask for `webhook-endpoints:write` by
  name, as in `sales:write,webhook-endpoints:write`: no other scope includes it.
- **`POST /connect/token` can't be an operation of a batch**
  ([§2.7](#27-batch-many-operations-in-one-request)): a batch reaches only endpoints
  that take a key. Sent as one, it is refused with a `422` in its place and the code
  stays unspent.

---

## 2. Conventions

| Aspect | Rule |
|---|---|
| Base URL | `/api/v1` |
| Content type | `application/json` for both request and response |
| Money | All money fields are **integer cents** (e.g. `total_cents: 10500` = $105.00). Never floats. |
| Quantities | Strings, up to 4 decimal places (e.g. `"quantity": "1.5"`). |
| Negative lines | `unit_price_cents` may be **negative** on an invoice or sales receipt line to record a discount or credit as its own line (e.g. a coupon, or a member discount posted to a contra-revenue account). `quantity` stays positive — the sign lives on the price. The document's **total can be 0.00 but not below it**; a net credit is a credit memo, not an invoice. Credit memos and sales orders reject a negative price, except when you edit the credit memo of a [refunded sales receipt](#refunding-a-sales-receipt), which has that sale's lines. For a discount on one line, see [What a sales line carries](#what-a-sales-line-carries). |
| Negative quantities | `quantity` may be **negative** on a credit memo line, but not zero (`"0"` and `"0.00"` are both refused). Use it when a credit memo refunds one item and re-charges the customer for a substituted one: `"quantity": "-1"` × `unit_price_cents: 19500` is a −$195.00 line, Sales by Item counts it as one sold, and it posts as a **credit** to its account (and to tax payable, if it is taxed). `unit_price_cents` stays at 0 or above. The credit memo **total must stay above zero**; the check runs on the lines' pre-tax subtotal, draft or not. |
| Prices that include tax | On an invoice, sales receipt or credit memo, `prices_include_tax: true` makes every `unit_price_cents` a price **including** tax. A line's total is then exactly quantity × price (plus its markup, less its discount), the tax is taken out of that amount instead of added to it, and `amount_cents` is the gross amount. `line_subtotal_cents`, `subtotal_cents`, `tax_cents` and `total_cents` mean what they always do. Default `false`; an update that leaves it out keeps the document's setting. See [Recording tax as it was charged](#recording-tax-as-it-was-charged). |
| Tax as charged | On a line of those three documents, `tax_override_cents` and `secondary_tax_override_cents` are the tax for `tax_code_id` and `secondary_tax_code_id` exactly as another system charged it, used in place of the computed amount. A non-zero amount needs its tax code on the same line, and that tax code needs a tax agency to post to; it takes the line's sign. Zero is always allowed: on a line with no tax code it means nothing was stated, and reads back `null`. Left out, the tax is worked out from the rate, as it always was. |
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
| Exact-match filters | A parameter named after the field it matches: `contact_id`, `invoice_no`, `type`, `is_active`, … Which list takes which is in the table below. |
| `sort` + `direction` | Sort by a **whitelisted** column, `asc` or `desc`. An unrecognized `sort` is silently ignored and the resource's default ordering applies. |
| `updated_since` | Sync feed: only records changed at or after this moment, oldest change first, paged by `cursor` — see [§2.5](#25-keeping-in-sync). `sort` and `direction` are ignored with it. |
| `cursor` | With `updated_since`: the previous page's `meta.next_cursor`, unchanged. Anything else is a `422` naming `cursor`. |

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

**Exact-match filters** narrow a list to the records whose field is exactly the
value you send. Each is documented as its own parameter on the list in the spec. A
list in more than one row takes the filters of each.

| List | Filters |
|---|---|
| `accounts` | `type` (`asset`, `liability`, `equity`, `income`, `expense`), `subtype` (`bank`, `accounts_receivable`, … the same values the record returns), `is_active` |
| `customers`, `vendors`, `employees` | `email`, `account_no`, `is_active` |
| `items` | `sku`, `type` (`service`, `non_inventory`, `other_charge`, `inventory`, `bundle`, `subtotal`, `discount`, `payment`), `is_active` |
| `invoices`, `receipts`, `sales-receipts`, `credit-memos`, `sales-orders`, `bills`, `bill-payments` | `contact_id` |
| every numbered document, `assets` included | its own number, under the name the record returns it: `invoice_no`, `order_no`, `receipt_no`, `sales_receipt_no`, `credit_memo_no`, `bill_no`, `payment_no`, `cheque_no`, `deposit_no`, `transfer_no`, `entry_no`, `asset_no`, `adjustment_no`, `tax_return_no` ([§2.2](#22-document-numbers) says which list has which) |
| `receipts`, `sales-receipts`, `bill-payments`, `tax-return-payments` | `reference` |
| `bills` | `vendor_reference` |
| `tax-codes`, `tax-agencies`, `payment-terms`, `payment-methods`, `classes`, `locations`, `funds`, `assets`, `asset-categories` | `is_active` |

```http
GET /api/v1/accounts?type=income,expense&is_active=true&sort=code&direction=asc
GET /api/v1/customers?email=billing@acme.com
GET /api/v1/invoices?contact_id=42&status=posted&from=2026-01-01
GET /api/v1/sales-receipts?sales_receipt_no=WEB-1042
```

- **`type` and `subtype`** take one value or several separated by commas, and
  return the records matching any of them.
- **`email`, `account_no`, `sku`, document numbers and references** match the whole
  value: `?account_no=WC-104` does not match `WC-1042`. Spaces around the value you
  send are ignored. Unaccented letters match whatever their case. Accented
  letters follow the database: MySQL ignores their case and accents (`?sku=CAFE`
  matches `CAFÉ`), SQLite compares them exactly. Use `search` for a partial match.
- **A text filter can return several records**, so read all that come back. Nothing
  keeps an `email`, `account_no`, `sku`, `reference` or `vendor_reference` from being
  used twice, and `cheque_no` often is ("EFT"). The other document numbers are unique
  in the organization, but on SQLite `INV-1` and `inv-1` count as two numbers, and the
  filter returns both. Drafts and voided documents are returned too: check `status`,
  or on a list without one `is_posted`, `posted_at` and `voided_at`.
- **`is_active`** is `true` or `false` (`1` and `0` work too). Left out, a list
  returns active and inactive records alike, as it always has.
- **`contact_id`** is the customer's or vendor's id. An id nobody has returns an
  empty list. A sales receipt recorded with no customer has no `contact_id`, so no
  value of the filter returns it.
- **Filters combine** with each other and with `search`, `status`, `from`/`to`,
  `sort`, paging and `updated_since` (every condition must hold). Don't filter a
  sync feed on a field that can change (`is_active`, `status`): a record that
  stops matching drops out of the feed unseen, so read it whole and filter what
  you read.
- **A value a filter can't use is a `422`**, a `validation-failed` problem whose
  `errors` names the parameter: an unknown `type`, an `is_active` that is neither
  true nor false, a `contact_id` that isn't a whole number above zero, or an empty
  value (`?email=`). `status` and `sort` are older and stay lenient: an unknown
  `status` matches nothing and an unknown `sort` is ignored. A list ignores a
  filter it doesn't have (`?type=` on customers).
- **No list parameter takes an array.** `?status[]=posted`, and the same for
  `search`, `sort`, `direction`, `from`, `to`, `per_page` and `updated_since`, for
  `bill_type` on bills and for `since` on the deletions feed, is a `422` naming the
  parameter. So is a `from` or `to` that doesn't read as a date.

```json
{
  "type": "https://ledger.example.com/docs/api/problems/validation-failed",
  "title": "Validation failed",
  "status": 422,
  "detail": "The type filter must be one of: asset, liability, equity, income, expense. Separate several with commas.",
  "message": "The type filter must be one of: asset, liability, equity, income, expense. Separate several with commas.",
  "errors": {
    "type": ["The type filter must be one of: asset, liability, equity, income, expense. Separate several with commas."]
  }
}
```

### 2.2 Document numbers

Every numbered document except sales orders takes its number on create. Omit the
field and the server assigns the next free number in the organization's own format
(`INV-000124`, `DEP-000012`, …), skipping any that already exist. A number
you supply can be up to 40 characters long; a longer one is a `422` naming the field.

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
[§5.4](#54-retries-and-idempotency)). To ask whether a number is taken before you
send it, filter the list by it: `GET /invoices?invoice_no=WEB-1042`
([§2.1](#21-listing-filtering-sorting-pagination)).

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
  carried `If-Match`, otherwise a `503`. Send it again.
- Posting in a foreign currency with no `fx_rate`, and no rate on file, looks the rate up
  first, and your other writes wait for that. Send `fx_rate` if you have it. With no rate
  to be found, the write is a `422` that names the two currencies and the date.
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
  pages while you read. Other filters (`status`, `from`/`to`, `search`) still apply,
  but don't filter a sync feed on a field that can change: a customer made inactive
  never appears in `?updated_since=…&is_active=true`, so read the feed unfiltered
  and filter what you read.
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
- **To find a customer you haven't matched yet**, filter instead of downloading the
  list: `GET /customers?account_no=WC-1042` if you stored your own number in
  `account_no` when you created them ([§5.2](#52-create-a-customer)), or
  `GET /customers?email=billing@acme.com`. Neither is unique: if more than one
  comes back, don't guess.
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

### 2.6 Webhooks

Polling tells you what changed when you ask. A webhook tells you when it happens:
register an address, and LineLedger sends it a small signed `POST` each time a record
is created, updated or deleted.

Whoever runs the installation can turn webhooks off. Every `/webhook-endpoints` request
is then a `404` whose `detail` is `Webhooks are turned off on this installation.`, and
`GET /me` shows no access to them. Your endpoints are kept. Once webhooks are back on
they work again, but what changed in between is not sent: your `updated_since` sync
([§2.5](#25-keeping-in-sync)) picks it up.

```bash
curl -s -X POST "https://your-host/api/v1/webhook-endpoints" \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"url": "https://shop.example.com/wc-api/lineledger", "description": "Online store", "events": ["invoices.*", "customers.updated"]}'
```

```json
{
  "data": {
    "id": 3,
    "url": "https://shop.example.com/wc-api/lineledger",
    "description": "Online store",
    "events": ["invoices.*", "customers.updated"],
    "status": "active",
    "paused_reason": null,
    "secret": "whsec_Zx81mKq4Tn6Vb0Yp2Rf7Lc5Hd3Wj9Sg1Ua4Ei8Oo",
    "consecutive_failures": 0,
    "failing_since": null,
    "last_success_at": null,
    "last_failure_at": null,
    "last_failure_reason": null,
    "disabled_at": null,
    "metadata": {},
    "row_version": 1,
    "created_at": "2026-12-18T15:20:00+00:00",
    "updated_at": "2026-12-18T15:20:00+00:00"
  }
}
```

**Store `secret` now.** It signs every event, and this response and
`POST /webhook-endpoints/{id}/rotate` are the only places it ever appears.

- **The address** must be `https://`, on the public internet, with no user name or
  password in it and no dot at the end of the host. A host that doesn't resolve, or
  that is on a private, loopback, link-local or cloud-metadata address, is a `422`
  on `url` (one message for both, so the answer says nothing about the server's
  own network); so is this LineLedger site's own host. The check is repeated on
  every delivery, and redirects are never followed, so give the final address.
  The address comes back as it will be called: scheme and host in lower case,
  nothing after a `#`. (The operator of a self-hosted install on a private network
  can allow private addresses.)
- **`events`** takes `*` (everything, the default), a resource with `.*`
  (`invoices.*`), or single events (`invoices.updated`). There is a `created`,
  `updated` and `deleted` event for every resource in [§3](#3-the-resource-map)
  except `webhook-endpoints` itself.
- **Who can.** The key needs `webhook-endpoints:write`, by name
  ([§1.1](#11-scopes)), and the person who created it must be allowed to manage API
  keys in the organization. An organization can have 10 endpoints, counting the ones
  your key can't see.
- **A key reaches only its own.** It lists, reads, changes, rotates, tests and deletes
  the endpoints it registered itself; any other is left out of the list and is a
  `404`, including one registered with another key of the same person or set up in the
  web app. Settings → Webhooks in the web app shows them all. An endpoint stops being
  your key's when someone points it elsewhere, adds events to it or turns it back on
  there. After a key is rotated, register again with the new one; the old endpoint
  stays paused until someone deletes it in Settings. (`GET /deletions` gives the ids of
  deleted endpoints, whoever registered them, and nothing else about them.)
- **What it is sent.** Only events about resources your key can read: its scopes,
  and what the person who created it may view, exactly as for a `GET`. A key with
  `invoices:read` that subscribes to `*` is sent invoice events and nothing else.
  This is asked again at every attempt, retries included: if the role or scopes are
  narrowed, or the key expires, what was already waiting isn't sent either, and its
  delivery is marked `failed` with the reason. Subscribing to a resource you can't read is not an error; nothing arrives.
- **It stops with the key.** An endpoint answers to the key that registered it. If
  that key is revoked or rotated, or the person who created it is removed from the
  organization, has their role changed or their account disabled, the endpoint is
  set to `paused` with a `paused_reason`.
- **Who answers for it can change.** Whoever points it at another address, adds
  events to it or sets it back to `active` takes it over: from then on it is sent what
  *they* can read, and what was still waiting under the person before is dropped.
  Taking events away, or changing the description, hands nothing over.

#### What an event says

This is the whole body, and the only kind of body:

```json
{
  "id": "evt_01jfc3x9q8t2m4n6p8r0s2v4w6",
  "type": "invoices.updated",
  "created_at": "2026-12-19T17:03:11Z",
  "data": {
    "resource": "invoices",
    "id": 901,
    "row_version": 7,
    "document_number": "INV-000123",
    "url": "https://ledger.example.com/api/v1/invoices/901"
  }
}
```

It names the record; it doesn't carry it. `GET` the `url` with your key to read the
record, so your key's scopes and its creator's role decide what you see, exactly as
for any other read. A `deleted` event has no `url`, and `document_number` is `null`
for list records such as customers and items.

- **Whoever made the change.** The web app, the API (your own writes included), an
  import, a recurring document: the event is the same.
- **`updated` means `row_version` moved** ([§2.4](#24-versions-etag-and-if-match)).
  Posting, voiding, a payment applied to an invoice and a change to its lines all
  move it. So does a deposit taking or releasing a payment or a sales receipt, which
  sends `receipts.updated` or `sales-receipts.updated`, and so does a refund:
  [refunding a sales receipt](#refunding-a-sales-receipt) sends `credit-memos.created`,
  `receipts.created` and `sales-receipts.updated`. A cached balance recomputed
  from the ledger doesn't, so an invoice posted to a customer sends
  `invoices.created` and no `customers.updated`.
- **One event per record per request.** Several changes to a record in one request
  arrive as one event: `created` if the record was made in it, `deleted` if it was
  deleted in it, otherwise `updated`. A batch
  ([§2.7](#27-batch-many-operations-in-one-request)) is one request here: operations
  that change the same record give one event, sent once the batch has answered.
- **Only after the change is saved.** A write that is rolled back sends nothing.
- **Not guaranteed.** The event waits in memory until the request that made the
  change ends; if that process is killed first, the event is never sent. See
  [below](#events-repeat-arrive-out-of-order-and-can-go-missing).
- **Contacts** send one event per role, like `/deletions`: a contact that is both a
  customer and a vendor sends `customers.updated` and `vendors.updated`. Gaining a
  role is `created` for that resource and losing one is `deleted`.
- **A restored record** (one that was deleted and brought back) sends `updated`.

#### Verifying the signature

Each request carries:

| Header | Value |
|---|---|
| `LineLedger-Event` | The event type, e.g. `invoices.updated`. |
| `LineLedger-Delivery` | The delivery's id. The same on every retry of it. |
| `LineLedger-Signature` | `t=<unix time>,v1=<signature>` |
| `User-Agent` | `LineLedger/<version> (webhooks)` |

The signature is the hex HMAC-SHA256 of `<t>.<raw body>`, keyed with the endpoint's
secret. Compute it over the bytes you received, before decoding the JSON, and
compare in constant time. Refuse a `t` more than a few minutes old, so a captured
request can't be replayed later:

```php
function lineledgerSignatureIsValid(string $payload, string $header, string $secret, int $tolerance = 300): bool
{
    parse_str(str_replace(',', '&', $header), $parts);   // "t=…,v1=…" → ['t' => '…', 'v1' => '…']

    $expected = hash_hmac('sha256', ($parts['t'] ?? '').'.'.$payload, $secret);

    return hash_equals($expected, (string) ($parts['v1'] ?? ''))
        && abs(time() - (int) ($parts['t'] ?? 0)) <= $tolerance;
}

$payload = file_get_contents('php://input');             // the raw bytes

if (! lineledgerSignatureIsValid($payload, $_SERVER['HTTP_LINELEDGER_SIGNATURE'] ?? '', $secret)) {
    http_response_code(400);
    exit;
}

http_response_code(204);                                 // answer first, then do the work
```

#### Retries, and what "disabled" means

- **Any `2xx` within 10 seconds is success.** Answer first and do the work
  afterwards. Anything else is a failure: another status, a redirect, a timeout, a
  refused connection.
- **A failed delivery is retried** after 1, 5 and 15 minutes, 1, 2 and 4 hours, then
  8 hours twice: nine attempts over about 23 hours. Then it is given up on.
- **No answer at all holds the rest back.** After three attempts in a row that time out
  or can't connect, nothing more is sent to the endpoint for a minute. Then one
  delivery tries it: if that goes unanswered too, the next try is 5 minutes later, then
  every 15. The others wait without using up an attempt, and all go out as soon as your
  receiver answers, with any status. A `ping` is sent whatever the hold.
- **Events come a few at a time.** LineLedger sends at most three of an organization's
  at once and the next as each is answered, so a quick answer gets you a long run of
  events sooner.
- **An endpoint that keeps failing is switched off**: once it has failed 20 times in
  a row, with no success in between, *and* has been failing for 24 hours
  (`failing_since`), its `status` becomes `disabled`. Both must be true, so a burst
  of events during a short outage doesn't switch it off. Nothing more is sent to
  it, the events that happen meanwhile are not kept for later, and whoever set the
  endpoint up and the organization's owners are emailed. `PATCH` it with
  `{"status": "active"}` (or use Turn back on in the web app) once your receiver
  works again; that starts the count from zero. Then catch up with `updated_since`
  ([§2.5](#25-keeping-in-sync)).
- **`paused`** is the same switch in your hands: `{"status": "paused"}` stops
  deliveries and `{"status": "active"}` resumes them.
- **Pointing an endpoint at a new `url`, adding events to it, or setting it back to
  `active`**, counts as setting it up afresh. Where the installation keeps API access behind two-factor
  authentication, that needs it, like creating one (`422`
  `two-factor-required`).
- **`POST /webhook-endpoints/{id}/ping`** queues a `ping` event (its `data` is just
  `webhook_endpoint_id`) so you can test your receiver. It is sent once and doesn't
  count towards the 20. An organization can send 6 test events a minute; after
  that the answer is `429`.
- **`GET /webhook-endpoints/{id}/deliveries`** is the endpoint's log, newest first:
  each delivery's status, attempts, the status code you answered, how long you took
  (`duration_ms`, `null` when nothing answered) and when the next attempt is due. Like `GET /deletions`, it shows your key only the rows about
  resources it can read (`ping` rows always). Only the status code of your answer
  is read; its body is ignored and never kept. The log is kept 30 days.

```bash
curl -s -X PATCH "https://your-host/api/v1/webhook-endpoints/3" \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"status": "active"}'

curl -s -X POST "https://your-host/api/v1/webhook-endpoints/3/ping" -H "Authorization: Bearer $KEY"

curl -s "https://your-host/api/v1/webhook-endpoints/3/deliveries" -H "Authorization: Bearer $KEY"
```

#### Events repeat, arrive out of order, and can go missing

Delivery is **not guaranteed**. Treat a webhook as a prompt to look, never as the
record of what happened.

- **Events can be lost.** An event is held in memory from the moment the change is
  saved until the request (or job) that made it ends, and only then written down
  and queued. If that process is killed in between, the change stays and the event
  is never sent. An endpoint that is down for a day, paused or disabled misses
  events too. **A periodic `updated_since` and `GET /deletions` sync
  ([§2.5](#25-keeping-in-sync)) is required, not optional**: webhooks make you
  prompt, the sync makes you correct.
- **Events can repeat.** An answer that got lost on the way back means the same
  event comes again. `LineLedger-Delivery` and the body's `id` are the same on
  every retry, so skip what you have already handled.
- **Events are unordered.** A retry can land after a newer event for the same
  record. Keep the `row_version` of your copy of each record and ignore a `created`
  or `updated` event that isn't above it. When you read the record, trust what the
  read returns, not the event.
- **Never ignore a `deleted` event for its `row_version`.** Deleting a record doesn't
  move its version, so the event carries the number you already have. To be sure it
  isn't an old one, for a record that has since been brought back, read the record: a
  `404` means it is gone.
- **Your own writes come back.** A `PATCH` you make sends `updated` too; the
  `row_version` in its response is the one the event carries, so you can tell.
- **After an organization is restored from a backup**, the copy has no webhook
  endpoints, so that it never calls the original's receivers: register them again.

### 2.7 Batch: many operations in one request

At 60 requests a minute, importing a shop's order history one record at a time is
slow. **`POST /batch`** takes up to **50 operations** in one request and runs them
in order, one after another:

```bash
curl -s -X POST "https://your-host/api/v1/batch" \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"operations": [
        {"method": "POST", "path": "/customers",
         "body": {"display_name": "Northwind Traders", "email": "ap@northwind.example"},
         "idempotency_key": "order-1042-customer"},
        {"method": "POST", "path": "/invoices",
         "body": {"contact_id": 12, "invoice_date": "2026-05-20", "memo": "Order 1041",
                  "lines": [{"quantity": "1", "unit_price_cents": 5000, "account_id": 34}]},
         "idempotency_key": "order-1041-invoice"},
        {"method": "POST", "path": "/invoices/901/void", "if_match": "\"7\""}
      ]}'
```

The answer is `200` with one entry per operation, in the order you sent them. Here
the customer was created, the invoice was refused because customer 12 doesn't
exist, and the void went through:

```json
{
  "data": [
    {
      "status": 201,
      "headers": { "ETag": "\"1\"" },
      "body": { "data": { "id": 57, "display_name": "Northwind Traders", "…": "…" } }
    },
    {
      "status": 422,
      "headers": {},
      "body": {
        "type": "https://ledger.example.com/docs/api/problems/validation-failed",
        "title": "Validation failed",
        "status": 422,
        "detail": "The selected contact id is invalid.",
        "message": "The selected contact id is invalid.",
        "errors": { "contact_id": ["The selected contact id is invalid."] }
      }
    },
    {
      "status": 200,
      "headers": { "ETag": "\"8\"" },
      "body": { "data": { "id": 901, "status": "void", "…": "…" } }
    }
  ]
}
```

- **Each operation is the request it describes.** `method` is `GET`, `POST`, `PUT`,
  `PATCH` or `DELETE`; `path` is what follows `/api/v1` in the request's address,
  query string included and percent-encoded as in a URL
  (`/customers?search=acme%20studios&per_page=100`); `body` is the JSON the request
  would carry, left out when it has none. The operation passes the checks a request
  of its own passes — the key's scopes, its creator's permissions, validation, the
  edit lock — and gets the same status, the same body and the same problem
  ([§6](#6-error-reference)). The batch itself needs no scope.
- **`idempotency_key` and `if_match`** are that operation's `Idempotency-Key` and
  `If-Match` headers ([§5.4](#54-retries-and-idempotency),
  [§2.4](#24-versions-etag-and-if-match)). The keys are the same ones ordinary
  requests use: an operation sent again on its own with its key is a replay too.
- **Each operation succeeds or fails by itself.** A failure doesn't stop the ones
  after it, and nothing is rolled back across operations. `200` only says the batch
  ran: **read every entry's `status`**.
- **An entry holds** the operation's `status`, its `headers` and its `body`. The
  headers are the ones you act on, each present only when the operation sent it:
  `ETag`, `Retry-After`, `Idempotent-Replayed`, `Deprecation` and `Link`. `body` is
  `null` where a request of its own would have had none (a `204`).
- **Operations can't refer to each other.** One can't use the id of a customer that
  an earlier one created. Create the customers in one batch, then the invoices,
  with the ids you got back, in the next.
- **A malformed envelope runs nothing.** It's a `422` whose `errors` name each
  problem by its place: `operations.3.path`, `operations.0.method`. A path can't be
  a full URL, contain `..` or name `/batch`, and an operation takes `method`,
  `path`, `body`, `idempotency_key` and `if_match` and nothing else, so a misspelt
  `idempotencyKey` is refused rather than ignored. A name anywhere in the batch that
  starts with a null character (`"\u0000…"`) makes the whole of it unreadable: that is a
  `422` on `operations`.
- **A batch is at most 512 KB of JSON.** A larger one is refused whole, a `422` on
  `operations`, before anything runs: split it into smaller batches. Fifty invoices
  of five lines each are about 40 KB.
- **A batch stays on the endpoints that take your key.** An operation whose path
  leads outside `/api/v1`, or to an endpoint that needs no key (`/openapi.json`),
  is refused with a `422` of its own. The rest of the batch runs.
- **To retry a batch, send it again.** The batch call takes no `Idempotency-Key`
  header of its own (that's a `422`). Give every `POST` operation an
  `idempotency_key` instead: if the connection drops, send the same batch again,
  and the operations that already ran are replayed (`Idempotent-Replayed: true`)
  while the rest run.
- **Rate limits.** A batch is one request; its operations count against the key's
  allowance of 600 operations a minute ([§1.2](#12-rate-limits)). A batch with more
  operations than the key has left gets `429` before anything runs.
- **A batch runs for 20 seconds at most.** The operations run one after another
  inside the one request, so a batch of 50 invoices takes about as long as posting
  50 invoices. Once a batch has run for 20 seconds it starts no more operations:
  the one in progress is finished, and each one not reached is answered in its
  place with a `503` `operation-not-run` problem and `Retry-After`. It was not run
  and changed nothing, and it doesn't count against the allowance. Send those
  again in another batch. Give your HTTP client a timeout of a minute or so.
- **A batch stops once its answers add up to 16 MB.** Creates and updates answer
  with a few kilobytes each, so only large reads come near it. From there the batch
  starts no more operations, and each one not reached is a `503`
  `operation-not-run` as above; its `detail` says which limit it was. The answer
  that reached the limit is there in full, so a reply can be nearly 32 MB. Send the
  operations that weren't run in another batch **without the ones that were**: sent
  again whole, the batch would fill up at the same place. Very large pages belong
  outside a batch: ask for each in a request of its own.

#### An answer too large for any batch

An operation whose own answer is over 16 MB has run, but its entry can't hold the
answer. It says what happened instead, and takes no room from the operations after
it, which run as usual:

- **A `GET`** is a `422` `response-too-large` problem. Send it as a request of its
  own, or ask for fewer records at a time (`per_page`).
- **A write that went through** keeps its `status` and `headers`. Its `body` holds
  the record's id and a note in `meta`, in place of the record:

  ```json
  {
    "status": 201,
    "headers": { "ETag": "\"1\"" },
    "body": {
      "data": { "id": 901 },
      "meta": {
        "response_too_large": true,
        "message": "This operation went through, but its answer is over the 16 MB a batch can hold, so it is left out. Don't send the operation again as a new one: read the record in a request of its own."
      }
    }
  }
  ```

  `data` is `null` when the answer named no id. The change is saved, so don't send
  it again under a new key.
- **A refused operation** (a `422` with a very long list of `errors`) keeps its
  status, with a `response-too-large` problem in place of its own. Send it as a
  request of its own to read why.

This goes by the size of the operation's own answer, never by its place in the
batch, so a replay by `idempotency_key` gives the same entry again, marked
`Idempotent-Replayed`. The stored answer is complete: send the operation as a
request of its own with the same `Idempotency-Key` and you get all of it, without
running it twice.

#### When the batch itself fails

A `200` from `/batch` always carries one entry per operation, and each entry says
what happened to its operation. Anything else from the batch falls in two groups:

- **`401`, `422`, `429`: nothing ran.** The key, the envelope or the rate limit was
  refused before the first operation.
- **A `5xx`, a timeout or a dropped connection: you can't tell from the reply.**
  The operations ran in order and each was saved as it finished, so the ones at
  the front of the batch may be in the books and the ones at the back not. This
  should be rare (the 20-second and 16 MB limits exist so that a slow or a large
  batch still answers properly), but a server can be restarted halfway, or run out
  of memory on a single operation that needs nearly all of it.

To find out, and to finish the job, **send the same batch again with the same
`idempotency_key` on each `POST` operation**. An operation that completed is
replayed (`Idempotent-Replayed: true`, nothing runs twice) and the others run now,
except any answered `operation-not-run`: send those in a batch of their own.
One that was cut off in the middle of saving answers `409`
`idempotency-request-in-progress` for a while: wait for its `Retry-After` and send
it again, and if it keeps answering `409`, read the record
([§5.4](#54-retries-and-idempotency)). An update or a delete has no key; send it
with `if_match` and a repeat that already went through is refused with `412`
instead of being applied twice. A `POST` sent without a key can only be checked by
reading the records back.

### 2.8 Metadata

Every record takes and returns **`metadata`**: a map of your own keys and text values,
for what your integration needs to remember about the record. LineLedger stores it,
hands it back and does nothing else with it. Put the order's id on the sales receipt
you made from it:

```bash
curl -s -X POST "https://your-host/api/v1/sales-receipts" \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-10482" \
  -d '{
    "receipt_date": "2026-12-12",
    "deposit_to_account_id": 4,
    "reference": "ch_3QXk2eLkdIwHu7ix0tJ9aB1c",
    "lines": [{"description": "Ceramic mug", "quantity": "2", "unit_price_cents": 2400, "account_id": 34}],
    "metadata": {"woo_order_id": "10482", "woo_order_key": "wc_order_7Qm2x"}
  }'
```

and the shop's id for a customer on the customer. The map can be set on an update too:

```bash
curl -s -X PATCH "https://your-host/api/v1/customers/42" \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"display_name": "Acme Corp", "account_no": "WC-1042", "email": "billing@acme.com", "metadata": {"woo_customer_id": "1042"}}'
```

Four actions create a record, and take `metadata` for it: `POST /credit-memos/{id}/refund`
and `POST /invoices/{id}/refund`, which return a refund receipt,
`POST /sales-receipts/{id}/refund`, which returns a credit memo and a refund receipt and
puts the map on **both**, and `POST /sales-orders/{id}/fulfill`, which returns an invoice.
The map goes on what comes back, not on the record in the path. Send it then: a refund
receipt can't be updated afterwards.
Other actions (`post`, `void` and so on) create nothing and ignore it.

Every response that carries the record has it: a create, an update, a read, a list, an
action, a batch entry. It is always an object, `{}` when there is nothing in it.

| | Limit |
|---|---|
| Keys | At most 50. Each 1 to 40 characters: letters (A to Z, either case), digits, `_`, `-`, `.` and `:`. |
| Values | Text in quotes, at most 500 characters. Not a number, `true`, `false`, `null`, an object or a list: send `"10482"`, not `10482`. |

Anything else is a `422` `validation-failed` on `metadata`, or on `metadata.<key>` for a
bad value, and nothing is saved. Values are kept exactly as sent, spaces at either end
and empty text included, and never read as numbers or dates. The order of the keys
isn't kept.

- **Changing it.** An update that leaves `metadata` out **keeps the stored map**,
  unlike other fields, so a client that doesn't know about it can't wipe it. An update
  that sends it **replaces the whole map**: to change one key, read the record and send
  every key back. `{}` or `null` clears it. So does an empty list (`[]`), which is how
  PHP writes an empty object it has read.
- **Shared by every integration.** There is one map per record, and any key that can
  read or update the record can read or replace it. Start your keys with your app's
  name (`woo_order_id`), keep the keys you don't recognize, and if two integrations
  update the same records, send `If-Match`
  ([§2.4](#24-versions-etag-and-if-match)).
- **It's a change to the record.** A different map moves `row_version` and `updated_at`,
  so the record comes back in an `updated_since` list and sends an `updated` event.
  `If-Match` and an edit lock refuse it like any other change.
- **The same map again is no change of its own, but the `PATCH` may be.** Updating a
  customer, an account or another plain list record with what it already holds moves
  nothing. Most documents, payments and items are written again by every update: their
  `row_version` moves and an `updated` event is sent even when every value is the same.
  **If you write a marker whenever you receive an `updated` event, compare first**:
  read the record, and send nothing when the marker is already right. Otherwise your
  own write sends the next event, and the two of you never stop.
- **On a posted document it is a full update.** Sending only a new map isn't possible:
  `PATCH` takes the whole document, and a posted one is reposted even if nothing but
  `metadata` is different. So a document can't take new metadata once its period is
  closed (`422` `period-locked`), or once its money has been reconciled (`422`
  `reconciled-line`): after the month's bank reconciliation, that is every sale paid
  straight into the bank account. Neither can a record that can't be updated at all: a
  voided document, a posted transfer, stock adjustment or tax-return payment, a filed
  tax return, a completed reconciliation, a refund receipt. **Send `metadata` when you
  create the record**; don't plan on adding it later.
- **It stays with the record.** Nothing copies it: not a duplicated bill, not the
  invoice a sales order becomes, not a refund. When two contacts are merged, the one
  that is kept keeps its own map and the other's is deleted with it. Edits in the web
  app leave it alone, and organization backups include it.
- **The audit trail keeps what it sees.** Where it records edits (invoices, bills,
  payments, contacts, accounts and others, but not sales receipts or items), it records
  the old map and the new one. Deleting a contact, an account, an item, a tax code, a
  payment term, a payment method or an asset category records the map it had.
- **You can't search by it.** `?metadata[…]=` isn't a filter and is ignored. To find a
  record by your own id, put that id in a field with an exact lookup as well:
  `account_no` or `email` on customers, vendors and employees, `sku` on items
  ([§2.1](#21-listing-filtering-sorting-pagination)), or your order number as the
  document's number, which is unique and has a filter of its own
  (`GET /sales-receipts?sales_receipt_no=WC-1042`, [§2.2](#22-document-numbers)). The
  processor's transaction id goes in `reference`, where `?reference=` finds it. Or store the
  `id` LineLedger returns on your side.

**What it isn't for.** No passwords, tokens or card data: it is stored as plain text and
every key that can read the record sees it. No personal data: nobody can correct or
remove it in the web app, and what the audit trail records stays for good. And nothing
the organization's staff should know: the web app's pages, printed documents, emails,
the portals and the AI assistant don't show it (only the details of an audit trail
entry do). Use `memo` or `reference` for that.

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
| `settings` | `classes`, `locations`, `funds` | read only: the list, and nothing else |
| by name only | `webhook-endpoints` | `ping`, `rotate` |

**`receipts` and `sales-receipts` are different things.** A receipt is a customer's
payment against invoices; a sales receipt is a paid sale with no invoice at all
([Sales receipts](#sales-receipts)).

Four endpoints sit outside that shape. **`GET /api/v1/me`** tests the key a request
carries: the organization it is for and what it can do ([§1.3](#13-check-a-key)).
**`GET /api/v1/deletions`** is the feed of deleted records for sync clients
([§2.5](#25-keeping-in-sync)); it shows only the resources the key can read.
**`POST /api/v1/batch`** runs up to 50 of the requests above in one call
([§2.7](#27-batch-many-operations-in-one-request)); each operation needs the scope
of its own route. Any key may call those three.
**`GET /api/v1/webhook-endpoints/{id}/deliveries`** is a webhook endpoint's delivery
log ([§2.6](#26-webhooks)), read with `webhook-endpoints:read`.

`classes`, `locations` and `funds` have only their list: no single record, no writes, no
`row_version` or `metadata`, and no webhook events. `updated_since` works on them, but one
that is deleted is not in `GET /deletions`, so read the whole list again to notice it. An
unused one can be deleted in the web app; one that lines use can only be made inactive.

`webhook-endpoints` differs from the other resources in four ways: `PATCH` is a true
partial update (send only what changes), it is never locked for editing, so it never
answers `423`, no domain scope covers it, and a key reaches only the ones it registered
([§2.6](#26-webhooks)).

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
61–90 and over 90 days past due). With an `as_of` in the past, an aging shows what was
owed that day: an invoice or bill paid since then is still there, aged by its due date.
The general ledger keeps its running balance right
across pages, and shows a payroll line's memo as `Payroll` unless the key's creator
may open pay runs. `/invoice-lines` totals every match per currency in
`meta.totals`, not just the page.

These are the only reports in the API. The others, such as Québec's GST/HST and QST
return (FPZ-500), are in the web app only.

**Contacts share one table.** `customers`, `vendors`, and `employees` are the same
`Contact` model filtered by role flag. A contact can hold more than one role, but a
`GET /api/v1/vendors/{id}` for a contact that isn't a vendor returns `404` — each
endpoint only sees its own role.

**Tax codes need an agency.** Tax posts to the payable account of its code's tax agency.
Creating or updating an active tax code that charges sales tax, or recoverable tax on
purchases, with no `agency_id` (`GET /tax-agencies`) is a `422` on that field. A zero rate,
and purchase tax that isn't recoverable (it is part of the cost), need none. On an update,
an `agency_id` you leave out is kept; before 1.5.8 it cleared the agency. A code saved
without one by an older version can still be put on a draft, but posting an invoice or
credit memo with tax on it, or a purchase whose tax is recoverable, or editing a posted
one, is a `422` that names the code.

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
| `DELETE /{resource}/{id}?permanent=true` | Deletes, `204`. | **Deletes** it as if never entered (posted or voided): the document, its lines and its journal entries leave the books and every report; the audit log keeps the record. `204`, or `409` with a `blockers` array when something still depends on it (a payment applied, a deposit holding it, a reconciled bank line, a filed tax return, stock that has moved since, …), or `422` for a closed period. A blocker about a reconciliation, tax return, stock item or fixed asset says what kind of record it is without naming it. An optional `reason` is kept with the record. |
| `POST /{resource}/{id}/void` | `409` (nothing to reverse; delete it). | **Voids**, returns `200` and the voided document; `409` once voided. |

Tax returns are the exception to the `DELETE` rows. A filed return is a legal filing,
so `DELETE /tax-returns/{id}` never voids or deletes one: it answers `409`, with or
without `permanent=true`. Void it with `POST /tax-returns/{id}/void` first. A draft is
deleted (`204`), and so is a voided return with `permanent=true`; without it, a voided
return answers `409`. Either way the same record is kept in the audit log and on the
Voided/Deleted Transactions report, with an optional `reason`. A return with a payment
recorded against it, even a voided one, is a `409` until the payment is deleted.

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
  takes the payment's own reference, such as the processor's transaction id. To see
  whether an order is already recorded, filter by either one
  (`GET /sales-receipts?sales_receipt_no=WEB-1042`); `?search=` finds part of one.
- **`deposit_to_account_id`** is where the money landed: a bank account, or
  Undeposited Funds when it reaches the bank later as part of a batch (see
  [Card payouts](#card-payouts)). It takes the accounts the web form offers, and a
  receipt being updated may keep the one it has; anything else is a `422`.
- **Lines are invoice lines.** `unit_price_cents` may be negative for a coupon or fee
  taken off as its own line, the total can come to 0.00 but not below it
  ([An order that comes to 0.00](#an-order-that-comes-to-000)), and Subtotal and
  Discount item lines work as they do on an invoice (a Payment item is refused). A
  line also takes everything in
  [What a sales line carries](#what-a-sales-line-carries), plus `fund_id`: the line's
  income posts to that fund, and so does the cost of a tracked item on it.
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
  `PATCH`/`PUT` takes the whole receipt ([§7](#7-things-v1-does-not-do)) and reposts a
  posted one in place, `POST …/void` reverses it, and `DELETE …?permanent=true` removes it.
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
  written. They can't give back more tax than the receipt charged either (the same
  `422`), though a cent of rounding on each line is let through. Once part of a receipt has been refunded, a call with no `lines` is a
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
  defaults to "Refund of sales receipt" and the receipt's number. `metadata`
  ([§2.8](#28-metadata)) is stored on both too, so you can recognise your own refund from
  the webhook of either; the sales receipt's own map is copied to neither. `refund_date` is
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
  credit memo. So is moving the receipt to another customer (on `contact_id`), and its
  tax can't go below what was refunded (on `lines`). `DELETE …?permanent=true` is a
  `409`. To undo a refund, void its receipt (`POST /receipts/{id}/void`) and then its
  credit memo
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
- **What can't be refunded this way.** A draft or voided sales receipt (`409`), one in a
  foreign currency (`422`), because the card refund pays back in the home currency only,
  and one that came to 0.00 (`422`), because there is no money to give back. If its goods
  came back, void it: that returns them to stock.

### What a sales line carries

Besides its quantity, price, account, item and tax codes, a line on an invoice,
sales receipt, credit memo or sales order stores the fields below. Each is returned
on every read and accepted on create and update, so a document you read and send
back with its lines unchanged stays exactly as it was. An update replaces the lines, so
one you leave out of a line is cleared.

> **An invoice that came from a sales order** (`sales_order_id` is set). Each of its
> lines is tied to the order line it invoices, which is how the order knows what is
> left to invoice. The API neither returns nor accepts that tie; an update keeps it.
> Each line takes the tie of the line it replaces, the closest match first: the same
> `item_id`, `description`, `quantity` and `unit_price_cents`, then fewer of these, down
> to the same `item_id` alone (or, on a line without an item, the same place and
> account). So lines can be sent in any order. Split a line, say 10 into 6 and 4, and
> every piece is tied to the same order line, as long as the pieces come to no more than
> the line had; a piece that goes past that is taken as new and isn't tied. Two lines
> merged into one keep the tie of only one of them, so the other's quantity is on order
> again. So is a line you drop, or that now sells another item. A bill made from a
> purchase order works the same way.

| Field | On | Meaning |
|---|---|---|
| `line_discount_pct` | all four | A discount on this line: a percentage (0–100, up to 4 decimal places) of quantity × unit price, taken off before tax. On an invoice line with a markup it is taken on the marked-up amount. A line with a negative unit price takes no discount: the percentage is kept and returned, and `line_discount_cents` is 0. |
| `line_discount_cents` | all four | The amount that percentage works out to. It is returned on every read, and accepted beside `line_discount_pct` so you can send a line back as you read it; the percentage is what is used. On its own, on an invoice, sales receipt or credit memo, it is a fixed amount off the line (see below). |
| `tax_override_cents`, `secondary_tax_override_cents` | invoices, sales receipts, credit memos | The tax for the line's first and second tax code as it was charged, in place of the computed amount. See [Recording tax as it was charged](#recording-tax-as-it-was-charged). |
| `service_date` | all four | When the work or goods on the line were provided. |
| `class_id`, `location_id` | all four | The class and location the line is tracked under. `GET /classes` and `GET /locations` list them. |
| `line_markup_pct`, `line_markup_cents` | invoices | A markup added before the discount and tax: a percentage (up to 999.9999), and the amount it works out to, on the same terms as the discount. |
| `fund_id` | sales receipts | The fund the line's income, and the cost of a tracked item on it, posts to. |

`line_subtotal_cents` is already net of the discount and includes the markup, and tax
is worked out on that. An invoice also has a discount on the whole document:
`document_discount_pct`, a percentage of the lines' subtotal, with
`document_discount_cents` the amount it works out to. It comes off `total_cents`,
not `subtotal_cents`, and posts to Sales Discounts. It also lowers the tax: the discount
is shared over the lines by value, to the cent, and each line's tax is worked out on its
amount less its share. A line with no tax takes its part of the discount too, and tax sent
as `tax_override_cents` is what was charged, so it is never reduced. The line's
`line_subtotal_cents` stays the amount before the discount.

An invoice discounted before version 1.6.0 had its tax worked out on the amounts before
the discount. It is returned with `document_discount_reduces_tax: false` and keeps that
tax and total, through an update too, until its discount changes or an update sends
`document_discount_reduces_tax: true`. An update that sends `false`, or leaves it out,
changes nothing, and an invoice never moves back. A new invoice is always `true`.

An update that leaves `document_discount_pct` and `document_discount_cents` out keeps the
invoice's discount, as a percentage of the lines it sends. `document_discount_pct: null`
takes it off.

Quantity × unit price is rounded to the cent, half a cent up and away from zero when it
is negative: 2.5 × 33.33 is 83.33. Versions before 1.6.0 dropped the fraction. A document
saved then keeps its amounts when it is updated; only a line whose quantity or price it
did not have before is rounded.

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

#### Bill lines

A bill or reimbursement line takes and returns these fields under the same names, and a
line you send back as you read it keeps its amounts:

- `line_discount_pct`, with `line_discount_cents` the amount it works out to. Only a
  percentage is taken, as on the web form: an amount with no percentage is a `422`.
- `tax_override_cents` and `secondary_tax_override_cents`: the tax as the vendor's bill
  shows it, zero or more, in place of the computed amount. A non-zero amount needs its tax
  code on the same line. The line may come to 0.00, for a bill of tax alone, such as a
  customs broker's. With `business_use_percent`, it is the whole bill's tax, and the line
  books its share.
- `class_id` and `location_id`.

An update replaces the lines, so one you leave out of a line is cleared.

### Recording tax as it was charged

An online shop has already charged its customer by the time the order reaches
LineLedger. Worked out again from net prices, the tax can land a cent away from what
the shop charged, and a price that includes tax may have no exact net price to send.
Invoices, sales receipts and credit memos therefore take the shop's own figures, in
three fields. Sales orders don't. A bill takes the tax as the vendor charged it, but no
prices that include tax: see [Bill lines](#bill-lines).

- **`prices_include_tax`** on the document, default `false`. Each `unit_price_cents`
  is the price the customer paid, tax included. A line's amount (quantity × price,
  plus its markup, less its discount) is its `line_total_cents`, exactly. The tax is
  taken out of it: the net is the amount ÷ (1 + the line's tax rates), rounded half up
  to the cent, the tax is the rest, and two tax codes share it in proportion to their
  rates: the second code's share is rounded to the cent, half up, and the first takes
  what is left. (So where two equal rates split an odd number of cents, the extra cent
  is the second's: 11.11 at 5% + 5% is 10.10 + 0.50 + 0.51.) To hold each tax to the
  shop's own figure, state it. Subtotal and Discount item lines work on
  the gross amounts, and so does an invoice's `document_discount_pct`: the tax is taken
  out of what is left, and `document_discount_cents` is the part of the discount that
  isn't tax (10% off 113.00 with 13% tax in it: subtotal 100.00, discount 10.00, tax
  11.70, total 101.70). It is negative when the tax falls by more than the whole discount,
  as it can where a large line without tax has a negative price. What is stored
  and posted is what it always was: `line_subtotal_cents` is the net, and
  `line_tax_cents` and `secondary_tax_cents` the tax. Reports and tax returns read
  those, so they need nothing new. `amount_cents` is the gross amount, and the printed
  document and the customer portal say "Prices include tax."
- **`tax_override_cents`** and **`secondary_tax_override_cents`** on a line: the tax
  for `tax_code_id` and for `secondary_tax_code_id`, to the cent, in place of the
  computed amount. Where prices include tax, the net is then the line's amount less
  the taxes. A stated tax needs its tax code on the same line, and that tax code needs
  a tax agency, because the agency's payable account is where the tax is posted. It
  takes the line's sign: zero or more on a line with a positive amount, zero or less
  on a negative one (a Discount item line, a negative price, a credit memo's negative
  quantity), and zero on a line that comes to nothing. Where prices include tax, the
  two together can't be more than the line's amount. Anything else is a `422` on that
  field. Zero is always allowed, so a connector can send the shop's tax for every line:
  against a tax code it means the shop charged none, and on a line with no tax code it
  is taken as nothing stated and reads back `null`.
- **`line_discount_cents`** with no `line_discount_pct`: a coupon, as an amount off
  the line ([above](#what-a-sales-line-carries)). Where prices include tax it includes
  tax, like the price it comes off.

All three come back on every read, so a document you read and send back stays as it
was. On an update, a `prices_include_tax` you leave out keeps the document's setting,
so a client written before the field existed can't flip a document and change every
amount on it. A line's stated tax is a line field like any other: leave it out of an
update and that line's tax is worked out from the rate again. In the web app, changing
a line's quantity, price, discount or tax code has that line's tax worked out again;
editing anything else keeps it, and so does ticking or clearing **Amounts include
tax**, since what the shop charged is the same either way.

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

`POST /api/v1/cheques` and `PATCH /api/v1/cheques/{id}` accept an optional `payee_address` object —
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

A cheque line also takes `class_id` and `location_id`, the class and location it is tracked
under, and returns both (since 1.6.4).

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
- **A stock adjustment line takes `class_id` and `location_id`**, and returns both (since
  1.6.5). Both sides of its journal entry carry them. A posted adjustment can't be edited, so
  send them when you create it.
- **A bill whose stock has been sold can still be edited, up to a point (since 1.6.0).**
  While its items, quantities and costs stay the same, anything else can change: the
  memo, the dates, other lines. Changing what it brought in, or voiding it, is refused
  with `422 insufficient-stock` once the stock is needed elsewhere: under FIFO when any of
  it has been sold, under weighted average when less than that is left on hand. The same
  goes for voiding a stock adjustment. Void the sales that used it first.
- **A bill or sale from before its item was tracked stays out of stock (since 1.6.0).** An
  edit doesn't start moving stock for a line's item that was on the document already.
- **An item with stock on hand keeps its type and its inventory account (since 1.6.0).**
  `PUT /items/{id}` with another `type`, `track_inventory: false` or another
  `inventory_asset_account_id` is a `422 validation-failed` until its stock is zero.
  Documents posted before a change keep the old account; when one is voided or edited, the
  value of the units that come back is moved to the new account on the document's own
  entry. Such a document can be voided, not deleted. `cogs_account_id` can always change.
  An update that leaves the two accounts out keeps them, and so does one that stops
  tracking the item. Both are required when you send `track_inventory: true`.
- **A record open in the web app is off-limits.** While a member is editing an
  invoice, contact, account, … in LineLedger, writes to that record through the API
  return `423` with a `Retry-After` header. Reads and creates are never affected.

Posting is atomic with creation: if the post fails (locked period, unbalanced
entry, nothing on the document), the document the request just created is rolled back too.
Nothing partial persists.

### Payroll entries

A pay run, a payroll cheque and a payroll remittance each post a journal entry, and so
does voiding one. As in the web app, only people who can open pay runs see into them, so
a key made by anyone else gets them **withheld**. `GET /journal-entries` still lists each
one, and the totals are the real ones, so the debits and credits you add up across
entries match the ledger:

| Field | On a withheld entry |
|---|---|
| `id`, `entry_no`, `entry_date`, `is_posted`, `status`, `posted_at`, `voided_at` | As usual. |
| `total_debits_cents`, `total_credits_cents` | As usual. |
| `memo` | `"Payroll"`, in the server's language. |
| `lines` | `[]` |
| `reversed_by_entry_id`, `reverses_entry_id` | `null` |
| `metadata` | `{}`, whatever it holds. |

The lines are left out altogether, not just their names: a pay run has a wage line and a
net-pay line for each employee, so the amounts alone are what people were paid.
`search` finds a withheld entry by its `entry_no` only. Reading one by id answers `403`,
and so do `PATCH`, `DELETE`, `post` and `void` on it:

```json
{
  "type": "https://ledger.example.com/docs/api/problems/insufficient-permission",
  "title": "Insufficient permission",
  "status": 403,
  "detail": "This is a payroll entry, and the person who created this API key can't open pay runs in the organization.",
  "message": "This is a payroll entry, and the person who created this API key can't open pay runs in the organization."
}
```

An entry with no `lines` and totals above zero is a withheld one. Account balances added
up from `lines` therefore miss payroll for such a key: read `balance_cents` from
`GET /accounts` instead, or use a key made by someone who can open pay runs.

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

An app can skip the copying: see the
[connect link](#14-connect-link-a-key-without-copy-and-paste).

### 5.2 Create a customer

```bash
curl -X POST https://your-host/api/v1/customers \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "display_name": "Acme Corp",
    "account_no": "WC-1042",
    "email": "billing@acme.com",
    "invoice_emails_enabled": true,
    "reminder_emails_enabled": true
  }'
```

**`account_no` is your own reference for the customer** (up to 100 characters): its
ID in your shop or CRM. LineLedger stores it, returns it, shows it on the customer
form and in the customer list's optional Account no. column, and finds the customer
by it: `GET /customers?account_no=WC-1042` for the exact number, `search` for part
of one.

```bash
curl -s "https://your-host/api/v1/customers?account_no=WC-1042" -H "Authorization: Bearer $KEY"
```

- **It isn't unique.** Nothing stops two customers from having the same number, so
  check that the filter returned exactly one.
- **A contact who is both a customer and a vendor has one account number.** On the
  vendor side the same field is your account number with that supplier, and it
  prefills the memo on a payment to them. Setting it through `/customers` changes
  what `/vendors` returns for that contact, and the other way round. The number of
  a customer who isn't a vendor is never put on a payment.
- **Send it back on every update.** An update replaces the contact, so leaving
  `account_no` out clears it, like any other field.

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
update, and returns it. Leave it out of an update and it stays; `null` clears it.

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

**So does a refund of a foreign-currency credit memo.** `POST /credit-memos/{id}/refund`
takes `amount_cents` in the credit memo's currency and the same optional `fx_rate`, for
`refund_date`. The credit comes off the receivable at the rate the credit memo was
booked at, the bank posts at the refund's rate, and the difference posts to Exchange
Gain or Loss. Pay it from a bank account in the credit memo's currency or in the home
currency: Undeposited Funds is a `422`, because a deposit only takes home-currency
receipts. With no `fx_rate` and no rate on file it is a `422` on `fx_rate`. A refund
can't be edited, so to correct its rate void it (`POST /receipts/{id}/void`) and refund
the credit memo again. Refunding a foreign-currency *payment*
(`POST /invoices/{id}/refund`) isn't supported yet and is a `422`.

**So does a foreign-currency document.** Invoices, bills and credit memos to a
customer or vendor in a foreign currency, and cheques and deposits on a foreign bank
account, take the same optional `fx_rate`, saved on that document alone. Without it
the document takes the rate on file for its date the first time it posts, as before.
Left out of an update, the saved rate is kept, even when the date changes; sent, it
replaces the rate and a posted document is reposted at it. A cheque or deposit moved
to a bank account in another currency drops the old rate. While posted payments are
applied to an invoice or bill, they clear it at its rate, so a different `fx_rate` is
a `422` (remove the invoice or bill from those payments first; the same rate again is
accepted). So is a different rate on a credit memo that a posted refund has paid back in
part or in full, until the refund is voided. On a home-currency document `fx_rate` is a
`422`. These resources report `currency_code`, `fx_rate` and the home value:
`home_total_cents` on invoices, bills and credit memos, `home_amount_cents` on cheques
and deposits.

**A document stays in the currency it was created in**, that of its customer or vendor.
A new `contact_id` on an invoice, bill, credit memo, receipt or bill payment, posted or
draft, must therefore be somebody who uses the same currency, or it is a `422` on
`contact_id`: record it again for the other one instead. An invoice or bill can't move
at all while payments recorded separately are applied to it (`422`, with their numbers).
Take it off those payments first; the payments an invoice's own Payment lines recorded
move with it.

On an invoice or bill you may send `currency_code`, the currency your amounts are in, as
a check: it is a `422` when the customer or vendor uses another one, or on an update when
the document is in another one. Nothing is converted. Left out, the amounts are taken to
be in that currency. A receipt or bill payment is in the currency of its customer or
vendor too, and applying it to an invoice or bill in another is a `422`: void that
document and enter it again for a contact who uses its currency.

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
  body; the order of object keys doesn't matter, and `metadata` counts exactly as
  sent, spaces included) gets the stored response back:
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
  is ideal. Anything else is a `422` `validation-failed` on `Idempotency-Key`. Upper
  and lower case count: `Order-1` and `order-1` are two keys.
- **Only `POST` takes it.** `PATCH`, `PUT` and `DELETE` ignore the header; send the
  full payload again (an update with the same payload is harmless), and see
  [§4](#4-document-lifecycle) for deletes.
- **In a batch, the key goes on the operation.** `POST /batch` refuses the header
  (`422`); each operation carries its own as `idempotency_key`
  ([§2.7](#27-batch-many-operations-in-one-request)).

**If the server fails after your write was saved** (the process dies between
saving the document and storing its response), LineLedger knows the write
committed and never runs the request again: the key keeps answering `409`
until it expires. Read the record — filter by your document number or reference,
below — to see what was saved before sending it again under a new key.

**Without a key**, a retry may create a duplicate. The fallback still works: supply
the document number yourself (`invoice_no`, `bill_no`, `deposit_no`, … —
[§2.2](#22-document-numbers)) and filter the list by it before retrying
([§2.1](#21-listing-filtering-sorting-pagination)). `0` means it isn't there:

```bash
curl -s "https://your-host/api/v1/invoices?invoice_no=WEB-1042" \
  -H "Authorization: Bearer $KEY" | jq '.meta.total'
```

If you leave the number to the server, filter by your own `reference` on a receipt,
sales receipt, bill payment or tax return payment, or by `vendor_reference` on a
bill. A record with neither, such as a sales order, has only `memo`: put your
reference there and `search` for it, then compare the whole memo, because `search`
also matches part of a longer one.

Numbers are unique per organization (`cheque_no` is not), so a retry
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

### 5.6 Syncing an online store (beta)

> **The WooCommerce integration is in beta.** The beta is using the requests below together
> to send a store's sales to LineLedger. It isn't the REST API as a whole, or anything you
> already use in the web app. LineLedger doesn't ship a WooCommerce plug-in: these are the
> parts for someone writing one. They were checked against WooCommerce's documentation and
> source, but not yet against a live store, and details may still change. Connect a test
> organization first, and check the books for the first days of real sales. Tell us how it
> goes in [discussion #287](https://github.com/lineledger/lineledger/discussions/287).

This walkthrough is for someone who writes a shop plug-in and has never kept books. It
takes an order from checkout to the bank statement. WooCommerce is the example; a
Shopify app or your own store makes the same calls, and only the shop's field names
differ.

The requests run in order, each using ids from the answers before it. They were run
against a sample Canadian organization and the answers are the ones it gave.
[`jq`](https://jqlang.org) cuts them down to the fields that matter here.

1. [Connect the shop](#connect-the-shop)
2. [Map the shop to the books](#map-the-shop-to-the-books), once
3. [Customers](#customers)
4. [A paid order](#a-paid-order) is a sales receipt
5. [An order that isn't paid yet](#an-order-that-isnt-paid-yet) is an invoice, then a payment
6. [A refund](#a-refund), of a whole order or a part
7. [The card payout](#the-card-payout) is a deposit
8. [Order history](#order-history) goes through `/batch`
9. [Staying in step](#staying-in-step) afterwards
10. [When something goes wrong](#when-something-goes-wrong)

Seven words you will meet:

- **Post**: put a document in the books. Creating one posts it, unless you send
  `"post": false` ([§4.1](#41-drafts)).
- **Sales receipt**: a sale that was paid on the spot.
- **Invoice**: a sale the customer still owes.
- **Credit memo**: takes back a sale, or a part of one.
- **Income account**: where a sale is counted, such as "Sales". Every line names one.
- **Undeposited Funds**: an account for money the card processor has taken and not yet
  paid out to the bank.
- **Tax code**: one sales tax at one rate, and the government it is owed to.

#### Connect the shop

On your settings screen, ask for the address of the LineLedger site. Beside it put a
**Connect** button that opens the
[connect link](#14-connect-link-a-key-without-copy-and-paste), and a field for pasting a
key made by hand ([§5.1](#51-mint-a-key)). You need both: where the connect link is turned
off, LineLedger says so on its own page and the browser never comes back to you. Ask for
what the sync uses and nothing more:

```text
sales:write,deposits:write,accounts:read,tax-codes:read,payment-methods:read,webhook-endpoints:write
```

- `sales:write` covers customers, sales receipts, invoices and payments.
- **It also lets the key refund**, which posts a credit memo and pays money out of an
  account, a bank account included. Asking for less doesn't avoid that:
  `sales-receipts:write` alone can refund. So guard the key like a password, and call
  LineLedger from your server only: in the browser, anyone could read it.
- `webhook-endpoints:write` has to be there by name, because no other scope includes it.
- Add `items:read` if you match products to LineLedger items.

The `redirect_uri` can be your own screen in the WordPress admin,
`https://shop.example/wp-admin/admin.php?page=lineledger`: the `code` and `state` are added
to the query it already has.

Then make `GET /me` your **Test connection** button:

```bash
curl -s https://your-host/api/v1/me -H "Authorization: Bearer $KEY" | jq '.data.organization'
```

The answer, when the key works (a `401` means it doesn't):

```json
{
  "name": "Demo Company Inc.",
  "slug": "demo",
  "country": "CA",
  "region": "ON",
  "currency_code": "CAD",
  "timezone": "America/New_York",
  "fiscal_year_start_month": 1,
  "lock_date": "2026-11-30"
}
```

Show the name, so people see which organization they connected. Keep three of the rest:

- **`timezone`** decides which day a sale falls on.
- **`currency_code`** is the home currency. An order in another one can only be recorded
  if the organization has turned that currency on ([Sales receipts](#sales-receipts)).
  Receive it straight into a bank account, because a deposit can't take it out of
  Undeposited Funds. The refund call below refuses it too.
- **`lock_date`**: the books are closed up to and including this day. A sale dated on or
  before it is refused. The date moves, so read it again before a big import.

The same answer has `access`, what the key may do with each resource
([§1.3](#13-check-a-key)). Check `create` on `sales-receipts`, `customers` and
`deposits` now and say what is missing, before the first order fails. Refunds need `update`
on `sales-receipts`, and `create` on `credit-memos` and `receipts`. If `create` is `false` on
`webhook-endpoints`, do without webhooks and rely on the daily check
([Staying in step](#staying-in-step)).

#### Map the shop to the books

Somebody who knows the books makes these choices once, on your settings screen. Fill
the lists from LineLedger and save the `id`s: names and codes can change, ids don't.

```bash
# Where a sale is counted
curl -s "https://your-host/api/v1/accounts?type=income&is_active=true&per_page=100" \
  -H "Authorization: Bearer $KEY" | jq -c '.data[] | {id, code, name}'

# Where the money lands
curl -s "https://your-host/api/v1/accounts?subtype=bank,undeposited_funds&is_active=true&per_page=100" \
  -H "Authorization: Bearer $KEY" | jq -c '.data[] | {id, code, name, subtype}'

# Taxes
curl -s "https://your-host/api/v1/tax-codes?is_active=true&per_page=100" \
  -H "Authorization: Bearer $KEY" | jq -c '.data[] | {id, code, name}'

# Payment methods
curl -s "https://your-host/api/v1/payment-methods?is_active=true&per_page=100" \
  -H "Authorization: Bearer $KEY" | jq -c '.data[] | {id, name}'
```

```text
{"id":34,"code":"4000","name":"Sales"}
{"id":35,"code":"4100","name":"Services"}
{"id":36,"code":"4900","name":"Other Income"}

{"id":1,"code":"1000","name":"Chequing","subtype":"bank"}
{"id":2,"code":"1010","name":"Savings","subtype":"bank"}
{"id":4,"code":"1200","name":"Undeposited Funds","subtype":"undeposited_funds"}

{"id":5,"code":"EX","name":"Exempt"}
{"id":1,"code":"GST","name":"GST (5%)"}
{"id":6,"code":"HST-NB","name":"HST New Brunswick (15%)"}
{"id":7,"code":"HST-NL","name":"HST Newfoundland and Labrador (15%)"}
{"id":3,"code":"HST-NS","name":"HST Nova Scotia (14%)"}
{"id":2,"code":"HST-ON","name":"HST Ontario (13%)"}
{"id":8,"code":"HST-PE","name":"HST Prince Edward Island (15%)"}
{"id":11,"code":"PST-BC","name":"PST British Columbia (7%)"}
{"id":4,"code":"ZR","name":"Zero-rated (0%)"}

{"id":1,"name":"Cash"}
{"id":2,"name":"Cheque"}
{"id":6,"name":"Credit card"}
{"id":3,"name":"E-transfer"}
{"id":4,"name":"EFT"}
{"id":5,"name":"Wire"}
```

- **Income accounts:** one for products, one for shipping, one for fees. They can be the
  same one. If each product can have its own, offer this list on the product screen too.
- **Each payment gateway** (the order's `payment_method`; the shop lists its gateways at
  `GET /wp-json/wc/v3/payment_gateways`) gets two answers: a payment method, and where
  the money lands. A card processor pays out later, many sales at once: choose
  Undeposited Funds. Money that arrives by itself, like a bank transfer (`bacs`), goes
  to the bank account.
- **Each of the shop's tax rates** (`GET /wp-json/wc/v3/taxes`) gets a tax code. Match
  the tax, not just the percentage: two places can charge the same rate and be owed
  separately. If there is no tax code for a rate, ask for one to be added (Settings →
  Lists → Tax codes) and don't pick a near one. It needs a tax agency, or LineLedger
  refuses the amounts you send for it. Leave out codes whose `applies_to` is
  `purchase_only`.
- **A line has room for two tax codes**, which is enough for GST and PST or GST and QST.
  If the shop charges three rates on one line, map two that are owed to the same agency
  to one tax code and send their sum.

- **Gift cards**, if the shop takes them, need an account for what is still owed on the cards:
  a liability, not income. List them with `?type=liability`. If there is none, ask for one to
  be added (Accounting → Chart of accounts). Account 99 is Gift cards below.
- **An order with nothing left to pay** has no gateway: its `payment_method` is empty. Choose
  an account for that too. No money goes into it, so Undeposited Funds is fine.

#### Customers

A guest order (`customer_id` is `0`) needs no customer. Leave `contact_id` out of the
sale and skip this step.

For anyone else, use the LineLedger id you stored the last time. If you have none, look
for your own number, then for the email address:

```bash
curl -s "https://your-host/api/v1/customers?account_no=WC-25" \
  -H "Authorization: Bearer $KEY" | jq -c '[.data[].id]'

curl -s "https://your-host/api/v1/customers?email=maya.chen%40example.com" \
  -H "Authorization: Bearer $KEY" | jq -c '[.data[].id]'
```

Both answer `[]`, so this one is new:

```bash
curl -s -X POST https://your-host/api/v1/customers \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: customer-25-1" \
  -d '{
    "display_name": "Maya Chen",
    "first_name": "Maya",
    "last_name": "Chen",
    "email": "maya.chen@example.com",
    "phone": "604-555-0142",
    "account_no": "WC-25",
    "billing_address": {
      "line1": "1200 Granville Street",
      "city": "Vancouver",
      "region": "BC",
      "postal_code": "V6Z 1M4",
      "country": "CA"
    },
    "metadata": {"woo_customer_id": "25"}
  }' | jq -c '.data | {id, account_no, row_version}'
```

```text
{"id":18,"account_no":"WC-25","row_version":2}
```

Store `id` and `row_version` with the shop's customer. A version doesn't always start at
1, so keep the one you are given.

- **`account_no` is where your own id goes.** People see it on the customer and can
  search for it. Put a prefix in front, so two shops can't both be customer 25.
- **`metadata` is for your program** ([§2.8](#28-metadata)): your own keys, each with a text
  value (`"25"`, not `25`). It comes back on every read and people don't see it. You can't
  look a record up by it, so whatever you search for goes in `account_no` too.
- **Nothing stops two customers from having the same number or email.** Look first, and
  create customers from one queue, or two orders placed at once make two customers. If a
  search finds more than one, ask; don't guess.
- **Percent-encode the email** in the query: a `+` in it arrives as a space otherwise.
- **An update replaces the whole customer.** Read it, change what changed, send all of it
  back. `If-Match` refuses the write if somebody edited the customer in between
  ([§2.4](#24-versions-etag-and-if-match)):

```bash
curl -s https://your-host/api/v1/customers/18 \
  -H "Authorization: Bearer $KEY" | jq '.data | .phone = "604-555-0199"' > customer.json

curl -s -X PATCH https://your-host/api/v1/customers/18 \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H 'If-Match: "2"' \
  -d @customer.json | jq -c '.data | {id, phone, account_no, row_version}'
```

```text
{"id":18,"phone":"604-555-0199","account_no":"WC-25","row_version":3}
```

#### A paid order

Record an order once it has been paid, which is when its `date_paid_gmt` is set. Until
then no money has come in, whatever its status says.

Here is order 1042, as `GET /wp-json/wc/v3/orders/1042` or an `order.updated` webhook
gives it, with only the fields you need. Two mugs at 24.00 with a 10% coupon, 12.00 for
shipping, 5.00 for gift wrapping, plus 5% GST (the shop's rate 3) and 7% PST (rate 4):

```json
{
  "id": 1042,
  "number": "1042",
  "currency": "CAD",
  "prices_include_tax": false,
  "customer_id": 25,
  "payment_method": "stripe",
  "transaction_id": "ch_3QXk2eLkdIwHu7ix0tJ9aB1c",
  "date_paid_gmt": "2026-12-13T02:14:09",
  "total": "67.42",
  "line_items": [
    {
      "name": "Ceramic mug",
      "quantity": 2,
      "subtotal": "48.00",
      "subtotal_tax": "5.76",
      "total": "43.20",
      "total_tax": "5.18",
      "taxes": [{ "id": 3, "total": "2.16" }, { "id": 4, "total": "3.02" }]
    }
  ],
  "shipping_lines": [
    {
      "method_title": "Flat rate",
      "total": "12.00",
      "total_tax": "1.44",
      "taxes": [{ "id": 3, "total": "0.60" }, { "id": 4, "total": "0.84" }]
    }
  ],
  "fee_lines": [
    {
      "name": "Gift wrapping",
      "total": "5.00",
      "total_tax": "0.60",
      "taxes": [{ "id": 3, "total": "0.25" }, { "id": 4, "total": "0.35" }]
    }
  ],
  "coupon_lines": [{ "code": "MUGS10", "discount": "4.80" }]
}
```

It becomes one [sales receipt](#sales-receipts):

```bash
curl -s -X POST https://your-host/api/v1/sales-receipts \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1042-1" \
  -d '{
    "sales_receipt_no": "WC-1042",
    "contact_id": 18,
    "receipt_date": "2026-12-12",
    "deposit_to_account_id": 4,
    "payment_method_id": 6,
    "reference": "ch_3QXk2eLkdIwHu7ix0tJ9aB1c",
    "currency_code": "CAD",
    "memo": "WooCommerce order 1042",
    "metadata": {"woo_order_id": "1042"},
    "prices_include_tax": false,
    "lines": [
      {"description":"Ceramic mug","quantity":"2","unit_price_cents":2400,"line_discount_cents":480,"account_id":34,"tax_code_id":1,"tax_override_cents":216,"secondary_tax_code_id":11,"secondary_tax_override_cents":302},
      {"description":"Flat rate","quantity":"1","unit_price_cents":1200,"line_discount_cents":0,"account_id":36,"tax_code_id":1,"tax_override_cents":60,"secondary_tax_code_id":11,"secondary_tax_override_cents":84},
      {"description":"Gift wrapping","quantity":"1","unit_price_cents":500,"line_discount_cents":0,"account_id":34,"tax_code_id":1,"tax_override_cents":25,"secondary_tax_code_id":11,"secondary_tax_override_cents":35}
    ]
  }' | jq -c '.data | {id, sales_receipt_no, status, subtotal_cents, tax_cents, total_cents, row_version}'
```

```text
{"id":1,"sales_receipt_no":"WC-1042","status":"posted","subtotal_cents":6020,"tax_cents":722,"total_cents":6742,"row_version":4}
```

`total_cents` is 6742 and the customer paid 67.42. **Compare the two every time.** If they
differ, something was mapped wrong.

**Field by field**, the WooCommerce order on the left:

- `number` → `sales_receipt_no`, with a prefix. LineLedger refuses a number it already
  has, so an order can't be recorded twice.
- `customer_id` → `contact_id`, through the customer you stored. `0` → leave it out.
- `date_paid_gmt` → `receipt_date`, as a date in the organization's `timezone`. Order
  1042 was paid at 02:14 GMT on the 13th, when it was still the 12th in New York.
- `payment_method` → `deposit_to_account_id` and `payment_method_id`, from your mapping.
- `transaction_id` → `reference`, which is how you match a payout later.
- `currency` → `currency_code`. The answer says `null` when it is the home currency.
- `id` → `metadata`, for your program, and `memo`, for people. It isn't always the same as
  `number`. Send `metadata` now: once the sale's month has been closed or reconciled, it
  can't be added.
- `prices_include_tax` → `prices_include_tax` ([below](#when-the-shops-prices-include-tax)).
- `line_items[]`, `shipping_lines[]` and `fee_lines[]` → one line each, in `lines`:
  - `name`, or `method_title` for shipping → `description`
  - `quantity` → `quantity`, as a string; `"1"` for shipping and fees
  - `subtotal` ÷ `quantity` → `unit_price_cents`
  - `subtotal` − `total`, what the coupons took off → `line_discount_cents`
  - `taxes[].id` → `tax_code_id` and `secondary_tax_code_id`, from your mapping
  - `taxes[].total` → `tax_override_cents` and `secondary_tax_override_cents`. Leave
    `taxes[].subtotal` alone: it is the tax before coupons, and empty for shipping and fees.
  - `sku` → `item_id`, if you match products to items (`GET /items?sku=…`). Do it when
    LineLedger counts the stock; a sale then takes it off the shelf, and is refused with
    `insufficient-stock` when there isn't enough.
- `coupon_lines[]` → nothing. The lines' `total` already has the coupons taken off.
- `gift_cards[]`, if the shop uses the Gift Cards extension → a negative line
  ([below](#an-order-that-comes-to-000)).
- `total` → nothing. Compare it with the `total_cents` you get back.

**The amounts.** On a line they never include tax: not a product's `subtotal` and `total`,
not the `total` of shipping or a fee, and not in a shop whose prices include tax either. The
tax is beside them, in `total_tax` and, rate by rate, in `taxes`. Only the order's own
`total` includes it. WooCommerce sends decimal strings and LineLedger takes whole cents.
Round, don't cut: in PHP `"19.99" * 100` is a hair under 1999, and `(int)` makes it 1998.

Send the shop's own tax, not just the tax codes. Tax worked out a second time can land a
cent away from what the customer paid
([Recording tax as it was charged](#recording-tax-as-it-was-charged)).

This function does all of it. `$order` is the order as above, and `$map` is what was
chosen in [Map the shop to the books](#map-the-shop-to-the-books):

```php
function lineledgerCents(string $amount): int
{
    return (int) round((float) $amount * 100);
}

function lineledgerSalesReceipt(array $order, array $map): array
{
    $inclusive = $order['prices_include_tax'];
    $lines = [];
    $total = 0;

    foreach (['line_items', 'shipping_lines', 'fee_lines'] as $kind) {
        foreach ($order[$kind] as $item) {
            // What was charged for the line, and the same before coupons.
            $charged = lineledgerCents($item['total']) + ($inclusive ? lineledgerCents($item['total_tax']) : 0);
            $before = isset($item['subtotal'])
                ? lineledgerCents($item['subtotal']) + ($inclusive ? lineledgerCents($item['subtotal_tax']) : 0)
                : $charged;

            // 10.00 for three is 3.3333 each. Round the price up, and let the
            // discount take the extra cents off again along with the coupon.
            $quantity = $item['quantity'] ?? 1;
            $price = (int) ceil($before / $quantity);

            $line = [
                'description' => $item['name'] ?? $item['method_title'],
                'quantity' => (string) $quantity,
                'unit_price_cents' => $price,
                'line_discount_cents' => $price * $quantity - $charged,
                'account_id' => $map['accounts'][$kind],
            ];

            // The shop's tax per tax code. Two rates can share a code.
            $taxes = [];
            foreach ($item['taxes'] as $tax) {
                $code = $map['tax_codes'][$tax['id']]
                    ?? throw new RuntimeException("Tax rate {$tax['id']} has no tax code.");
                $taxes[$code] = ($taxes[$code] ?? 0) + lineledgerCents($tax['total']);
            }

            foreach (array_keys($taxes) as $i => $code) {
                $prefix = ['', 'secondary_'][$i] ?? throw new RuntimeException('A line has room for two tax codes.');
                $line["{$prefix}tax_code_id"] = $code;
                $line["{$prefix}tax_override_cents"] = $taxes[$code];
            }

            $lines[] = $line;
            $total += $charged + ($inclusive ? 0 : array_sum($taxes));
        }
    }

    // A gift card pays after tax, so it comes off as a line of its own, with no tax code.
    foreach ($order['gift_cards'] ?? [] as $card) {
        $used = lineledgerCents((string) $card['amount']);
        $lines[] = ['description' => 'Gift card', 'quantity' => '1', 'unit_price_cents' => -$used, 'account_id' => $map['accounts']['gift_cards']];
        $total -= $used;
    }

    // The shop may round the order as a whole: settle a stray cent or two on a
    // line of its own. More than that is a mistake, not rounding.
    $difference = lineledgerCents($order['total']) - $total;
    if (abs($difference) > count($lines)) {
        throw new RuntimeException("The lines of order {$order['number']} are {$difference} cents away from its total.");
    }
    if ($difference !== 0) {
        $lines[] = ['description' => 'Rounding', 'quantity' => '1', 'unit_price_cents' => $difference, 'account_id' => $map['accounts']['line_items']];
    }

    $paid = new DateTimeImmutable($order['date_paid_gmt'], new DateTimeZone('UTC'));

    return [
        'sales_receipt_no' => 'WC-'.$order['number'],
        'contact_id' => $order['customer_id'] === 0 ? null : $map['contacts'][$order['customer_id']],
        'receipt_date' => $paid->setTimezone(new DateTimeZone($map['timezone']))->format('Y-m-d'),
        'deposit_to_account_id' => $map['gateways'][$order['payment_method']]['deposit_to_account_id'],
        'payment_method_id' => $map['gateways'][$order['payment_method']]['payment_method_id'],
        'reference' => $order['transaction_id'],
        'currency_code' => $order['currency'],
        'memo' => 'WooCommerce order '.$order['id'],
        'metadata' => ['woo_order_id' => (string) $order['id']],
        'prices_include_tax' => $inclusive,
        'lines' => $lines,
    ];
}

$map = [
    'timezone' => 'America/New_York',                      // GET /me
    'accounts' => ['line_items' => 34, 'shipping_lines' => 36, 'fee_lines' => 34, 'gift_cards' => 99],
    'gateways' => [
        'stripe' => ['deposit_to_account_id' => 4, 'payment_method_id' => 6],
        '' => ['deposit_to_account_id' => 4, 'payment_method_id' => null],  // nothing left to pay
    ],
    'tax_codes' => [3 => 1, 4 => 11, 5 => 2],              // the shop's rate id => tax_code_id
    'contacts' => [25 => 18],                              // the shop's customer id => contact_id
    'guests' => 19,                                        // for refunds, see "A refund"
];
```

##### When the shop's prices include tax

Some shops show prices with the tax already in them, and the order says
`prices_include_tax: true`. WooCommerce still sends the amounts without tax. Three
coasters at 4.99 with 13% HST inside arrive as `total: "13.25"` and `total_tax: "1.72"`,
and 13.25 doesn't divide by three. So add the tax back, send the price people saw, and
say that it includes tax. The function above does that. This one is a guest's order, so there
is no `contact_id`:

```bash
curl -s -X POST https://your-host/api/v1/sales-receipts \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1044-1" \
  -d '{
    "sales_receipt_no": "WC-1044",
    "receipt_date": "2026-12-13",
    "deposit_to_account_id": 4,
    "payment_method_id": 6,
    "reference": "ch_3QXm81LkdIwHu7ix1aB2cD3e",
    "memo": "WooCommerce order 1044",
    "metadata": {"woo_order_id": "1044"},
    "prices_include_tax": true,
    "lines": [
      {"description":"Cork coaster","quantity":"3","unit_price_cents":499,"account_id":34,"tax_code_id":2,"tax_override_cents":172}
    ]
  }' | jq -c '.data | {id, sales_receipt_no, subtotal_cents, tax_cents, total_cents}'
```

```text
{"id":2,"sales_receipt_no":"WC-1044","subtotal_cents":1325,"tax_cents":172,"total_cents":1497}
```

##### An order that comes to 0.00

Send it like any other. Nobody paid anything, but goods left the shop, and the books should
show it. WooCommerce sets `date_paid_gmt` on these orders too and leaves `payment_method`
empty. The function above handles all three kinds.

**Paid entirely by a coupon.** The line keeps its price, and the discount is all of it.
Order 1045 is two mugs with a 100% coupon:

```bash
curl -s -X POST https://your-host/api/v1/sales-receipts \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1045-1" \
  -d '{
    "sales_receipt_no": "WC-1045",
    "contact_id": 18,
    "receipt_date": "2026-12-14",
    "deposit_to_account_id": 4,
    "payment_method_id": null,
    "reference": "",
    "currency_code": "CAD",
    "memo": "WooCommerce order 1045",
    "metadata": {"woo_order_id": "1045"},
    "prices_include_tax": false,
    "lines": [
      {"description":"Ceramic mug","quantity":"2","unit_price_cents":2400,"line_discount_cents":4800,"account_id":34,"tax_code_id":1,"tax_override_cents":0,"secondary_tax_code_id":11,"secondary_tax_override_cents":0}
    ]
  }' | jq -c '.data | {sales_receipt_no, status, subtotal_cents, tax_cents, total_cents}'
```

```text
{"sales_receipt_no":"WC-1045","status":"posted","subtotal_cents":0,"tax_cents":0,"total_cents":0}
```

**A free sample** is the same with a price of 0: `"unit_price_cents": 0`, and no discount.

For either one, put the product's `item_id` on the line if LineLedger counts its stock.
Posting then takes the goods off the shelf and records what they cost in the item's cost of
goods sold account, as for any other sale. Without it the sale is on file, and nothing
moves.

**Paid with a gift card.** This order isn't free. The shop made a sale and owes the tax on
it; the card only paid for it. With WooCommerce's Gift Cards extension the order's `total` is
what was still to pay after the card, and the card is in `gift_cards`:

```json
{
  "id": 1046,
  "number": "1046",
  "currency": "CAD",
  "prices_include_tax": false,
  "customer_id": 25,
  "payment_method": "",
  "transaction_id": "",
  "date_paid_gmt": "2026-12-14T18:20:41",
  "total": "0.00",
  "line_items": [
    {
      "name": "Ceramic mug",
      "quantity": 2,
      "subtotal": "48.00",
      "subtotal_tax": "5.76",
      "total": "48.00",
      "total_tax": "5.76",
      "taxes": [{ "id": 3, "total": "2.40" }, { "id": 4, "total": "3.36" }]
    }
  ],
  "shipping_lines": [],
  "fee_lines": [],
  "gift_cards": [{ "id": 20, "code": "7LCJ-JXXC-8ZWZ-SVET", "amount": 53.76 }]
}
```

Send the sale in full, and the card as a negative line on the gift card account, with no
tax code. That account goes down by what the customer used up:

```bash
curl -s -X POST https://your-host/api/v1/sales-receipts \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1046-1" \
  -d '{
    "sales_receipt_no": "WC-1046",
    "contact_id": 18,
    "receipt_date": "2026-12-14",
    "deposit_to_account_id": 4,
    "payment_method_id": null,
    "reference": "",
    "currency_code": "CAD",
    "memo": "WooCommerce order 1046",
    "metadata": {"woo_order_id": "1046"},
    "prices_include_tax": false,
    "lines": [
      {"description":"Ceramic mug","quantity":"2","unit_price_cents":2400,"line_discount_cents":0,"account_id":34,"tax_code_id":1,"tax_override_cents":240,"secondary_tax_code_id":11,"secondary_tax_override_cents":336},
      {"description":"Gift card","quantity":"1","unit_price_cents":-5376,"account_id":99}
    ]
  }' | jq -c '.data | {sales_receipt_no, status, subtotal_cents, tax_cents, total_cents}'
```

```text
{"sales_receipt_no":"WC-1046","status":"posted","subtotal_cents":-576,"tax_cents":576,"total_cents":0}
```

- **A card that pays for part of an order** works the same way. The total is then what the
  customer paid by other means, and matches the payout.
- **When the shop sells a gift card**, put that product's line on the gift card account
  instead of the sales account. It isn't income until somebody spends the card. Without this
  step the account goes below zero as cards are used.
- **Don't send the card's code.** Anyone who has it can spend it.
- **Other gift card extensions** keep the card somewhere else on the order, or count it as a
  coupon before tax. Make a test order and look before you map one.

**Or treat the card as money the customer already paid you.** This fits when the customer who
bought the card is the one who uses it. Record the sale of the card as a payment with no
`applications` (`POST /receipts`): it stays on the customer's account as credit. Send the
order as an invoice for the full 53.76, with no gift card line, and then apply the credit to
it: send the payment again with the invoice in `applications`
([§5.3](#53-invoice--payment-end-to-end)). The invoice is then `paid`.

**Taking one back.** There is no money to refund, so LineLedger refuses a refund of a 0.00
sale. If the order is cancelled, void the sale (`POST /sales-receipts/{id}/void`): the goods
go back to stock, and the gift card account owes the amount again.

##### Sending it again

Send orders from a job queue, not from the checkout page. Several can go at once:
LineLedger takes an organization's writes one at a time, and the others wait. Make the
`Idempotency-Key` when you queue the order. Then a lost answer is harmless
([§5.4](#54-retries-and-idempotency)):

- **Keep the key** while you retry the same body, after a timeout, a `429` or a `5xx`. If
  the first try did go through, you get its answer back with `Idempotent-Replayed: true`
  and nothing is recorded twice.
- **Make a new key** once you have dealt with a refusal. For 24 hours the old key repeats
  the old answer, and with a changed body it is a `422` `idempotency-key-reused`.
- **After 24 hours** the order number still protects you. A second try is refused:

```json
{
  "type": "https://ledger.example.com/docs/api/problems/validation-failed",
  "title": "Validation failed",
  "status": 422,
  "detail": "The sales receipt no has already been taken.",
  "message": "The sales receipt no has already been taken.",
  "errors": {
    "sales_receipt_no": ["The sales receipt no has already been taken."]
  }
}
```

Then ask for the one that is there. The filter matches the whole number, so `WC-1042`
doesn't find `WC-10421`:

```bash
curl -s "https://your-host/api/v1/sales-receipts?sales_receipt_no=WC-1042" \
  -H "Authorization: Bearer $KEY" | jq -c '.data[] | {id, status, total_cents, row_version}'
```

```text
{"id":1,"status":"posted","total_cents":6742,"row_version":4}
```

Look at `status` too. A `void` sale keeps its number, so somebody has cancelled this one in
LineLedger, and sending the order again won't bring it back.

#### An order that isn't paid yet

Most unpaid orders are just waiting: leave them alone until `date_paid_gmt` is set. Use an
invoice only when the goods go out first and the customer owes you for them, such as a
wholesale buyer with 30 days to pay. An invoice always needs a customer. Its lines are
built exactly like a sales receipt's:

```bash
curl -s -X POST https://your-host/api/v1/invoices \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1043-1" \
  -d '{
    "invoice_no": "WC-1043",
    "contact_id": 18,
    "invoice_date": "2026-12-10",
    "due_date": "2027-01-09",
    "memo": "WooCommerce order 1043",
    "metadata": {"woo_order_id": "1043"},
    "lines": [
      {"description":"Serving bowl","quantity":"4","unit_price_cents":3000,"account_id":34,"tax_code_id":1,"tax_override_cents":600,"secondary_tax_code_id":11,"secondary_tax_override_cents":840}
    ]
  }' | jq -c '.data | {id, invoice_no, status, total_cents, balance_cents}'
```

```text
{"id":5,"invoice_no":"WC-1043","status":"posted","total_cents":13440,"balance_cents":13440}
```

When the money comes, record a payment against it. That is a `/receipts` record, not a
sales receipt, which would count the sale a second time:

```bash
curl -s -X POST https://your-host/api/v1/receipts \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1043-payment-1" \
  -d '{
    "contact_id": 18,
    "receipt_date": "2026-12-17",
    "deposit_to_account_id": 1,
    "payment_method_id": 4,
    "reference": "WooCommerce order 1043",
    "amount_cents": 13440,
    "applications": [{"invoice_id": 5, "amount_cents": 13440}]
  }' | jq -c '.data | {id, receipt_no, status, unapplied_cents}'

curl -s https://your-host/api/v1/invoices/5 \
  -H "Authorization: Bearer $KEY" | jq -c '.data | {status, balance_cents}'
```

```text
{"id":2,"receipt_no":"REC-000002","status":"posted","unapplied_cents":0}

{"status":"paid","balance_cents":0}
```

More on both in [§5.3](#53-invoice--payment-end-to-end).

#### A refund

WooCommerce tells your plug-in about a refund with its `woocommerce_order_refunded` action,
and `GET /wp-json/wc/v3/orders/1042/refunds` says what went back. Here one of the two mugs
on order 1042 arrived chipped:

```json
{
  "id": 1051,
  "date_created_gmt": "2026-12-14T16:40:22",
  "amount": "24.19",
  "refunded_payment": true,
  "line_items": [
    {
      "name": "Ceramic mug",
      "quantity": -1,
      "subtotal": "-21.60",
      "subtotal_tax": "-2.59",
      "total": "-21.60",
      "total_tax": "-2.59",
      "taxes": [{ "id": 3, "total": "-1.08" }, { "id": 4, "total": "-1.51" }]
    }
  ],
  "shipping_lines": [],
  "fee_lines": []
}
```

Refund the order's sales receipt. The lines are built like a sale's, without the minus
signs. The coupon is already out of them:

```bash
curl -s -X POST https://your-host/api/v1/sales-receipts/1/refund \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: refund-1051-1" \
  -d '{
    "refund_date": "2026-12-14",
    "reference": "WooCommerce refund 1051",
    "metadata": {"woo_order_id": "1042", "woo_refund_id": "1051"},
    "lines": [
      {"description":"Ceramic mug","quantity":"1","unit_price_cents":2160,"line_discount_cents":0,"account_id":34,"tax_code_id":1,"tax_override_cents":108,"secondary_tax_code_id":11,"secondary_tax_override_cents":151}
    ]
  }' | jq -c '.data | (.credit_memo | {id, credit_memo_no, total_cents, metadata}), (.receipt | {id, receipt_no, amount_cents, metadata})'
```

```text
{"id":2,"credit_memo_no":"CM-000002","total_cents":2419,"metadata":{"woo_order_id":"1042","woo_refund_id":"1051"}}
{"id":3,"receipt_no":"REC-000003","amount_cents":-2419,"metadata":{"woo_order_id":"1042","woo_refund_id":"1051"}}
```

One call made two documents: a **credit memo**, which takes back the income and the tax, and
a **refund receipt**, which pays the 24.19 back. The money leaves the account the sale was
received into, here Undeposited Funds. Your `metadata` is on both. Store both `id`s: you need
the receipt's for [the card payout](#the-card-payout).

**The whole order at once:** leave `lines` out, and LineLedger gives back exactly what it
recorded. Do that when the refund's `amount` is the order's `total` and no gift card paid for
part of it. Don't send an empty list, which is refused.

**A guest's order** needs one thing more. A credit memo is always somebody's, so make one
customer for all guests, once, and keep its `id` with your other choices:

```bash
curl -s -X POST https://your-host/api/v1/customers \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: guests-1" \
  -d '{"display_name": "Online store guests"}' | jq -c '.data | {id, display_name}'
```

```text
{"id":19,"display_name":"Online store guests"}
```

The guest who bought the coasters, order 1044, sends all three back:

```bash
curl -s -X POST https://your-host/api/v1/sales-receipts/2/refund \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: refund-1052-1" \
  -d '{
    "refund_date": "2026-12-14",
    "contact_id": 19,
    "reference": "WooCommerce refund 1052",
    "metadata": {"woo_order_id": "1044", "woo_refund_id": "1052"}
  }' | jq -c '.data | (.credit_memo | {id, credit_memo_no, total_cents}), (.receipt | {id, receipt_no, amount_cents})'
```

```text
{"id":3,"credit_memo_no":"CM-000003","total_cents":1497}
{"id":4,"receipt_no":"REC-000004","amount_cents":-1497}
```

This function writes the body for either kind. `$order` is the order, `$refund` one entry of its
refunds, and `$map` the same as before:

```php
function lineledgerRefund(array $order, array $refund, array $map): array
{
    $made = new DateTimeImmutable($refund['date_created_gmt'], new DateTimeZone('UTC'));
    $body = [
        'refund_date' => $made->setTimezone(new DateTimeZone($map['timezone']))->format('Y-m-d'),
        'reference' => 'WooCommerce refund '.$refund['id'],
        'metadata' => ['woo_order_id' => (string) $order['id'], 'woo_refund_id' => (string) $refund['id']],
    ];

    if ($order['customer_id'] === 0) {
        $body['contact_id'] = $map['guests'];
    }

    // The whole order at once: no lines, so LineLedger gives back what it recorded.
    // Not when a gift card paid part of it: that would give back the card's part too.
    if (empty($order['gift_cards']) && lineledgerCents($refund['amount']) === lineledgerCents($order['total'])) {
        return $body;
    }

    $kinds = ['line_items' => [], 'shipping_lines' => [], 'fee_lines' => []];
    $lines = array_intersect_key($refund, $kinds);

    if (array_filter($lines) === []) {
        throw new RuntimeException("Refund {$refund['id']} is an amount with no lines. Ask what it was for.");
    }

    // Turn the signs around. A refund of part of a price can have a quantity of 0.
    array_walk_recursive($lines, function (&$value, $key) {
        if ($key === 'quantity') {
            $value = abs((int) $value) ?: 1;
        } elseif (in_array($key, ['subtotal', 'subtotal_tax', 'total', 'total_tax'], true)) {
            $value = (string) (-1 * (float) $value);
        }
    });

    $body['lines'] = lineledgerSalesReceipt([...$order, 'gift_cards' => [], ...$kinds, ...$lines, 'total' => $refund['amount']], $map)['lines'];

    return $body;
}
```

- **An amount with no lines.** In WooCommerce someone can type in an amount and pick no
  products. Then nobody can tell how much of it was tax, or what it was for. Ask a person,
  unless it is the whole order and no gift card paid for part of it.
- **Where the money came from.** Left alone, it leaves the account the sale was received
  into. If the shop paid it back some other way, such as cash for a card sale, name the
  account in `deposit_to_account_id`. `refunded_payment: false` is the hint: the gateway
  didn't send it.
- **A gift card gets its money back separately.** WooCommerce refunds the card and the
  payment in two steps, and only the second is a refund here. Left without `lines`, a refund
  takes back the whole sale and puts what the card paid back on the gift card account, so the
  function never sends it that way for an order with a gift card: it sends the lines, or stops
  when they don't come to the amount. When the shop gave back both in full, leave `lines` out
  yourself.
- **Never more than was paid.** LineLedger adds up what each sale has given back
  (`refunded_cents`) and refuses more than is left with a `422` on `lines`.
- **Sending it again** works [as for an order](#sending-it-again) for 24 hours. After that no
  number protects a refund the way it does an order, so look first:
  `GET /receipts?reference=WooCommerce%20refund%201051`.
- **An order you recorded as an invoice** has no sales receipt to refund. Create a credit
  memo with the same lines (`POST /credit-memos`), then pay it back with
  `POST /credit-memos/{id}/refund`.
- **Refund a sale through this call only.** A credit memo somebody enters by hand isn't
  counted against the sale, so it could be refunded a second time. The **Refund** button
  in LineLedger is counted, but it gives back a whole sale only. A part goes through your
  plug-in.
- **After a refund** the sale can't be voided, or changed to less than was given back.
- **Stock doesn't come back** by itself, even if the shop restocked it. If LineLedger counts
  that item, record a stock adjustment.

More in [Refunding a sales receipt](#refunding-a-sales-receipt).

#### The card payout

The bank statement won't show 67.42. It shows one amount for many orders, less the
processor's fee and any refunds. Record that payout as one deposit: the sales receipts in
it, the refund receipts, and the fee as a negative line on an expense account
(`?type=expense` lists them; 39 is Bank Charges here). That moves the money from Undeposited
Funds to the bank.

Which charges and refunds, what date and what fee come from the processor's payout report.
They aren't on the WooCommerce order. You sent each charge's `transaction_id` as
`reference`, so ask for its sale by that. The report names the charge a refund belongs to,
and the sale lists its refunds:

```bash
curl -s "https://your-host/api/v1/sales-receipts?reference=ch_3QXk2eLkdIwHu7ix0tJ9aB1c" \
  -H "Authorization: Bearer $KEY" \
  | jq -c '.data[] | {id, sales_receipt_no, status, total_cents, deposit_id, refunds}'
```

```text
{"id":1,"sales_receipt_no":"WC-1042","status":"posted","total_cents":6742,"deposit_id":null,"refunds":[{"credit_memo_id":2,"credit_memo_no":"CM-000002","total_cents":2419,"receipt_id":3}]}
```

Nothing makes a `reference` unique, so expect exactly one `posted` sale with no `deposit_id`
yet, and ask a person if you get anything else. (A refund can be in a later payout than its
sale. Then the sale has a `deposit_id` already, and only the refund goes on this one.) Then
record the deposit. A refund's line names its `receipt_id` as `customer_receipt_id`:

```bash
curl -s -X POST https://your-host/api/v1/deposits \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: payout-po_1Qb8-1" \
  -d '{
    "bank_account_id": 1,
    "deposit_date": "2026-12-15",
    "memo": "Card payout po_1Qb8",
    "lines": [
      {"sales_receipt_id": 1},
      {"sales_receipt_id": 2},
      {"customer_receipt_id": 3},
      {"customer_receipt_id": 4},
      {"account_id": 39, "amount_cents": -299, "description": "Card processing fees"}
    ]
  }' | jq -c '.data | {id, deposit_no, status, amount_cents}'
```

```text
{"id":1,"deposit_no":"DEP-000001","status":"posted","amount_cents":4024}
```

67.42 + 14.97 − 24.19 − 14.97 − 2.99 = 40.24, the amount on the bank statement. The refunds
take their minus sign from the receipts.

- **If you can't read payouts**, stop here. The bookkeeper can tick the same sales
  receipts and refunds on the Deposits screen when the money arrives.
- **From then on the money has moved**: while a deposit holds a sales receipt, voiding it
  or changing its total is a `422` ([Card payouts](#card-payouts)).

#### Order history

**Ask for a start date first.** If the shop's past sales are already in the books, even as
one total a month, importing those orders counts them twice, and the API can't tell you so.
Leave out orders dated on or before `lock_date` as well.

`POST /batch` takes up to 50 requests at a time
([§2.7](#27-batch-many-operations-in-one-request)). Create the customers in the first
batches, because one request can't use an id that another in the same batch made. Then send
the sales:

```bash
curl -s -X POST https://your-host/api/v1/batch \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"operations": [
        {"method": "POST", "path": "/sales-receipts", "idempotency_key": "history-1038-1",
         "body": {"sales_receipt_no": "WC-1038", "receipt_date": "2026-12-03", "deposit_to_account_id": 4,
                  "payment_method_id": 6, "reference": "ch_3QVb20LkdIwHu7ix0aQ1wE2r", "memo": "WooCommerce order 1038",
                  "metadata": {"woo_order_id": "1038"},
                  "lines": [{"description": "Ceramic mug", "quantity": "1", "unit_price_cents": 2400,
                             "account_id": 34, "tax_code_id": 2, "tax_override_cents": 312}]}},
        {"method": "POST", "path": "/sales-receipts", "idempotency_key": "history-1044-1",
         "body": {"sales_receipt_no": "WC-1044", "receipt_date": "2026-12-13", "deposit_to_account_id": 4,
                  "payment_method_id": 6, "reference": "ch_3QXm81LkdIwHu7ix1aB2cD3e", "memo": "WooCommerce order 1044",
                  "metadata": {"woo_order_id": "1044"},
                  "prices_include_tax": true,
                  "lines": [{"description": "Cork coaster", "quantity": "3", "unit_price_cents": 499,
                             "account_id": 34, "tax_code_id": 2, "tax_override_cents": 172}]}}
      ]}' | jq -c '.data[] | {status, id: .body.data.id, detail: .body.detail}'
```

```text
{"status":201,"id":3,"detail":null}
{"status":422,"id":null,"detail":"The sales receipt no has already been taken."}
```

The batch itself answered `200`. Order 1038 went in. Order 1044 was there from the live
sync, so it was refused and counted once, which is what you want. **Read every entry.**

- **Speed:** 50 operations a batch and 600 a minute, so 6,000 orders take ten minutes at
  best. Orders from the live sync can go in at the same time.
- **Size:** a batch is at most 512 KB of JSON, or it is refused whole. Fifty orders of
  five lines each are about 40 KB.
- **`503` `operation-not-run`** means the batch had run for 20 seconds, or its answers had
  reached 16 MB, before it got to that one. Send those again in another batch, without the
  ones that ran.
- **Only write in a batch.** A long list read in one can be too large for it, and is a `422`
  `response-too-large`.
- **Refunds of old orders** go in a batch after the one with their sales, because each
  needs the sale's `id` in its path.
- **If the connection drops**, send the same batch again with the same keys. What was
  recorded is replayed, and the rest runs.
- **Old payouts** can be recorded the same way, or left to the bookkeeper. Until somebody
  does, the imported card sales sit in Undeposited Funds.

#### Staying in step

People work in LineLedger too: they correct an address, void a sale, record a payment.
Register a webhook to hear about it ([§2.6](#26-webhooks)):

```bash
curl -s -X POST https://your-host/api/v1/webhook-endpoints \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: webhook-1" \
  -d '{
    "url": "https://shop.example/wc-api/lineledger",
    "description": "Maple Street Shop",
    "events": ["customers.*", "sales-receipts.*", "invoices.*"]
  }' | jq -c '.data | {id, url, events, status}'
```

```text
{"id":1,"url":"https://shop.example/wc-api/lineledger","events":["customers.*","sales-receipts.*","invoices.*"],"status":"active"}
```

The full answer also has `secret`, this once. Store it: it
[proves an event is real](#verifying-the-signature), and an event that fails the check must
be thrown away. Answer `204` within 10 seconds and do the work afterwards. An event only
names a record. Read the record to see what changed.

**The endpoint belongs to the key that registered it**, and to no other key, not even one
the same person made. When the shop gets a new key, register it again with that one and
have the old key revoked, which pauses the old endpoint. Register it again too if your key
gets a `404` for it: somebody has deleted it, or taken it over in LineLedger
([§2.6](#26-webhooks)). What was still waiting to be sent is dropped then, and the daily
check below finds it.

If the `404` says `Webhooks are turned off on this installation.`, whoever runs the server
has turned them off. The daily check does the same work without them, only later.

**Skip your own echoes.** Whatever you write comes back as an event, and if you copy it to
the shop, which tells you it changed, the two systems never stop. Keep the last
`row_version` you saw of every record, from each answer and each read:

```php
$event = json_decode($payload, true);                       // after checking the signature
$record = $event['data'];
$seen = $versions[$record['resource']][$record['id']] ?? 0; // the last row_version you stored

if (str_ends_with($event['type'], '.deleted')) {
    // Gone. Check this first: a delete carries the version you already have.
    // GET the record; a 404 confirms it.
} elseif ($record['row_version'] <= $seen) {
    // Your own write, a repeat, or something older than what you have. Ignore it.
} else {
    // Somebody changed it. GET $record['url'], compare the fields you copy, store row_version.
}
```

Two echoes get past that check, so always compare the fields before you write anything:

- The event can arrive before you have stored the answer to your own request.
- A deposit changes every sales receipt on it (each gets a `deposit_id`), and a refund
  changes its sale. You are sent an event for each, with a version the answer to your own
  request didn't mention.

**Then check once a day anyway.** Webhooks are prompt, but not guaranteed. Ask for what
changed and what was deleted since your last run
([§2.5](#25-keeping-in-sync)), with the newest `updated_at` you stored:

```bash
curl -s "https://your-host/api/v1/customers?updated_since=2026-12-18T00:00:00Z&per_page=100" \
  -H "Authorization: Bearer $KEY" \
  | jq -c '(.data[] | {id, display_name, is_active, row_version}), {next_cursor: .meta.next_cursor}'

curl -s "https://your-host/api/v1/deletions?since=2026-12-18T00:00:00Z" \
  -H "Authorization: Bearer $KEY" | jq -c '.data[] | {resource, id, document_number}'
```

```text
{"id":18,"display_name":"Maya Chen","is_active":true,"row_version":3}
{"id":19,"display_name":"Online store guests","is_active":true,"row_version":1}
{"next_cursor":null}

{"resource":"sales-receipts","id":3,"document_number":"WC-1038"}
```

Both customers are at the versions we stored, so nobody else has touched them and there is
nothing to do. Order 1038 has been deleted in LineLedger since we recorded it. Do the same
for `sales-receipts` and `invoices`. A voided sale isn't deleted: it stays in its list with
`status: "void"`.

**When a paid order changes in the shop**, read its sales receipt, change it and send all
of it back with `PATCH`, as for a customer. An order recorded by mistake is voided with
`POST /sales-receipts/{id}/void`. An order that was refunded isn't a mistake: record the
[refund](#a-refund) and leave the sale as it is.

#### When something goes wrong

Every error has a `type` that ends in a stable name ([§6](#6-error-reference)). Go by that,
and show `detail` to a person. An order dated in a closed period, for instance:

```json
{
  "type": "https://ledger.example.com/docs/api/problems/period-locked",
  "title": "Period locked",
  "status": 422,
  "detail": "The accounting period for this date is locked; posting is blocked.",
  "message": "The accounting period for this date is locked; posting is blocked."
}
```

**Try again by yourself, with the same key:**

- **No answer, or a `500`.** You can't know whether it was recorded. The key makes sure it
  is recorded once.
- **`503`.** Another write got in the way, or somebody saved the record while your change
  waited its turn. Nothing was recorded. Wait `Retry-After` seconds and send the same again.
- **`429` `rate-limited`.** More than 60 requests in a minute. Wait `Retry-After` seconds.
- **`423` `record-being-edited`.** Somebody has the record open in LineLedger. Wait
  `Retry-After` seconds, try a few times, then leave it for later. You only meet it when you
  change or void something; creating is never refused this way.
- **`409` `idempotency-request-in-progress`.** Your first try is still running. Wait
  `Retry-After` seconds. If it keeps answering this, the sale may be in the books already:
  ask for it by number ([Sending it again](#sending-it-again)) before you send it with a new
  key.

**Read the record again first:**

- **`412` `precondition-failed`.** It changed after you read it, or while your request waited
  its turn. Read it, make your change again, send it with the new version.

**Stop and tell a person.** The same request will fail the same way:

- **`422` `period-locked`.** The sale is dated in a period that has been closed. Don't move
  the date to get it in; ask whoever keeps the books.
- **`422` `validation-failed`.** `errors` names the field. If it is `sales_receipt_no`, the
  order is already there ([Sending it again](#sending-it-again)).
- **`422`, anything else.** A rule of the books, explained in `detail`.
- **`403`.** The key may not do this: `insufficient-scope` is the key's scopes,
  `insufficient-permission` the role of the person who made it.
- **`401`.** The key was revoked or has expired. Stop the queue and show the Connect button
  again.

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
| `400` | `connect-code-invalid` | `POST /connect/token` only: the code can't be swapped for a key ([§1.4](#14-connect-link-a-key-without-copy-and-paste)). |
| `401` | `unauthenticated` | Missing, unknown, revoked or expired API key. |
| `403` | `insufficient-scope` | The key is valid but lacks the required scope. |
| `403` | `insufficient-permission` | The key's creator may not do this in the organization, which includes opening a [payroll entry](#payroll-entries) without access to pay runs. |
| `403` | `organization-read-only` | The organization is read-only; its keys can only read. |
| `404` | `connect-link-disabled` | `POST /connect/token` only: the connect link is turned off on this installation ([§1.4](#14-connect-link-a-key-without-copy-and-paste)). |
| `404` | `not-found` | No such record **in this organization** (also returned for a wrong-role contact). |
| `405` | `method-not-allowed` | The path doesn't take this method. |
| `409` | `already-posted` | The document is already posted. |
| `409` | `already-voided` | The document is already voided. |
| `409` | `invalid-state` | The document's state doesn't allow this (voiding a draft, editing a filed return, an edit to a posted document that can't repost, …). |
| `409` | `deletion-blocked` | Something still depends on the record; the body may list `blockers`. |
| `422` | `validation-failed` | Fields missing or invalid; see `errors`. |
| `422` | `period-locked` | The date is on or before the organization's closing date. |
| `422` | `tax-period-filed` | A filed tax return covers the date, and the record uses that agency's tax codes or (a journal entry) has a line on its tax payable account. An edit that takes the tax off is refused too. |
| `422` | `unbalanced-entry` | Debits and credits differ. |
| `422` | `zero-total` | Nothing on the document, or a total it can't be posted with: below zero, or zero on anything but an invoice or a sales receipt. |
| `422` | `posting-rejected` | Another posting rule, named in `detail`. |
| `422` | `posting-failed` | Posting failed for an internal reason; `detail` is generic. |
| `422` | `insufficient-stock` | Not enough of a tracked item on hand: for a sale, or to change or void a bill or stock adjustment whose stock has been sold since. |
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
| `429` | `rate-limited` | Rate limit exceeded, or a batch with more operations than the key has left for the minute. Wait `Retry-After` seconds. |
| `503` | `operation-not-run` | Only inside a batch's reply: the batch ran out of time, or its answers reached 16 MB, before starting this operation. Nothing was changed; send it again in another batch, without the operations that ran. |
| `422` | `response-too-large` | Only inside a batch's reply: this operation's own answer is over 16 MB, so it was left out. Send it as a request of its own. An operation that was refused keeps its own status here instead of `422`. |
| `503` | `http-error` | Another write wanted the same records at the same moment, or changed the record in the URL while this one waited its turn ([§2.4](#24-versions-etag-and-if-match)), so this one was stopped. Nothing is wrong with the request and nothing was saved. Wait `Retry-After` seconds and send the same request again, with the same `Idempotency-Key`: a `503` is never kept under it. |
| `500` | `internal-error` | Unexpected server error. `detail` is deliberately generic. |

Another status not listed here (a `413` from a proxy-sized body, say) comes as
`http-error` too.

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
- A list parameter that can't be used: an array where one value is expected, a `from` or
  `to` that isn't a date, a `page` too large for any list, or a `cursor` that no list
  returned ([§2.1](#21-listing-filtering-sorting-pagination)).
- A list longer than its limit (`maxItems` in the spec: 1,000 `lines` or
  `applications`). `errors` then names the list and nothing inside it.
- A foreign key from a **different organization** (`contact_id`, `account_id`,
  `tax_code_id`, `terms_id`, `item_id`, `payment_method_id`,
  `deposit_to_account_id`). Every `*_id` is validated against the calling key's
  organization — an id from another organization is a validation error, not a 404.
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
- `applications.*.invoice_id` doesn't belong to the same `contact_id`, is in another
  currency than the payment, or is in `draft` / `void` / `paid`.
- Sum of `applications[].amount_cents` exceeds `amount_cents`.
- Invoice or sales receipt lines that come to less than zero, tax included (`lines`:
  `"The invoice total can't be below zero. Use a credit memo for a net credit."` or
  `"The sales receipt total can't be below zero."`). Exactly 0.00 is fine.
- An invoice or sales receipt that comes to 0.00 with a line that has an `item_id` and no
  `unit_price_cents`, when the item's default price is 0 (`lines.N.unit_price_cents`). Send
  `0` to give it away.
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

- **No all-or-nothing batches.** `POST /batch` sends many requests in one call
  ([§2.7](#27-batch-many-operations-in-one-request)), but each operation succeeds
  or fails by itself: nothing is rolled back across them, and one operation can't
  use the result of another.
- **No record contents in webhooks, and no guarantee.** An event says which record
  changed, never what it now holds: read the record with your key
  ([§2.6](#26-webhooks)). Events aren't replayed, and one can be lost outright, so
  what an endpoint missed you catch up on with `updated_since` and
  `GET /deletions` ([§2.5](#25-keeping-in-sync)).
- **No searching by `metadata`.** It's returned with the record, not indexed: look
  records up by a field that has a filter ([§2.8](#28-metadata)).
- **No cross-organization access.** One key, one organization, always. To integrate with
  several organizations, mint a key per organization.
- **No key rotation over the API.** Keys are created, given an optional expiry,
  rotated and revoked in the web app (Settings → Security → API keys). An expired
  or revoked key gets `401`.
- **No way to override a web edit.** An API key can't take over a record someone is
  editing in the web app, and it can't see who is editing — only the Owner, or a member
  whose role can take over edits, can, in the web app. Retry after the `423`'s `Retry-After`.
- **No true partial updates** (webhook endpoints aside). `PATCH` and `PUT` are the
  same operation: send the document's full payload. Required fields stay required on update, and for line
  documents `lines` is **required and replaces the entire set** — the existing lines
  are deleted and rebuilt from what you send. Read the record first, modify, send it
  back whole.
- **What an update does with a field you leave out.** On invoices, sales receipts, credit
  memos, sales orders and bills, an optional field outside `lines` keeps its value, and
  `null` clears it (since 1.6.0; before, leaving it out cleared it). So does what somebody
  typed in the web app and the API has no field for, such as an invoice's customer message
  or tracking number. A `due_date` you leave out stays too, unless the update changes the
  document's date or its terms: then it is worked out from them again, as it is when you
  send `null`. Inside `lines`, and on every other record, send everything you read: a field
  you leave out can be cleared.

---

## 8. Reference: foreign-key tables per organization

When validating `*_id` fields you'll see referenced in payloads:

| Field | Table | Where it comes from |
|---|---|---|
| `account_id`, `default_income_account_id`, `default_expense_account_id`, `deposit_to_account_id` | `accounts` | Chart of Accounts. Seeded per organization at creation. Manageable under **Accounts**, or via `/api/v1/accounts`. To read the ids off the web UI, enable **Columns → Account ID (API)** on the Accounts page; the MCP `chart-of-accounts-tool` reports the same id as `API id`. |
| `tax_code_id`, `default_tax_code_id`, `default_secondary_tax_code_id` | `tax_codes` | Seeded per organization. **Settings → Lists → Tax codes**, or `/api/v1/tax-codes`. The MCP `tax-codes-tool` reports the id as `API id`. One that charges sales tax, or recoverable tax on purchases, needs its own `agency_id` (`/api/v1/tax-agencies`) before a document with that tax can be posted. |
| `terms_id`, `default_terms_id` | `payment_terms` | **Settings → Lists → Payment terms**, or `/api/v1/payment-terms`. |
| `item_id` | `items` | **Settings → Lists → Items**, or `/api/v1/items`. The MCP `items-catalog-tool` reports the id as `API id`. |
| `payment_method_id` | `payment_methods` | **Settings → Lists → Payment methods**, or `/api/v1/payment-methods`. The MCP `payment-methods-tool` reports the id as `API id`. |
| `contact_id` | `contacts` | `/api/v1/customers`, `/vendors`, `/employees`, or the web UI. The MCP `contacts-directory-tool` reports the id as `API id`. |
| `sales_rep_id` | `contacts` | `/api/v1/employees`, or the **Employees** page in the web UI — edit an employee and read **Contact ID (API)**. Only a contact with `is_employee` qualifies; a customer id here is a validation error. |
| `sales_receipt_id`, `customer_receipt_id` (deposit lines) | `sales_receipts`, `customer_receipts` | `/api/v1/sales-receipts` and `/api/v1/receipts`. |
| `class_id`, `location_id`, `fund_id` | `classifications`, `locations`, `funds` | `/api/v1/classes`, `/api/v1/locations` and `/api/v1/funds`, or **Settings → Lists** in the web UI. |

All of these are scoped per organization; an ID is only valid for the
organization that owns the API key making the call.

To find an id without paging through a whole list, filter it
([§2.1](#21-listing-filtering-sorting-pagination)): `GET /accounts?type=income`,
`GET /accounts?subtype=bank`, `GET /items?sku=WID-1`,
`GET /customers?email=billing@acme.com`. And once you have a contact's id,
`contact_id` narrows that contact's invoices, receipts, sales receipts, credit memos,
sales orders, bills or bill payments.
