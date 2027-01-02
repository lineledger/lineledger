# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **A desktop app, in alpha testing. Use it at your own risk.** LineLedger for one person on
  their own computer, with no server and the books in a file on disk. It signs in with an
  email address and a password only, asks again each time it opens, and resets a lost
  password with a recovery code. When a new version changes the database, it copies the
  books first and changes nothing if it can't. A splash screen says what it is doing while
  it starts. For Macs with Apple silicon, and for Windows, where it is signed by Local
  Foundry, Inc. To install it, see "Desktop app (alpha)" in the README. Servers are
  unaffected: the Docker image leaves it out, and it adds no migration there. (#511)
- **A fiscal year list on the Dashboard and the document lists.** The Dashboard now opens on
  the current fiscal year: on its first day, Recent transactions and Cash flow start clean
  instead of showing last year's activity. Choose an earlier year to see its balances as of
  its last day, its net income and its twelve months of cash flow, or All years for what the
  Dashboard showed before. Invoices, sales receipts, estimates, sales orders, credit memos,
  receipts, bills, bill payments, vendor credits, purchase orders, expenses, cheques,
  deposits, transfers, reimbursements and donations have the same list. They show all years
  until someone chooses one, so an unpaid invoice from last year stays in view. The choice
  lasts until the person signs out or a new fiscal year begins. It only changes what is
  shown: no record is closed, moved or archived, and reports are unaffected.

### Fixed

- **The Cheques page's page links after a search.** They led to an error, because they pointed
  at the address the page uses for its updates.
- **The API keeps the class and location on stock adjustment lines.** It ignored them: a tag
  sent was dropped with no error, so reports by class or location left the adjustment out.
  Both are now taken, returned and posted, and an id that isn't the organization's is a
  `422`. Adjustments already posted without them are not changed. (#569)

## [1.6.4] - 2027-01-01

**Highlights.** Bank transactions can have a class and your own description, be saved as
drafts to finish later, and be categorized to equity accounts. The API lists classes, locations
and funds, and no longer drops them from journal entry and cheque lines. Bills can be paid
from accounts set to pay expenses, such as a Shareholder Loan. Two libraries are updated for
security advisories. One migration, no new `app:upgrade` step and no new settings. See
`UPGRADING.md`.

### Added

- **Classes, drafts and your own descriptions in the bank feed**, on the statement import and
  in For Review (#554):
  - Choose a class for a bank transaction before it is posted, for each part of a split, or
    for several at once with Categorize. It shows when the organization uses classes.
  - Save draft keeps a transaction with its category, contact, tax, class and description, to
    finish later. A draft is in no report or balance until it is accepted, an import leaves it
    in For Review, and Confirm all suggestions skips it.
  - Change the description that is posted. The bank's own is kept beside it.
  - The date and amount stay the bank's, so the entry agrees with the statement; Split
    divides an amount.
- **The API lists classes, locations and funds**: `GET /classes`, `/locations` and `/funds`.
  Lines have long taken their ids, but the only way to learn one was to copy it out of the
  web app. Read only. A key with `settings:read` has them. (#548)

### Security

- **Two libraries updated for advisories** published from 2026-12-29 to 2026-12-31, all rated
  medium. Lock file only.
  - `openspout/openspout` 5.21.0 (from 5.16.2): three. A crafted spreadsheet, such as one
    uploaded as a bank statement, could use up the server's memory or processing time
    (GHSA-pq3h-25qj-3r5g, GHSA-7g7f-p94m-g5hm, GHSA-2fvc-2hc6-3v92).
  - `spomky-labs/cbor-php` 3.5.2 (from 3.5.0), which the passkey library uses: one, where
    crafted data could do the same (GHSA-g5f9-xc77-6mhq).

### Fixed

- **A deposit's class and location now reach the ledger.** Both were saved on the deposit's
  lines but left off its journal entry, so reports by class or location didn't count them.
  Deposits posted before this release are not changed; edit and save one to add them (#554).
- **The API keeps the class, location and fund on journal entry lines, and the class and
  location on cheque lines.** It ignored them: a tag sent was dropped with no error, and
  updating an entry or a cheque tagged in the web app cleared its tags, so reports by class,
  location or fund came out wrong. Both now take and return them, and an id that isn't the
  organization's is a `422`. An update still replaces the lines, so send each tag back as
  you read it. (#552, #548)
- **Backup downloads work behind a reverse proxy LineLedger doesn't trust.** The link gave a
  "403 Invalid signature", because it was signed for `https://` and checked as `http://`. It
  no longer depends on either. Set `TRUSTED_PROXIES` all the same: email verification links
  and visitors' IP addresses still need it. (#553)
- **Bank transactions can be categorized to equity accounts** on the statement import, in
  For Review (splits and bulk Categorize included) and in bank rules: an owner's
  contribution or draw, or money received for shares. Only the lists left them out. A
  payee filed to an equity account is suggested there next time. (#554)
- **A bill can be paid from an account switched on with Use to pay expenses**, such as a
  Shareholder Loan when an owner paid it personally, or petty cash. Expenses could, but the
  bill payment form, Pay bills and the API took only a bank or credit card, and the API
  answered `422`. Pay bills also checks the account now, as the other two do. (#546)

## [1.6.3] - 2026-12-28

**Highlights. Upgrade now: this fixes a critical security hole that is in every earlier
release.** No migrations, no new `app:upgrade` step and no new settings. See `UPGRADING.md`.

### Security

- **Livewire 4.4.14** (from 4.4.13), for GHSA-cj62-77f8-5j8p, rated critical. Someone who could
  reach a page that lists records in pages could run their own code on the server, read the
  database and take `APP_KEY`. On a server with open registration, that is anyone who signs up.
  Every LineLedger release before this one is affected. Lock file only.

## [1.6.2] - 2026-12-28

**Highlights.** Sales receipts and bills show each line's discount, on the page and in the
PDF. No migrations, no new `app:upgrade` step and no new settings. See `UPGRADING.md`.

### Fixed

- **Line discounts now show on sales receipts and bills.** The page and the PDF gave the
  original unit price and the discounted amount with nothing to explain the difference. They
  now show the discount under the unit price, as invoices do. Amounts, totals and tax are
  unchanged. Thanks to remnate for the sales receipt fix. (#535, #538, #542)

## [1.6.1] - 2026-12-28

**Highlights.** Setting up another organization by copying one you have works again.
Dependencies are updated, five of them for security advisories. No migrations, no new
`app:upgrade` step and no new settings. See `UPGRADING.md`.

### Security

- **Five libraries updated for advisories** published from 2026-12-26 to 2026-12-28. Lock
  file only.
  - `egulias/email-validator` 4.0.7 (from 4.0.5): two rated high, SMTP command injection
    through a crafted address (GHSA-gqww-hx7q-rvqm) and slow checking of long domains
    (GHSA-8fc8-4g95-gg3h).
  - `masterminds/html5` 2.15.1 (from 2.13.0): one rated high, slow parsing of deeply nested
    HTML (GHSA-c8mh-53w2-xfxq), and two rated medium (GHSA-87m3-7x6p-7883,
    GHSA-qx53-78cf-2vg2).
  - `league/commonmark` 2.12.0 (from 2.11.1): one rated medium (GHSA-5gh6-chcf-gvwv).
  - `nesbot/carbon` 3.17.0 (from 3.15.2): one rated medium (GHSA-5cvh-686p-h46c) and one low
    (GHSA-3hfg-7jjg-93f8).
  - `nette/utils` 4.1.7 (from 4.1.6): one rated low (GHSA-hccp-p4jh-xqp3).

### Changed

- **Other dependencies updated.** Laravel 13.49, the Stripe library 24, which moves requests
  to Stripe's API version `2026-12-16.endive`, Resend 1.23, `firebase/php-jwt` 7.3.1,
  `@laravel/passkeys` 0.4.2, Vite 8.4.6 and `laravel-vite-plugin` 3.2.2, with what they need.
  For development: Boost 2.11.2, Pao 1.1.7 and Collision 8.10.

### Fixed

- **Copying another organization's accounts when setting up a new one.** The list showed the
  first organization as if it were chosen when nothing was, so Continue answered "The source
  company id field is required", and with only one organization to copy from there was no way
  past it. The list now starts on "Choose an organization". Refunding a sale with no customer
  and deleting a role had the same problem with their lists (#536).

## [1.6.0] - 2026-12-24

**Highlights.** Payroll for 2027 (Canada only, experimental), pay statements by email,
single sign-on through your own identity provider, webhooks, Subtotal, Discount and Payment
items on sales forms, and Revenu Québec's combined GST/HST and QST return (FPZ-500).
Settings → About shows your version and whether an update is out. The REST API gains what a
WooCommerce plug-in needs to send a store's sales to LineLedger; that integration is a
**beta**. Many corrections to reports, sales tax, T4 and RL-1 slips, payroll accounts,
reimbursements, stock costing, foreign currency, bank statement reading and imports apply
from the upgrade on, and an upgrade that is interrupted can now be run again. 34 migrations
and two new `app:upgrade` steps, `accounts:mark-system-roles` and
`contacts:recompute-balances`. See `UPGRADING.md`.

This release includes everything in 1.5.10, the security release of the same day, and in
1.6.0-rc.1, its release candidate of 2026-12-20. **If you run 1.6.0-rc.1, upgrade now:** it
has the problems 1.5.10 fixes.

### Added

- **Email pay statements to employees.** A posted pay run has Email pay statements, for
  everyone or the employees you tick, and an envelope on each row. Each employee gets only their
  own statement, in their language, at the address on their record; the row then shows when
  it was queued and to which address. Settings → Payroll sets whether the email attaches the
  PDF, links to the employee portal, or both, which is the default. Nothing is sent when a
  run is posted. It takes the Print permission on pay runs, and follows the two-factor rule
  for customer email where the installation has one. One migration, adding two columns to pay
  run lines. (#510)

- **Settings → About shows your version and whether an update is out.** It is the first entry in
  the Settings menu: the version, its release date and channel, a link to its changelog on
  GitHub, and the newest Stable and Next releases. Site admins also get the update steps for
  Forge, Docker and a Droplet, and the PHP and database versions to copy into a bug report.
  Updating still happens on the server. The newest releases come from GitHub's public API, at
  most every six hours unless a site admin checks again, and the request carries nothing about
  the install; `UPDATE_CHECK_ENABLED=false` turns it off. An install on the `next` channel can
  set `LINELEDGER_CHANNEL=next`, or it counts as Stable while it runs a final release. No
  migration.

- **People can ask to join an organization (#343).** Someone who logs in with single sign-on
  and has no invitation can ask to join their organization, instead of being asked to set
  one up. An owner turns it on under Settings → Users and roles → Who may ask to join, by
  allowing the domain of their own verified email address. Asking gives no access: someone
  who may invite people approves the request and picks the roles, or declines it, and the
  person is emailed. Anyone may set up organizations, a new switch under Site Admin → Single
  sign-on, is on by default; turned off, only site admins can set up or restore one.
  Installations without single sign-on see no change. One migration, adding two tables.

- **An organization can have several email addresses.** Organization settings has Additional
  email addresses, up to four beside the main one. CC my business email copies all of them on
  invoices, estimates and customer statements, and on payment reminders and invoices emailed
  automatically when it is on by default. An address already on the message isn't copied
  twice, and only the main address prints on documents. One migration, adding a column to
  companies. (#510)

- **A voided tax return can be deleted.** A return filed as a test could be voided but
  stayed on the list for good. Void it, then choose Delete from its Actions menu. Its lines,
  its adjustments and any journal entry they posted go with it. The audit log and the
  Voided/Deleted Transactions report keep a record of what was filed, and its number is not
  handed out again. A filed return still has to be voided first, and a payment recorded
  against the return has to be deleted first. Delete is not offered where an owner limits
  deleting to drafts. In the API, `DELETE /tax-returns/{id}?permanent=true` deletes a voided
  return. No migration.

- **Single sign-on for self-hosted installs (#343).** People can log in through your own
  identity provider: Microsoft Entra ID, Keycloak, Authentik or any other that speaks
  OpenID Connect. It is off until you set `SSO_ENABLED=true`; the provider is then set up
  under Site Admin → Single sign-on, with its secret encrypted. Someone new gets an account
  without a password and sees no books until an owner invites them (this can be turned off).
  An existing account is connected by its verified email address, or by its owner under
  Settings → Security; a site admin's only by its owner. LineLedger's two-factor
  authentication still applies. `SSO_ONLY=true` refuses passwords, passkeys and sign-up.
  Where LineLedger asks for a password, people without one confirm with the provider
  instead. The README has the steps for each provider. Run the migrations: a new
  `user_identities` table (not included in organization backups), and `users.password`
  becomes nullable.

- **Single sign-on: logging out at either end, and allowed groups (#343).** Logging out of
  LineLedger also logs out of the identity provider, so its button no longer logs people
  straight back in. Logging out at the provider (Keycloak and others with back-channel logout)
  logs them out of LineLedger too. **Allowed groups or roles** on Site Admin → Single sign-on
  lets in only people with one of them, checked before any account is created or connected.
  Register the two new addresses shown there with your provider. Run the migrations: a new
  `sso_sessions` table, pruned daily by `sso:prune-sessions`.

- **Webhooks: LineLedger tells another system when a record changes.** Add an address under
  **Settings → Webhooks** (linked from the API keys panel under Settings → Security), or let
  an integration register its own with `POST /api/v1/webhook-endpoints`, and it is sent
  `<resource>.created`, `.updated` and `.deleted` for every resource the REST API serves
  (`invoices.updated`, `customers.created`, `bills.deleted`, …), whoever made the change: the
  web app, the API, an import or a scheduled job. Each endpoint takes every event or the ones
  you pick. The message is small and signed: it names the record and its `row_version`, and
  the receiver reads the record with its own API key. `LineLedger-Signature` is an
  HMAC-SHA256 of the time and the body with the endpoint's secret, which is shown once when
  the endpoint is created or its secret rotated.
  - **Who is told what.** An endpoint is sent only events about records that whoever set it
    up may view (and, when an API key registered it, that the key's scopes cover), and the
    delivery log shows each person and key only the rows they could read. This is asked when
    the event happens and again at every attempt, so a retry is not sent once its reader may
    no longer see the record or its key has expired. When that person is removed from the
    organization, has their role changed or their account disabled, or the key is revoked or
    rotated, the endpoint is paused and says why. Whoever turns it back on, points it at
    another address or adds events to it takes it over: what was still waiting is dropped, and
    from then on it is sent what they may view. If someone else changed the endpoint
    meanwhile, the page says so instead of saving over it.
  - **What an API key may do with them.** A key lists, reads, changes, rotates, tests and
    deletes only the endpoints it registered itself; any other is a 404. Settings → Webhooks
    shows them all. Registering them takes the `webhook-endpoints:write` scope by name:
    `settings:write` doesn't include it, so a settings key you already have can't start
    sending events anywhere. A key with full access can.
  - **Retries and switching off.** A failed delivery is retried for about a day. After three
    attempts in a row with no answer at all, an endpoint is left alone for 1, 5, then 15
    minutes at a time and tried with one delivery after each, while the rest wait. An endpoint
    that has failed 20 times in a row *and* has been failing for 24 hours is switched off and
    whoever set it up and the organization's owners are emailed. Delivery is not guaranteed:
    receivers should keep a periodic `updated_since` sync.
  - **The page** shows each endpoint's status, last result and recent deliveries, with pause,
    resume, turn back on, rotate secret, send test event, send again and delete. Managing
    endpoints needs the **API keys** permission; creating one, changing its address, adding
    events to it, turning it on and rotating its secret follow `TWO_FACTOR_REQUIRED_FOR=api`.
  - **Where it may call.** Because these are addresses people type, LineLedger calls only
    `https://` addresses on the public internet: private, loopback, link-local, cloud-metadata
    and reserved addresses are refused when saved and again when called, the connection is
    held to the address that was checked, and redirects are never followed. They are called
    directly, never through `HTTPS_PROXY` or `ALL_PROXY`, so the server must be able to reach
    them without a proxy. On a private network, `WEBHOOKS_ALLOW_PRIVATE_ADDRESSES=true` allows
    private addresses.
  - **Other work goes first.** Only three of an organization's deliveries are on the queue at
    once (`WEBHOOKS_MAX_QUEUED`) and the rest follow as those finish, so no organization's
    backlog holds up another's webhooks, or mail and backups. `WEBHOOKS_QUEUE` names a queue
    of their own for a worker to take last (`queue:work --queue=default,webhooks`). The Docker
    and App Platform setups do that; with the setting empty, webhooks go on the default queue
    and an upgraded server needs no change. On Forge, change the worker's command first and
    set `WEBHOOKS_QUEUE=webhooks` second.
  - **An off switch.** `WEBHOOKS_ENABLED=false` turns webhooks off for the whole
    installation: nothing is sent any more, retries, test events and deliveries already on
    the queue included; no event is recorded; Settings → Webhooks, its menu entry and
    `/api/v1/webhook-endpoints` answer 404. Restart the queue worker after changing it.
    Endpoints are kept and work again once it is back on. What happened in between is not
    sent, and a delivery that was waiting goes only if its retry schedule (about a day) isn't
    over; a receiver's `updated_since` sync covers the gap. In the same way, a delivery that
    waited more than a day because no queue worker was running is dropped, not sent late.
  - **To run it.** Run the migration: two new tables, `webhook_endpoints` and
    `webhook_deliveries`, neither included in organization backups (a restored copy must not
    call the original's receivers). Two new scheduled commands: `webhooks:dispatch` every
    minute (retries) and `webhooks:prune` daily (delivery log older than 30 days). Deliveries
    are queued jobs, so the queue worker and the scheduler must be running. Don't change
    `APP_KEY` afterwards: stored signing secrets would have to be rotated.

- **Subtotal, Discount and Payment items on sales forms, as in QuickBooks Desktop.** Three
  new item types shape the lines around them on invoices, estimates, sales orders, sales
  receipts, credit memos, recurring invoices and invoice templates, never on purchases. A
  **Subtotal** adds up the lines above it and posts nothing. A **Discount** takes an amount
  or a percentage off the line just above it, often a subtotal, and posts to its own
  account with its own tax code, so a taxable discount also lowers the tax. A **Payment**,
  on invoices only, records money paid at the time of sale: posting the invoice turns it
  into a customer payment applied to that invoice. They print on documents and go through
  the REST API, and sales reports leave Subtotal and Payment lines out. Run the migrations:
  items gain a default rate, deposit account and payment method; the sales line tables gain
  a line type and a rate, and a line's account may be empty (a Subtotal has none); customer
  receipts gain a link to the invoice and Payment item they came from.

- **The REST API's OpenAPI spec is now an enforced contract.** Every request and
  response in the API test suite is checked against the served spec
  (`GET /api/v1/openapi.json`), so the document can no longer drift from what the
  API does. The spec moves to OpenAPI 3.2.1 (with `$self`) and gives every
  operation an `operationId`. Each list documents its `sort` and `status` values as
  enums, generated from one registry (`App\Http\Api\ListConfig`) that the
  controllers also read. Every operation lists its `401`/`403`/`429`/`500` (and
  `404`, `422`, `423` where they apply), and every request body, response and error
  has an example. Checking found and fixed gaps in the spec, not the API: the list
  `meta` fields, the `blockers` on a refused delete, and an item's nullable
  `income_account_id`. API behaviour is unchanged. No migration.

- **REST API errors are RFC 9457 problem details.** Every `/api/v1` error now
  carries `type`, `title`, `status` and `detail` next to the `message` it always
  had (the same text as `detail`), so an integration can branch on the kind of
  error instead of its wording. `type` is a URI ending in a stable slug
  (`period-locked`, `already-voided`, `insufficient-scope`, `record-being-edited`,
  …), and each one opens a public page under `/docs/api/problems/` explaining it.
  `errors` (validation) and `blockers` (a refused delete) stay as they were. A
  client that sends `Accept: application/problem+json` gets that content type;
  everyone else still gets `application/json`. Every API response also carries
  the IETF `RateLimit-Policy` and `RateLimit` fields next to `X-RateLimit-*`.
  No status code changes, with two clarifications: a system account's type
  change (or one with transactions) is now a validation error on `subtype`, and a
  zero-total invoice, credit memo or cheque that reaches the poster is reported as
  `zero-total` instead of the generic "could not be posted". No migration.

- **REST API retries are safe with `Idempotency-Key`.** Every API `POST` (creates
  and actions such as post, void and refund) accepts an `Idempotency-Key` header
  (upper and lower case count as different).
  A retry with the same key and the same request gets the stored response back,
  marked `Idempotent-Replayed: true`, instead of creating or posting twice; the same
  key on a different request is a `422 idempotency-key-reused`, and a retry while
  the first is still running a `409 idempotency-request-in-progress`. Keys are kept
  24 hours per API key; `412`, `423`, `429` and `5xx` responses aren't stored, so
  those retries run again. The claim is stamped inside the write's own transaction,
  so a request whose write was saved is never run twice, even after a crash. A new
  daily `idempotency:prune` job deletes expired keys. Run the migration (new
  `api_idempotency_keys` table, not included in organization backups).

- **REST API: batch requests.** An integration can send up to 50 API operations in
  one call with `POST /api/v1/batch`, so importing a shop's order history no longer
  crawls along at 60 requests a minute. Each operation is a method, a path and a
  body, and runs exactly as it would on its own: the same scopes, the same
  permissions of whoever created the key, the same validation, idempotency,
  `If-Match` and edit lock, the same audit trail, and the same answer. Each
  succeeds or fails by itself and nothing is rolled back across operations; the
  reply lists a status, headers and body for every one. A batch counts as one
  request against the key's limit, and its operations count against a separate
  allowance of 600 operations a minute per key; a batch that needs more than is
  left is refused whole, before anything runs. A batch stops starting operations
  once it has run for 20 seconds and answers `503 operation-not-run` for the ones
  it didn't reach, so it always replies in full rather than being cut off by a
  timeout. It stops the same way once its answers add up to 16 MB, so a batch of
  large lists can't run the server out of memory after its writes were saved. An
  operation whose own answer is over 16 MB is reported without it: a read gets
  `422 response-too-large` (send it on its own), and a write keeps its status and
  shows the record's id. A batch sent as more than 512 KB of JSON is refused whole,
  before anything runs. A batch only reaches endpoints that take the API key. To
  change the limits set `API_BATCH_MAX_OPERATIONS` (50), `API_BATCH_MAX_REQUEST_KB`
  (512), `API_BATCH_OPERATIONS_PER_MINUTE` (600), `API_BATCH_TIME_BUDGET_SECONDS`
  (20, which must stay well below PHP's `max_execution_time` and your proxy's
  timeout) and `API_BATCH_RESPONSE_BUDGET_MB` (16, which must stay below a sixth of
  PHP's `memory_limit`). The two sizes fit a `memory_limit` of 256M. No migration.

- **REST API: `metadata` on every record.** An integration can keep its own facts about
  a record on the record: up to 50 keys with text values, such as the online store's
  order id on a sales receipt or its customer id on a customer. Every create and update
  accepts `metadata`, so do the actions that create a record (the refund of a credit
  memo, an invoice or a sales receipt, which puts it on both documents it writes, and
  fulfilling a sales order), and every record returns it. An update that leaves it out
  keeps it, one that sends it replaces the whole map, and `{}` or
  `null` clears it. A change to it counts as a change to the record: it moves
  `row_version` and `updated_at`, sends the `updated` webhook, is written to the audit
  trail where edits to that kind of record are, and reposts a posted document, so a
  closed period or a reconciled bank line refuses it. The web app's pages, printed
  documents, emails, the portals and AI assistants don't show it (only the details of an
  audit trail entry do), and lists can't be filtered by it. Saving a list record such as
  a customer, an item or an account through the API now also checks `If-Match` a second
  time inside the write, as documents already did. Run the migration
  (`2026_12_18_160000_add_metadata_to_api_tables`: a nullable `metadata` column on the
  25 tables behind the API's records). Organization backups include it, except on
  webhook endpoints, which aren't backed up.

- **Connect an app without copying an API key.** An app that supports it can now
  send someone to LineLedger to approve it, instead of asking them to create a key
  and paste it in. They log in, choose the organization and see what the app asks
  for: its name (marked as not verified), the whole address the key will be sent to,
  and the scopes, with a warning where their own role allows less, and another where
  the address is on their own computer, which only a developer testing an app needs.
  Approving takes what creating a key under Settings → Security takes: a role that can
  create API keys, their password (or their identity provider), a fresh two-factor code
  if they use two-factor authentication, and two-factor on their account and the owner's
  where `TWO_FACTOR_REQUIRED_FOR` lists `api`. The app then swaps a one-time code
  for the key at the new `POST /api/v1/connect/token`, so the key never passes
  through the browser and LineLedger never calls an address the app supplied. The
  key is an ordinary one: limited to the approved scopes and to the approver's role,
  listed under API keys with a "Connected app" badge, and revoked there like any
  other. Its scopes can be reduced there but not added to: an app that needs more asks
  again. A link must name its scopes, so it can't ask for a full-access key. A code
  lasts 10 minutes and works once; if the same complete exchange is made twice
  within those 10 minutes, the key is revoked, and a wrong attempt on a good code is
  written to the security log. If you run the installation, `CONNECT_LINK_ENABLED=false`
  turns the link off for everyone, at whatever step they are; keys that apps already
  received keep working until they are revoked. A new daily `connect:prune` job deletes
  expired codes. Developers: see "Connect link" in `docs/api-v1.md`. Run the migration (a
  new `api_connect_codes` table, not included in organization backups, and a
  `connected_app_host` column on `company_api_keys`).

- **REST API: conditional writes and incremental sync.** Every record the API
  serves now carries `row_version`, `created_at` and `updated_at`, and
  single-record responses send `ETag: "<row_version>"`. The version moves on any
  change to the record, its lines or its status, from the API, the web app or
  another document (a payment applied to an invoice moves the invoice). Send the
  ETag back as `If-Match` on an update, delete or action and the write is refused
  with `412 precondition-failed` if the record changed in between, checked again
  inside the write's transaction. Every list accepts `updated_since` (changed
  records, oldest first, paged by an opaque `cursor`), and the new
  `GET /api/v1/deletions?since=` lists deleted records, filtered to what the key
  can read. Customers, vendors and employees also return `is_active`, and posting an
  invoice or payment to one doesn't count as a change to them (discussion #338).
  Without the new headers and parameters the API behaves as before. Run the
  migrations: `row_version` and a sync index on the 23 tables the API serves, and a
  new `api_tombstones` table (not included in organization backups, so a restored
  organization starts a fresh sync).

- **REST API: test a key with `GET /api/v1/me` (discussion #287).** An integration
  can check its connection in one call: whether the key works, which organization it
  belongs to (name, country, home currency, time zone and fiscal-year start), the
  key's label, scopes and expiry, and what it can read, create, update and delete in
  each resource. That last part applies both limits a request meets, the key's scopes
  and the role of the person who created it, so a plug-in can say what is missing
  before a sync fails; each report is listed on its own. A key that can write is also
  told the closing date, so it can warn before posting into a closed period; a key
  that can only read is not. Any valid key may call it, a missing, revoked or expired
  key gets the usual `401`, and nothing in the answer identifies who created the key.
  No migration.

- **REST API: filter a list instead of downloading it (#287).** Lists take exact-match
  filters: `type`, `subtype` and `is_active` on accounts
  (`GET /api/v1/accounts?type=income,expense`); `email`, `account_no` and `is_active`
  on customers, vendors and employees; `sku`, `type` and `is_active` on items;
  `contact_id` on invoices, receipts, sales receipts, credit memos, sales orders,
  bills and bill payments; and `is_active` on tax codes, tax agencies, payment
  terms, payment methods, assets and asset categories. Every numbered document can be
  asked for by its own number (`GET /api/v1/sales-receipts?sales_receipt_no=WEB-1042`),
  payments and sales receipts by `reference` and bills by `vendor_reference`, so an
  online store can check whether an order is already recorded. These match the whole
  value, where `search` also matches part of it. They combine with search,
  sort, paging and `updated_since`. A value a filter can't use is a `422` naming the
  parameter. These parameter names were ignored until now, so an integration that
  already sends one gets the filtered list from this release on, or the `422` if its
  value isn't valid. No migration.

- **A customer number of your own (#346).** A customer's **Account no.** holds your
  reference for them, such as their ID in an online store. It is on the customer
  form's Profile tab, in a new optional column of the customer list (the list's new
  Columns menu also switches Email and Phone on and off), and both the list's search
  and global search find a customer by it. Over the API it is `account_no`:
  `GET /api/v1/customers?account_no=…` finds the customer, and `search` matches it.
  It reuses the field vendors already have, so a contact who is both a customer and
  a vendor has one account number, and that number still prefills the memo on
  payments to them. The memo of a cheque, expense or bill payment is prefilled only
  from a vendor's number, never from the number of someone who is only a customer.
  No migration.

- **Reports over the REST API.** `GET /api/v1/reports/trial-balance`,
  `profit-and-loss`, `balance-sheet`, `cash-flow`, `general-ledger` (one account,
  paged, with a running balance), `ar-aging`, `ap-aging` and `sales-tax` return
  the organization's reports as JSON in integer cents of the home currency, and
  `GET /api/v1/invoice-lines` searches lines across invoices. Each shares its
  calculation with the matching MCP tool (the agings with the web A/R and A/P
  aging reports), so the REST API, the assistant and the app give the same
  figures; the MCP tools' answers are unchanged, character for character. API keys
  get a read-only `reports:read` scope (Settings → API keys shows no write box for
  it), and each report also accepts its own domain's read scope. A key still never
  sees more than its creator: the reports need the same report permissions as in
  the app, and the general ledger hides payroll memos from anyone who can't open
  pay runs. No migration.

- **WooCommerce integration (beta).** The REST API gains what a plug-in needs to send a
  WooCommerce store's sales to LineLedger. LineLedger doesn't ship a plug-in: these are
  the parts for someone writing one. The beta is using them together for a store, not the
  REST API as a whole, and not anything you already use in the web app. The integration
  has been checked against WooCommerce's documentation and source, but not yet against a
  live store, and details may still change before it leaves beta. Try it on a test
  organization first, and check the books for the first days of real sales. Tell us how it
  goes in [discussion #287](https://github.com/lineledger/lineledger/discussions/287).
  What belongs to it, each with an entry of its own in this release:
  - **Connecting a store:** a link that gives the plug-in its key without anyone copying
    one, and a call that tests a key.
  - **Matching the store to the books:** lists filtered by account type, a customer's
    number or email, an item's SKU, or a document's number or reference; and `metadata`,
    where a plug-in keeps the store's own ids on a record.
  - **Paid orders:** sales receipts, with the tax the store charged, prices that already
    include tax, and coupons as an amount off a line. An unpaid order is an invoice, as
    before.
  - **Refunds:** a whole order or a part of one, in one call. A key that may record sales may
    also refund them, which pays money out of an account.
  - **Card payouts:** one deposit for the sales in a payout, less its refunds and the
    processor's fee.
  - **Past orders:** up to 50 at a time in a batch.
  - **Sending safely:** a repeated request doesn't record an order twice, and a plug-in can
    have its update refused if somebody changed the record in between.
  - **Staying in step:** webhooks when something changes in LineLedger, and lists of what
    changed or was deleted since the last sync.
  - **A walkthrough** that puts them together: "Syncing an online store (beta)" in the API
    guide (`docs/api-v1.md` §5.6).

- **Sales receipts over the REST API (#411).** An online store or a point of sale can
  now record a paid sale through `/api/v1/sales-receipts`. It is the same document as
  Sales → Sales receipts: the money, the income and the sales tax in one entry, with no
  invoice and nothing owed. The customer is optional, for a guest checkout; `reference`
  holds the payment processor's transaction ID; `currency_code` records a sale in a
  foreign currency. It can be left as a draft, posted, edited (a posted one is reposted
  in place), voided and deleted like the other documents. API keys get
  `sales-receipts:read` and `sales-receipts:write` scopes (Settings → Security → API
  keys, under Sales), and a key still does no more than its creator's role allows for
  sales receipts. `/api/v1/receipts` is unchanged: those are payments against invoices.
  A line's service date, class, location and fund can be set through the API, and the
  web form keeps them when the receipt is edited there. Run the migration:
  `sales_receipts` gains a `row_version` column and an index.

- **Card payouts over the REST API.** A deposit line now accepts `sales_receipt_id`, as
  the Deposits screen already let you tick a sales receipt. A payout from a card
  processor is then one deposit: the sales receipts it covers, plus a negative line for
  the processor's fee, which leaves the amount on the bank statement. Deposit lines on an
  account also accept and return their class and location. No migration.

- **Sales tax as an online shop charged it.** An invoice, sales receipt or credit memo
  can now record the tax another system already charged, so an order synced from an
  online shop matches what the customer paid to the cent.
  - **Amounts include tax**, a new checkbox on the three forms (`prices_include_tax` in
    the API), is for prices that already include tax. A line's amount is then exactly
    its quantity times its price, the tax is taken out of it instead of added to it, and
    the printed document and the customer portal say "Prices include tax."
  - A line can state its own tax for each of its tax codes (`tax_override_cents` and
    `secondary_tax_override_cents` in the API), as cheque and bill lines already could.
    That is the tax that posts. It stays while the line is left alone; change the line's
    quantity, price, discount or tax code in the web app and the tax is worked out from
    the rate again. The document's page marks it "as charged".
  - A line's discount can be an amount as well as a percentage (`line_discount_cents`
    with no percentage), which is how a shop's coupon arrives. The forms show it under
    Disc % and keep it; typing a percentage replaces it. The API used to ignore it.

  A credit memo started from an invoice keeps the invoice's setting, stated tax and
  amount discounts on the lines you leave as they are; credit part of a line's quantity
  and that share of its amount discount is credited. Reports, tax returns and posting
  read the same stored figures as before, and existing documents are unchanged. Run the
  migration: `invoice_lines`, `sales_receipt_lines` and `credit_memo_lines` gain
  `tax_override_cents` and `secondary_tax_override_cents`, and `invoices`,
  `sales_receipts` and `credit_memos` gain `prices_include_tax`.

- **Refund a sales receipt.** A posted sales receipt has a **Refund** button, and the REST
  API a matching `POST /api/v1/sales-receipts/{id}/refund`. One step posts a credit memo
  for what is given back and pays it back with a card refund (a negative customer receipt)
  out of the account you choose, which starts on the account the sale was received into.
  Income and sales tax come back out, the money leaves the account, and the customer owes
  nothing. The button refunds the whole sale; the API also refunds part of one, by the
  lines it is sent, up to what the sale has left. A sale with no customer asks for one,
  because a credit memo is recorded against a customer. The sales receipt then shows what
  was refunded, with a link to each credit memo (`refunded_cents` and `refunds` in the
  API), and can't be voided, deleted, or edited below what was refunded until the refund
  and its credit memo are voided; nor can the sale move to another customer or be
  dated after its refund, or the credit memo be dated before the sale. A refund can't give back
  more tax than the sale charged. Only refunds made this way are counted: a credit memo
  recorded by hand isn't, so refund a sale one way or the other, not both. Refunding needs
  Modify on sales receipts and Create on credit memos and on receipts. An API key needs
  only the `sales-receipts:write` scope, so every key that has it can refund, which posts
  a credit memo and pays money out of a bank account. Stock is not changed, as for any
  credit memo: record a stock adjustment for goods that come back. A sales receipt in a
  foreign currency can't be refunded this way yet. Run the migration: `credit_memos` gains
  a `sales_receipt_id` column and an index.

- **The API guide catches up.** `docs/api-v1.md` now lists what changed for
  integrators in every release from 1.3.0 to 1.5.4 (saying so where nothing did), and
  Documentation → API gets a "What's new in 1.6.0" list. The guide's examples are
  checked against the spec by the test suite (`GuideExamplesTest`): every `curl` must
  name a documented operation with a body its schema accepts, and every response and
  error shown must match. `TODOS.md` records the changes held back for an API v2.

- **A walkthrough for connecting an online store.** The API guide has a new section,
  "Syncing an online store (beta)" (`docs/api-v1.md` §5.6, linked from Documentation → API), for
  people who write a shop plug-in and have never kept books. It follows a WooCommerce order
  to the bank statement: connecting, matching the shop's taxes and payment methods to the
  books, customers, paid and unpaid orders, refunds, card payouts, past orders, staying in
  step afterwards and what to do when a request is refused. It includes two PHP functions,
  one for a WooCommerce order and one for a refund, which the test suite runs. No migration.

- **Connecting an AI assistant is easier to find.** The MCP documentation moves off
  the API page to its own **AI assistants (MCP)** page (`/docs/mcp`). The page opens
  with your own organizations' server URLs, ready to copy, and steps for adding
  LineLedger to Claude (Explore → Plugins → Add → Add custom connector), Claude Code
  and other assistants. The organization's edit page gets a **Connect an AI
  assistant** box under AI features with the same URL and a copy button. The
  write-enabled URL appears only once AI assistant writes are on, and while AI
  features are off the box says assistants can't connect. The URLs are always built
  on `APP_URL`'s host. The API page now covers only the REST API and links to the
  new page.

- **Payroll for 2027 (Canada only, experimental).** Payroll works only for Canadian
  organizations; there is none for the United States, the United Kingdom or any other
  country. It is still experimental, so check each pay run against the CRA's Payroll
  Deductions Online Calculator (PDOC), or Revenu Québec's WebRAS for Quebec, before you pay
  employees or send a remittance. The CRA's January 2027 payroll formulas (T4127, 124th edition)
  and Revenu Québec's 2027 tables (TP-1015.G-V, TP-1015.F-V and TP-1015.TI-V) are
  loaded, so pay runs dated in 2027 calculate and post instead of being refused. The
  base CPP rate drops from 4.95% to 4.75% (5.75% in all) on maximum pensionable
  earnings of $76,700, with CPP2 up to $87,400; EI is 1.64% on up to $70,800. Federal
  and provincial brackets and amounts are indexed, except in Manitoba and Prince Edward
  Island, which do not index theirs, and in British Columbia, which paused indexing for
  2027 to 2030 and now applies its 5.60% lowest rate all year.
  Newfoundland and Labrador's basic personal amount is $15,495, Saskatchewan's
  $21,411 and PEI's top rate 20%. In Quebec, QPP stays 6.30%, Quebec EI is 1.29% and
  QPIP 0.430% on up to $106,000; Quebec's brackets are $56,055, $112,105 and
  $136,410, the basic personal amount $19,549 and the deduction for workers $1,495.

- **2027 withholding matches CRA's and Revenu Québec's formulas to the cent.** The 2027
  tables carry the bracket constants as CRA and Revenu Québec publish them, rounded to
  whole dollars, instead of working them out from the bracket edges, which left some
  pay a few cents off the official result. `payroll:verify-constants` checks each
  published constant against the bracket edges. Earlier years calculate as before.

- **More 2027 reference cases in the Calculation check:** the province-by-frequency
  grid, the Quebec grid, the annual CPP, CPP2 and EI maximums, income-tax cases worked
  by hand from the T4127, and Revenu Québec's own worked example from TP-1015.F-V,
  which the engine now matches to the cent ($494.88 and $504.76 a pay).

- **2027 withholding is checked against the CRA's and Revenu Québec's printed tables.** Every
  2027 row of the CRA's T4032 tables, and of its T4008 tables for 27 and 53 pay periods, was
  compared with the engine for all provinces and territories, along with deduction codes
  0 and A on all six schedules of Revenu Québec's TP-1015.TI-V. A sample of those rows is
  now a test.

- **Ontario's low-income tax reduction (factor S) applies from 2027.** Without it, someone
  earning up to about $27,000 a year on the basic claim had up to $306 a year too much Ontario
  tax withheld, recovered only on their tax return. The extra amount for dependants on Form
  TD1ON is not included yet. Pay dates before 2027 calculate as before.

- **Invoices and the customer portal show the document discount.** An invoice's own page and
  the portal listed Subtotal, Tax and Total without the discount, so the figures didn't add
  up. Both now have a Discount line, in the same place as on the printed invoice. On the
  invoice form it sits between Subtotal and the taxes.

- **A notice about Nova Scotia's HST rate on the tax codes page.** An organization that still
  has an active 15% Nova Scotia code and no 14% one is told under **Settings → Lists → Tax
  codes** that the rate has been 14% since April 1, 2025. **Add a 14% code** adds one set up
  like the old code. The old code keeps its rate, and no document changes. Choose the new code
  yourself on the items, contacts, accounts and recurring documents that fill in the old one
  for Nova Scotia. HST is still 15% in New Brunswick, Newfoundland and Labrador, and Prince
  Edward Island, so keep the old code if you use it there. Organizations in those provinces
  don't see the notice, nor do those that renamed the code for one of them.

- **HST codes for New Brunswick, Newfoundland and Labrador, and Prince Edward Island.** New
  Canadian organizations now start with a 15% code for each, owed to the Canada Revenue
  Agency like the Ontario and Nova Scotia ones. Existing organizations are not given them: add
  the ones you need under Settings → Lists → Tax codes. A 15% receipt in the inbox is matched
  to the code of the organization's own province when there is one.

- **`contacts:recompute-balances` corrects the customer and vendor balances shown in lists.**
  `app:upgrade` runs it once for every organization, and it changes nothing on a second run.
  The ledger itself is untouched; only the figures copied from it onto customers and vendors
  are. `integrity:check` now compares those figures with the ledger every night, and `--fix`
  corrects them. A restored backup starts with the right ones too.

- **`integrity:check` warns about invoices and bills closed against credit that is gone.** It
  is a warning: the check still passes and no email is sent. Look at the customer or vendor it
  names; if the money is still owed, `integrity:check <id> --fix` opens the documents again.

- **Donation receipts: find the ones whose advantage was lost.** The Status filter on the
  Donation receipts list has a last choice, **Advantage has no value**, which lists receipts
  that describe an advantage but take nothing off the gift for it. The receipt's page shows
  the description and the same warning.

- **Deadlines: a notice when one no longer fits the returns you file.** If your legal structure
  or charity registration changes, the Deadlines page names the ones you added that no longer
  apply, such as a T1044, and the return that does. Nothing on your list is changed.

- **GST/HST and QST return (FPZ-500) for Québec.** An organization in Québec has a new
  report under Reports → Sales Tax: Revenu Québec's combined GST/HST and QST return for a
  period, line by line, from your books. It shows the business number (RT) and the QST
  number (TQ), every line of the detailed calculation (101, 103 to 113 and 203 to 213) and
  the boxes of the return, down to the refund claimed or the balance to remit. Line 101 is
  the sales in your income accounts; the GST/HST and the QST come from the two agencies'
  payable accounts. A tax return saved for the same period brings what it leaves off and
  its adjustments. Instalments and rebates, which LineLedger doesn't record, can be typed
  in to finish the calculation; they are not saved. It exports to CSV. Revenu Québec now
  mails the paper FPZ-500 only to charities; everyone else files online, where the return
  uses the same line numbers. The report uses the regular method, not the net tax
  calculation method for charities or the Quick Method. Organizations outside Québec don't
  see it. No migration.

### Changed

- **A payment or sales receipt on a deposit can't be voided or re-amounted until it is
  taken off the deposit.** A deposit moves a receipt's money from Undeposited Funds to
  the bank. Until now you could then void that payment or sales receipt, change its
  amount, or point it at another account, and the bank account kept the money for a
  sale that was gone or another size, with Undeposited Funds out by the same amount
  and nothing flagging it. Those three changes are now refused, in the web app and the
  REST API, with a message naming the deposit: remove the receipt from the deposit, or
  delete the deposit, first. Everything else about the receipt (date, memo, customer,
  what it pays, its lines while the total stays the same) can still be edited. A sales
  receipt's page shows "On deposit" with a link and no longer offers Void while it is
  held. If you have voided or changed a deposited receipt in the past, compare your
  Undeposited Funds balance with the receipts still waiting to be deposited. No
  migration.

- **A sales receipt into a foreign-currency bank account has to be in that currency.** One
  in another currency is refused with the reason. No migration.

- **Quantity times price is rounded to the nearest cent.** A fraction of a cent was dropped,
  so 2.5 hours at 33.33 came to 83.32. It now comes to 83.33: half a cent rounds up, on every
  document, form and API call. Documents saved before this keep their amounts when you open,
  edit or repost them, and so does a document made from one (an invoice from an estimate, a
  credit memo from an invoice). Only a line whose quantity or price you change is rounded.

- **A payment to a tax agency counts as a payment when interest or a penalty is paid with
  it, if the entry makes that clear.** It used to count as an input tax credit, and a refund
  with interest as tax collected. A line on the tax payable account is still read as tax
  unless it is more than a quarter of what is beside it and the rest is named interest or a
  penalty, or the cheque or expense is made out to the agency. Payments also count as
  payments when they are made together with payroll or another agency's tax, when they differ
  from the bank amount by less than 1.00, and when a bank-feed line is added straight to the
  account without a payee. These are the only figures that change, in the Sales Tax report
  and open drafts; lines on a filed return keep their filed reading. Use Record payment on
  the return to pay an agency: it is always read as a payment.

- **A paid invoice or bill stays with the customer or vendor who paid it.** Changing the
  customer or vendor is refused while payments recorded separately are applied, and the
  message names them: take it off those payments first. Until now it moved and stayed marked
  paid, while the payment stayed behind as credit that could be used a second time. Payments
  taken on the invoice itself still move with it. A refund cheque likewise stays with the
  customer whose credit it pays back, though it can be made out to somebody else. Over the API
  it is a `422` on `contact_id`.

- **A document only moves to a customer or vendor who uses its currency.** This goes for
  invoices, bills, credit memos, vendor credits and payments, drafts included: each keeps the
  currency it was entered in, so it has to be entered again for somebody who uses another. An
  invoice in one currency could be paid with the same amount in another before. Over the API
  it is a `422` on `contact_id`. A customer's or vendor's own currency now also locks once
  they have a credit memo or a vendor credit.

- **A payment only pays invoices and bills in its own currency.** One left in another currency
  than its customer or vendor uses could be paid with the same amount in theirs: 100.00 CAD
  closed a bill for 100.00 USD. Receive payment, Pay bills and the batch page now leave such a
  document out and say why, and the API answers `422`. Void it and enter it again for somebody
  who uses its currency. Payments already applied that way stay as they are, and can still be
  opened, voided and deleted; the balances they left behind stay wrong until you do.

- **A bill from the inbox is held to its vendor's currency.** If the currency read from the
  document isn't the one the vendor uses, the review page says so and creates nothing: choose
  a vendor who uses it, or correct the currency and the amounts. Reimbursements are held to the
  employee's. The AI tools that propose invoices and bills take a `currency` and refuse in the
  same way, and so does `currency_code` on an invoice or bill sent over the API, which used to
  be ignored.

- **A transfer between two accounts in the same currency must have one amount.** Over the
  API, a transfer could send one amount and receive another, and the difference was booked
  as an exchange gain or loss. It is refused now, in the app and over the API (`422`), and
  so is posting an older draft like that. Transfers already posted are left as they are;
  void one and enter it again if its amounts are wrong.

- **The audit log records the currency, rate and foreign amount of a journal line.** A
  change to the exchange rate alone looked as if nothing had changed. New audit entries
  show it. Older entries stay as they were recorded, and `audit:verify` still confirms them.

- **Voiding or cutting back a purchase that would leave less than nothing in stock is
  refused under weighted average too.** FIFO already refused it. A weighted-average
  organization could void a bill, or a stock adjustment, whose units were already sold: on
  hand went below zero, and the next purchase was averaged against that, so its cost and the
  cost of goods sold came out too high. The message now says how many units would go back and
  how many are left; void the sales that used them first. While enough units are left, the
  bill can still be voided. Items that are below zero today stay as they are: bring them back
  with a stock adjustment.

- **The Inventory Valuation report works under weighted average.** Every row used to read
  zero, because only FIFO keeps cost layers. It now shows what the stock on hand cost under
  either method.

- **`integrity:check` compares stock with its inventory account.** A difference is printed as
  a warning. It doesn't fail the check, send the alert email or stop an upgrade, and nothing
  is repaired: organizations from before this version may carry one. Count the stock and
  adjust the quantity if it is wrong, then correct the account with a journal entry for what
  is left. Voiding or changing a sale from before this version later takes back exactly what
  it posted, and its part of the difference with it: run the check again then, because the
  same part of your journal entry has to be reversed.

- **An item's inventory account can only change while none of it is in stock.** The value of
  its stock used to stay behind in the old account. Documents posted before the change keep
  the account they used. When one is voided or edited, the value of the units that come back
  moves to the new account on the same journal entry, so such a document can be voided but not
  deleted. The default account under Settings → Inventory follows the same rule for items
  without an account of their own. An item whose account was changed with stock on hand in an
  older version can go back to the account its stock was posted to.

- **A sale that comes to 0.00 can be recorded.** An invoice or a sales receipt whose total
  was exactly zero used to be refused, so an order a coupon covered in full, a free sample
  or an order paid with a gift card left no trace: stock didn't go down and its cost wasn't
  recorded. Such a sale now posts from the form, the API, a batch, the AI assistant and
  recurring invoices. The invoice is Paid at once and is never shown as owing; the sales
  receipt puts nothing in Undeposited Funds, isn't offered for deposit and has no money to
  refund (void it when the goods come back). The email for such an invoice says there is
  nothing to pay, and an invoice edited down to 0.00 no longer shows its payment schedule or
  sends reminders. A sale with nothing on it, or with a total below zero, is still refused,
  and so is taking an invoice down to 0.00 while a payment or a credit is applied to it.
  Sales skipped earlier because of this aren't added for you: enter them if you want them
  in the books.

- **Online stores: what to send for an order that comes to 0.00.** The WooCommerce guide
  (beta) told plug-in authors to skip these orders. It now shows the request for an order
  paid by a coupon, a free sample and an order paid with a gift card, and its PHP functions
  handle them. A plug-in that skips 0.00 orders can stop doing so.

- **Card payments in the customer portal are taken in your home currency only.** An invoice in
  another currency was charged as if its figure were in your home currency. Its balance now shows
  in its own currency on the portal, with a note to contact you instead of a Pay now button. If a
  customer you bill in another currency has paid by card, compare that receipt with what Stripe
  collected.

- **Recurring journal entries have a Fund picker.** It is on each line of the form when the
  organization tracks funds, beside Class and Location.

- **Sales reports are net of a discount on the whole invoice, like the ledger.** Sales by
  Customer (summary and detail), Sales by Item, Sales by Rep, Profit Insights and the AI
  assistant's sales report showed the amount before that discount, while the income
  statement showed it after. The discount now comes off the invoice's customer and sales
  rep. Sales by Item shows it on a row of its own, **Invoice discounts**, because it belongs
  to no single item. A report filtered by class or location leaves it out, as the income
  statement does. Past periods with such discounts will show lower sales; nothing in the
  books changed.

- **T2125: net income after CCA no longer takes off book amortization as well.** CCA is claimed
  instead of the depreciation in your books, but both were deducted, which showed too little
  income. The amounts on GIFI lines 8570 and 8670 are now added back, and the page, the PDF and
  the CSV say how much. A new expense account starts on line 9270, so if your depreciation is
  recorded there the page asks you to change its GIFI line.

- **Each Tax treatment box on a pay item now counts.** Taxable — Federal and Taxable —
  Provincial were treated as one box, as were the two Pre-tax boxes, and WCB eligible was
  ignored. Now the federal box decides federal tax and T4 box 14, the provincial box decides
  provincial or Quebec tax and RL-1 box A, and only WCB eligible items count for the workers'
  comp assessment and its report, or for CNESST in Quebec. Items left at their defaults
  calculate as before, except one: an **Expense/Advance** item was assessed for workers'
  comp although its box starts unticked, and no longer is. **If you ever changed one of these
  boxes, check the item before your next pay run**: an item taxable on one side only stops
  having the other tax withheld, and a benefit with WCB eligible ticked starts being assessed.
  Pay runs already calculated keep their figures. Run the migrations: two new columns on
  `pay_run_line_earnings` and one on `pay_run_lines`.

- **Four boxes that never did anything are gone from the pay item form:** EI insurable —
  hours, Primary earnings, Stat holiday eligible and Stat holiday payout. No pay run or slip
  ever read them.

- **One rule decides whether an organization is a registered charity.** The T3010, donation
  receipts, Settings → Tax & filing, the sidebar, the report list, the suggested deadlines and
  the AI tools now agree: an organization in Canada with a CRA registration number on file,
  and either the Charity type (whatever its legal structure) or the **Legal structure**
  Registered charity. A registered charity is told it files the T3010 only, even if it is
  incorporated. A Charity without its number on file is asked for it if the CRA has registered
  it, and told the T1044 may apply if not. Receipts on file can still be read, printed and
  voided by an organization that stops being a charity.

- **An issued donation receipt keeps the CRA registration number and city it was issued
  under.** Changing the organization's settings no longer changes what it prints. Receipts
  issued before this update print the current number and city. A receipt with no number at
  all can't be printed, unless it is void.

- **A donation receipt isn't issued when its advantage has a description but no value.** Enter
  the value, or clear the description if the donor received nothing to deduct.

- **The Statement of Operations page no longer recognizes money held for a grant.** Recognize
  it from the grant's own page, so the grant's balance stays right. If a grant's money was
  already released there or by a manual entry, delete or void that entry first: until then
  neither page recognizes more from that account.

- **Statement import asks when a file's dates could be read two ways.** A CSV or Excel file
  in which every date could be day first or month first (03/04/2026) now stops at the
  mapping step, starting from the order your organization's country uses. One date that
  settles it, anywhere in the file, and it isn't asked. The same goes for amounts like 1.250,
  which could be 1,250 or 1.25. Leave **Remember this mapping** ticked and it asks once per
  bank format. A saved mapping whose order disagrees with your country's is asked about once
  more, since older versions never showed it. A PDF has no mapping step, so the review screen
  says how its dates were read.

- **Statement import asks for the year when the dates have none.** A CSV or Excel file with
  dates like "15 Jan" takes the year from another date in the file, or asks for the last day
  of the statement, each time. A PDF with no year anywhere is read as the most recent
  statement it can be, and the review screen says so.

- **Statement import asks which amounts are money in when the file doesn't say.** That is when
  the amounts have no sign and no column tells, or when the running balance contradicts them.

- **Rows of a statement that can't be read are listed.** A row with an impossible date or an
  unreadable amount could be left out without a word, or imported with another date or amount. The
  review screen now shows each one with its row number, what the file says and what is wrong.
  Correct them in the file and import it again, or record them by hand. If no row can be
  read, you go back to the mapping step, which also has a **Number format** choice now.

- **A service charge or interest in a closed month can't be changed from the
  reconciliation until the month is reopened.** Editing it, cancelling the reconciliation or
  undoing it reverses the entry on its own date now, so a closing date on or after that date
  refuses it, as does a filed sales tax return the entry is on. Both used to go through by
  posting in the current month. Move the closing date back first. Over the REST API,
  `DELETE /bank-reconciliations/{id}` answers `422` in these cases, and so does ticking a
  line another reconciliation has cleared, or one that isn't posted, in `marked_line_ids`.

- **The QuickBooks wizard saves a file whole or not at all.** On six steps (chart of
  accounts, customers, vendors, items, open invoices and open bills), Commit saved the good
  rows of a file with a bad one in it while saying that nothing was saved. It now checks the
  whole file first and saves nothing until every row is right.

- **The fixed-asset import reads dates such as `05/11/2023` instead of refusing them.** They
  are read like those in every other import, below, and the preview shows how.

- **A copy restored next to its original starts with its schedules paused.** Restoring a
  backup on the server that still has the original made both run: recurring invoices were
  created and posted twice, and customers got the same invoices and reminders twice. The copy
  now starts with recurring invoices and bills, recurring journal entries, automatic payment
  reminders and scheduled report emails paused. The restore page, the copy's dashboard and
  the pages themselves say so, and each page has a **Turn on** button for people who can
  change the organization's settings. On a server without the original, as after a move, the
  schedules stay as they were and the restore page lists the ones that are live. The original
  counts as present when you are a member of it, or when this server made the backup with
  1.6.0 or later. Copies restored earlier keep running.

- **A restored organization does not bring the site administrator's Payroll access with
  it.** Where Payroll is off for the whole site, an administrator can switch it on for one
  organization under Site Admin → Companies. Restoring that organization's backup used to
  switch it on for the copy as well. The copy now starts with it off. An administrator can
  switch it on for a copy that needs it. Copies restored earlier are not changed.

- **The type of a transaction reads as words everywhere.** The Transactions report, the
  journal and the message that an entry belongs to another record used to print an internal
  name such as `CustomerReceipt`. They now say **Receipt**, **Bill payment** or **Payroll
  cheque**, in either language. Saved filters on the Transactions report keep working.

- **Amounts on the dashboard put the minus sign first.** A negative card showed `$-5,525`
  next to `−$252` in recent activity. Both now read `-$5,525` and `-$252`, as Insights does.

- **Dependencies updated.** `laravel/framework` 13.48.0, `laravel/passport` 13.14.0,
  `symfony/yaml` 8.2.2, `setasign/fpdi` 2.6.12,
  `resend/resend-php` 1.21.0 and Vite 8.4.4. The unused
  `@rollup/rollup-linux-x64-gnu` package is gone: Vite builds with Rolldown.

- **Settings → Currencies lists exchange rates in one scrolling box.** It has one row per
  date, newest first, and a column for each of your foreign currencies. About a week shows
  at a glance, and you scroll down for older days. The list starts with about three months
  of rates, not the latest 25; Show older rates at its foot adds more. Fetched rates for
  currencies you haven't enabled are no longer listed. A manual rate from before those dates
  still shows, under Older manual rates, and can still be removed. No migration.

- **The documentation and the getting-started manual are brought up to 1.6.0.** Every page
  under Documentation, the API guide (`docs/api-v1.md`) and the PDF manual were checked
  against the app. New sections cover Settings → Webhooks, approving an app's connect
  request, single sign-on, invitations, deadlines that no longer fit the returns you file,
  recognizing a deferred donation, and Subtotal, Discount and Payment lines on sales forms.
  The AI assistants page says which addresses may sign in (`MCP_REDIRECT_DOMAINS`) and how
  Claude Code connects with an API key. Screenshots that no longer matched the app were
  retaken, and the manual's January was run again on 1.6.0. No migration.

### Fixed

- **Pay statements break down hours and rate for each earning.** The statement printed only
  the regular hours, in small text at the top, and left out overtime, stat holiday and
  time-off hours altogether. Earnings now have Hours and Rate columns, and a payroll cheque's
  stub shows the hours too. Statements already issued show them when printed again, here or
  from the employee portal. The Hours and Pay rate options in Settings → Payroll still apply
  where the province lets you leave them out. No migration. (#510)

- **For Review: typing a decimal point in a split amount no longer shows an error.**
  Typing an amount such as "12." in the Split dialog showed an "Invalid money string"
  error (#107). An amount still being typed now counts as nothing in the running total
  until it reads as a number. **Add split** with an amount it can't read, such as
  "4o.00", now says so on that line and posts nothing. No migration.

- **A credit memo started from an invoice keeps the invoice's tax codes.** **Actions →
  Credit Memo** on an invoice put the customer's default tax code on every line the
  invoice had left untaxed, so the credit came to more than the invoice: an invoice of
  113.51 with untaxed shipping became a credit of 113.94. Lines brought in from an
  invoice now keep their tax codes, none included; a line you add yourself still takes
  the customer's default. No migration.

- **REST API: two writes at the same moment no longer look like a bad request.** When
  two requests wanted the same records at once and the database stopped one of them (a
  deadlock, or a lock it waited for too long), creating, updating or posting a document
  answered `422 posting-failed`, as if the document were at fault. It is now a `503` with
  `Retry-After`: nothing was saved, and the same request can be sent again, under the
  same `Idempotency-Key`.

- **Yukon's Canada employment credit (factor K4P) is applied from 2027.** It was missing, so
  each Yukon employee had $98.56 a year too much territorial tax withheld. Pay dates before
  2027 calculate as before.

- **Payroll uses the year's real number of pay periods from 2027.** 2027 has 53 Fridays, so
  a Friday payroll has 53 weekly pays, or 27 biweekly ones starting January 1. Withholding
  always assumed 52 or 26, which left $50 to $170 too little tax over the year in typical
  cases. The app now counts the paydays, uses the same count for the rest of the year, and
  leaves out a January 1 payday already paid on December 31. **Pay periods in the year** on
  the pay run form sets the number by hand. Salaries are still divided by 52 or 26, and pay
  dates before 2027 calculate as before. Run the migrations: two new columns on `pay_runs`.

- **CPP2 and QPP2 are charged on a small pay late in the year.** A pay at or under the basic
  exemption ($134.61 biweekly) skipped CPP2 even after the employee had passed the year's
  maximum pensionable earnings, and CPP2 has no exemption. Such a pay also counts as
  pensionable earnings now, for the year to date and for T4 box 26. Pay runs already
  calculated keep their figures.

- **REST API: contacts return `account_no` and `default_expense_account_id`.** Customers,
  vendors and employees accepted both fields but never sent them back, so an
  integration that read a contact, changed it and returned the whole record, as the
  guide says to, cleared them. Both are in every contact response now, and a new test
  compares what each API request accepts with what its resource returns so it can't
  recur. The same check found that tax returns never returned
  `excluded_journal_line_ids`; they do now. No migration.

- **REST API: a malformed list parameter is a `422`, not a server error.** A list
  called with an array where one value belongs (`?status[]=posted`, and the same for
  `search`, `sort`, `direction`, `from`, `to`, `per_page` and `updated_since`, for
  `bill_type` on bills and for `since` on the deletions feed), or with a `from` or
  `to` that isn't a date, answered `500`. It now answers `422 validation-failed`
  naming the parameter. A single value behaves as before. No migration.

- **The interactive API reference on Documentation → API renders again.** It loaded
  Redoc's `latest` bundle, which became Redoc 3. Redoc 3 ships as an ES module, so the
  page's plain script tag ran nothing and the reference stayed blank. The page now loads
  a pinned Redoc 3.3.0 as a module, which also renders the spec's new OpenAPI 3.2, and
  turns Redoc's telemetry off. No migration.

- **No more error page after the organization you last used is deleted.** Someone who
  belonged to another organization too got a server error on every Documentation page and on
  their own settings until they opened one of their organizations, and was asked to set up a
  new one when they logged in. They are now taken to another organization they belong to.
  No migration.

- **Documentation → API describes errors and retries correctly.** The page said a `429`
  carries no `Retry-After` or `X-RateLimit-*` headers (it carries both), that every error
  is a bare JSON envelope with only a message (errors are RFC 9457 problem objects with a
  stable `type`), and that the way to retry a create safely is to send your own document
  number, without a word of the `Idempotency-Key` header. It also left out the `412` an
  out-of-date `If-Match` gets, and the `403` for a key whose creator may not do something.
  No migration.

- **Discounts survive a round trip through the REST API.** Lines on invoices, credit
  memos and sales orders now accept and return their own discount (`line_discount_pct`,
  with `line_discount_cents` the amount it works out to), service date, class and
  location; invoice lines their markup; and an invoice the discount on the whole
  document (`document_discount_pct`, `document_discount_cents`). The API used to leave
  all of these out, so an invoice discounted in the web app lost its discount, and its
  total changed, when an integration read it and sent it back. A markup, an invoice's
  own discount and a sales order line's discount are percentages, as on the web forms;
  an amount sent without one is refused. An
  integration that already sent these fields had them ignored: they take effect now.
  No migration.

- **A sales order read from the REST API can be sent back as it came.** A line's
  quantity is returned as `qty_ordered` and was only accepted as `quantity`, so an item
  line sent back as read fell to a quantity of 1 (an order for 4 at 25.00 became 25.00).
  `qty_ordered` is now accepted. On sales orders and credit memos a Discount item line
  is also accepted with the negative price it is returned with. No migration.

- **The REST API refuses figures it can't work out or store, instead of failing.** A
  quantity times a unit price above 9,999,999,999.99, a line discount, markup or invoice
  discount that comes to more than 21,474,836.47, and an exchange rate that gives a
  document no home value are each a validation error naming the field. A saved exchange
  rate under 0.0001 is also read correctly on SQLite, where it used to stop the
  document posting. No migration.

- **The REST API keeps a document's lines in the order they were sent.** On an invoice,
  bill, credit memo or sales order, a line sent without a description was saved after
  the lines that had one; on a deposit, an account line was saved after the receipt
  lines. Where a Subtotal or a percentage Discount line follows the lines it works on,
  that could change its amount. No migration.

- **A refunded credit memo can't move to another customer.** Changing the customer of a
  credit memo that had been refunded, by cheque or by card, was accepted. The credit moved
  to the new customer and the refund stayed with the first, so one showed a credit and the
  other a balance owing that neither had. It is now refused, on the web form and in the
  REST API (a `422` on `contact_id`), until the refund is removed. If you have done this in
  the past, look for two customers whose balances differ by the same amount in opposite
  directions. No migration.

- **A deposit and a void at the same moment can't both go through.** On MySQL, a payment
  or sales receipt voided, or given another amount, in the instant a deposit took it could
  end up gone or changed while the deposit still held its money, and two deposits made
  together could bank the same receipt. Each now waits for the other, then works from
  what it left and is refused if that no longer fits. The same goes for editing, voiding
  or deleting a deposit while someone works on one of its receipts. No migration.

- **REST API: two requests at the same moment for one organization no longer fail.** On
  MySQL, two orders sent in the same second could both reach for the next document or
  journal entry number, and one of them was lost with an error. An organization's API
  writes now wait for each other and all go through. Other organizations' writes aren't
  part of that queue. If the record a request is
  about changes while it waits (two requests posting the same invoice, or someone saving it
  in the web app), it is stopped before anything is saved and can be sent again, instead of
  working from what the record was before. Run the migration: a new `api_write_locks`
  table, with one row for each organization that saves something (not included in
  organization backups).

- **Two people saving at the same moment no longer lose a save.** On MySQL, when two people
  of one organization saved or posted a document in the same instant, both could reach for
  the same document or journal entry number, and one of them got an error and lost the
  save. Saves in an organization now take turns, with each other and with the REST API, and
  all go through under numbers of their own. A form still shows the next number when it
  opens. If someone else has used it by the time you save, your document gets the next free
  one instead of "already been taken". A number you type yourself is never changed, and is
  still refused when it is taken. The nightly recurring and
  depreciation runs take turns too. Imports, backups, file uploads and calculating a pay
  run stay out of them, and a save in the web app waits about three seconds at most for
  its turn. Nothing
  was saved wrongly in an error like that, so a document that went missing only has to be
  entered again. An account's balance could in rare cases be left out of step with its
  ledger by two such saves: `php artisan integrity:check` lists any, and `--fix` corrects
  them. No migration of its own.

- **A list over its limit is refused at once.** A document takes at most 1,000 lines,
  but every line sent was checked before they were counted: 50,000 empty lines, a
  150 KB request to the REST API, took up to 15 seconds and 600 MB of memory to be
  refused, or ended in a server error where PHP may not use that much. The lines are
  now counted first, for every list with a limit, in the REST API and the web app. The
  message is the same, without an error for each line after it. Through the REST API,
  a tax return's `adjustments`, a Flat Rate Scheme's `rates` and the `lines` of a sales
  order fulfillment had no limit, and now take at most 1,000 as well. No migration.

- **The REST API names a document number that is too long.** Invoice, credit memo and receipt
  numbers, and the receipt number of a refund, were accepted up to 50 characters, but only 40
  fit. On MySQL a longer one was refused with "This document could not be posted." and no reason.
  It is now a `422` that names the field, and the OpenAPI spec gives the limit as 40. No migration.

- **An invoice's discount now lowers its sales tax.** 1,000.00 less 10% was charged 13% HST on
  1,000.00, so the customer paid 130.00 of tax instead of 117.00, and Box 1 of a UK VAT return
  didn't agree with Box 6. The discount is now shared over every line by value and each line's
  tax is worked out on what is left; tax sent in as charged is never reduced. Invoices saved
  before this keep their tax and total, even when edited or reposted. To correct one, open it
  and tick **Work out tax after the discount** under its totals (the API's
  `document_discount_reduces_tax`), or change its discount. That is refused on an invoice
  paid in full, because its total would drop below what was paid. For that one, or one in a
  closed or filed period, give the tax back with a credit memo: the amount of the discount
  with the invoice's tax, and a second line for the same amount with a quantity of -1 and no
  tax. The general ledger of Sales Discounts lists every discounted invoice. Run the
  migrations: `invoices` gets a `document_discount_reduces_tax` column.

- **A credit memo started from a discounted invoice gives back what was charged.** It left the
  discount out and credited the full price. Each line now comes with its share of the discount
  already taken off. A line with a markup, which was left out too, comes as a quantity of 1 at
  its final price.

- **A bill keeps its discount and its tax when it is read and sent back over the API.** Bill
  lines now return and accept `line_discount_pct`, `line_discount_cents`,
  `tax_override_cents`, `secondary_tax_override_cents`, `class_id` and `location_id`. The API
  left them out, so a bill with a discount or a typed tax amount changed its total and was
  posted again at it. **If your client already sends these fields**, they were ignored and
  take effect now.

- **An API update no longer clears what it leaves out.** Updating an invoice over the API
  wiped its customer message, ship date, ship via, FOB and tracking number, which the API
  doesn't return, and the sales rep, PO number, terms, memo and discount if the request left
  them out. On invoices, sales receipts, credit memos, sales orders and bills, a field that
  isn't in the request now keeps its value. The lines are still replaced as a whole. An item
  keeps its category the same way. **If your client clears a field by leaving it out, send
  `null`.**

- **An invoice template keeps an amount off a line.** Saving an invoice as a template dropped
  a discount held as an amount, so every invoice started from the template charged too much.
  The template now has it, and its form shows it. Run the migrations:
  `invoice_template_lines` gets a `line_discount_cents` column.

- **An invoice or bill made from an order comes to the order's total.** An invoice made from a
  sales order, or a bill made from a purchase order, left out each line's discount and its
  second tax code. It now has both, also where a tax code has been made inactive since. An
  invoice also takes the order's service dates, classes, locations, sales rep, customer message
  and shipping details. If you invoice or bill an order in parts, the parts now add up to the
  order's total to the cent, even after one of them is edited, voided or deleted. Invoices and
  bills that already exist are not changed: compare a draft made from an order before the
  upgrade with its order before you post it. `POST /sales-orders/{id}/fulfill` does the same.

- **A vendor credit takes back provincial and US sales tax from the expense.** Tax you can't
  claim back, such as BC or Saskatchewan PST, Manitoba RST or US sales tax, is part of a bill's
  cost. A vendor credit put it on the tax agency's account instead, as if you owed it, and left
  it in the expense. It now undoes the bill exactly. Credits already posted are not changed: to
  correct one, open it and choose **Save changes**. In a closed or filed period, use a journal
  entry. The general ledger of PST Payable (or your sales tax account) shows which vendor
  credits posted there.

- **An AI assistant's preview of an invoice or bill is what gets saved.** The preview could
  be a cent off and left out the tax and the total. It now shows the tax and total that
  confirming saves, in the customer's or vendor's currency, and confirming is refused if the
  total or the currency has changed since. A bill can only be proposed for a vendor and an
  invoice for a customer, a name that matches several contacts asks which one, and an unknown
  tax code is refused instead of left out.

- **New Canadian organizations start with Nova Scotia HST at 14%.** They were given a 15%
  code, although the rate has been 14% since April 1, 2025. Invoices already charged 15% are
  not changed. If you charged 15% after that date, edit the invoice and choose a 14% code, or
  give the difference back with a credit memo.

- **A copied chart of accounts no longer gets the wrong province's tax.** Copying a British
  Columbia organization's chart into a Manitoba one put Manitoba's agency and RST code on the
  copied PST Payable account. A provincial tax account (2210) that was for another province's
  tax now comes over without an agency or code; add your own province's under Settings → Lists
  → Tax codes. Copying within a province still sets up its agency and code, whatever the account
  is called. Organizations already created with the wrong agency are not changed.

- **The Airy invoice layout prints the tax rate that was charged.** When a tax code's name
  still showed an old rate, such as "PST (7%)" on a code that charges 8%, the Airy layout
  printed only the name. It now prints the real rate beside it, as the classic layout and the
  other documents do.

- **The AI assistant gives Quebec's QST rate as 9.975%.** Reading an invoice, it said 9.97%.
  The tax amounts were right.

- **A filed sales tax return now also holds against journal entries.** An entry with a line
  that uses the agency's tax code, or a line on its tax payable account, can't be posted,
  edited, moved, voided or deleted on a date inside the filed period. This applies to the
  journal, the API, the assistant, recurring entries, accrual reversals and imports. Entries
  that don't touch that tax are not affected. To pay the agency on a date in that period, use
  Record payment on the return.

- **Taking the tax off a posted document in a filed period is refused.** The check looked
  only at the tax left after the edit. It now looks at the tax before it too, on invoices,
  sales receipts, credit memos, bills, vendor credits, cheques and deposits, including codes
  that charge nothing, such as zero-rated.

- **Voiding an entry gives back what the filed return claimed for it**, in the period of the
  void, even if the line would be read differently today.

- **Two returns that share a single day can no longer both be filed** for the same agency on
  an SQLite database.

- **A return filed or voided by somebody else can't be overwritten** from a page opened while
  it was still a draft.

- **Filed, posted, voided and completed times use the organization's time zone** on tax
  returns, tax payments and bank reconciliations, including the reconciliation's PDF and
  CSV. They were shown in UTC.

- **Deleting a voided payment no longer brings a voided invoice or bill back.** One that the
  payment had been applied to showed as open again, though the ledger was right. If that
  happened to you, `integrity:check` now says so and `--fix` marks it void again. The QuickBooks
  full-history import no longer applies payments to voided or draft documents either.

- **An invoice or bill closed with "Close settled balance" opens again when the credit behind
  it goes.** Until now that happened when a credit memo or vendor credit was voided, when a
  credit was refunded, and when a credit memo, vendor credit or payment was deleted. Editing a
  credit memo or vendor credit down, voiding an unapplied payment, applying that payment to
  another document, or editing, voiding, reversing or deleting a write-off entry left the
  invoice or bill marked paid while the ledger said money was owed. Now each of these opens it,
  in any currency, by exactly the credit that is missing, the newest first when several were
  closed, and its audit trail names the entry that did it. A new charge never opens one.
  Documents an earlier version left closed stay as they are: `integrity:check` lists them.

- **"Close settled balance" keeps currencies apart.** Credit in one currency no longer closes an
  invoice or bill in another, nor does what is owed in another currency open one again.

- **"Close settled balance" no longer counts an invoice or bill dated ahead as settled.** One
  dated after today was on the document side of the comparison but not on the ledger side, so
  it could be closed though nobody had paid it.

- **Customer and vendor balances follow the ledger, whatever changes it.** The balance in the
  Customers and Vendors lists, the contact list reports, the insights and the MCP tools
  stayed as it was after a journal entry on Accounts Receivable or Accounts Payable was
  posted, edited or voided, after an expense line coded to Accounts Payable, and after a
  full-history QuickBooks import. When a posted invoice, credit memo, bill or vendor credit
  was moved to another customer or vendor, both showed the amount. All of these are now
  brought up to date in the same save. Reports read from the ledger, such as aging and
  statements, were right all along. The upgrade corrects the balances already stored.

- **A foreign-currency prepayment applied to a new invoice books its exchange gain or
  loss.** With **Auto-apply customer credits on invoice post** on, the payment was applied
  but the difference between its rate and the invoice's was never booked, so a
  home-currency amount stayed on the foreign receivable with nothing owing. It now posts to
  Exchange Gain or Loss in the payment's own entry, as it does when you apply the payment
  yourself, and voiding or editing the payment takes it back out. Only payments in the
  invoice's currency are used, and one dated in a closed period stays on the customer's
  account unless it has the invoice's rate. For payments applied before this release, run a
  period-end revaluation. Saving such a payment again after that books its difference a
  second time, until the next revaluation corrects it.

- **Paying a foreign invoice or bill in parts clears it to the cent.** Each payment rounded
  by itself, so a cent or more could stay on the foreign receivable or payable after the
  last one. The last payment now clears what is left, and the difference goes to Exchange
  Gain or Loss. Run the migration: a nullable `home_amount_cents` column on
  `receipt_applications` and `bill_payment_applications`.

- **Revaluation clears what settled foreign balances left behind.** It skipped an account at
  zero in its own currency, so leftover home-currency cents on a foreign receivable,
  payable, bank or credit-card account never went away. **Settings → Currencies → Run
  revaluation** now moves them to Exchange Gain or Loss, customer by customer and vendor by
  vendor, dated the As of date and not reversed the next day. A customer or vendor who still
  had an invoice or bill to settle on that date is estimated and reversed as before, even if
  it has been settled since. An amount recorded without its foreign amount, such as a
  home-currency cheque, is left alone because it may be a real balance, unless it is a
  journal entry that took off part of what a settled customer or vendor had left.

- **Running a revaluation in a closed period no longer ends in an error page.** The page
  says the period is closed, and someone allowed to change a closed period can confirm and
  run it anyway, as on other forms.

- **When the exchange-rate service is down, you can type the rate.** An outage, a timeout or
  a currency the service doesn't publish ended in an error page, and stopped an
  organization's recurring documents for the day. You now get the usual "No exchange rate
  available" message. Over the API it is a `422` that names the two currencies and the date,
  and a recurring invoice with no rate is left as a draft.

- **A bill's stock is worth exactly what the bill cost.** The cost of each unit was rounded
  to the cent first, so 3 units for $10.00 were worth $9.99, and 1,000 screws at $0.50 plus
  7% PST were $5.00 off. Stock now keeps the exact amount posted to the inventory account, so
  selling everything takes the account to zero. The unit cost shown is still rounded. Stock
  received before this version keeps the value it was given, and a difference it left stays in
  the account until you correct it with a journal entry.

- **A posted bill can be edited after some of its stock was sold.** Under FIFO every change was
  refused, even to the memo. A change that leaves the items, quantities and costs alone now
  saves, and leaves the stock alone. So does one that only moves a foreign bill's converted
  cost by a few cents, such as adding a fee. Changing what the bill brought in is still
  refused under FIFO once any of it is sold, with a message that says how much.

- **Correcting the price of a bill whose stock was partly sold gives the right cost under
  weighted average.** Receiving 10 at $10.00, selling 5 and correcting the price to $12.00 left
  the other 5 at $24.00 each. They are now worth $12.00, and the $2.00 more that each sold unit
  cost goes to cost of goods sold, on the bill's own journal entry. The result is the same in
  whichever order bills are corrected and voided, and stock is never worth less than nothing.

- **With nothing left of an item, its stock is worth nothing.** Under weighted average, an
  edit in an older version could leave a distorted average behind, and the next purchase was
  averaged with it. What the stock on hand is worth now comes from what was paid for it.

- **A stock adjustment can take out the last units whatever they are worth.** With no value
  left on the item, the adjustment was refused as unbalanced.

- **Correcting a memo keeps the accounts a document was posted to.** After an item's inventory
  or cost of goods sold account had changed, or the item was no longer tracked, saving an old
  bill or sale moved its amounts to other accounts, or failed. An item that stops being
  tracked now keeps its accounts.

- **Editing a document from before an item was tracked leaves the item's stock alone.**
  Correcting a memo on such a bill added its units to stock and moved their cost out of the
  expense account. On a sale it was refused, or booked a cost of goods sold.

- **Two sales saved at the same moment can't both sell the last unit under weighted average.**
  The second one now waits for the first and is refused if nothing is left.

- **Voiding a sale that had been edited returns its stock once.** Under FIFO an invoice or a
  sales receipt edited after posting gave its stock back twice when it was voided. Stock
  already returned twice is not corrected for you: count it, and record a stock adjustment.

- **Editing a sale no longer changes its cost unless what was sold changes.** Under weighted
  average, correcting a memo on a posted invoice or sales receipt booked its stock again at
  today's average cost.

- **An item with stock on hand can't stop being tracked.** Changing its type to one that isn't
  tracked left the value of its stock in the inventory account for good. It is refused, in the
  app and the API, until its stock is zero. An API update that leaves out
  `inventory_asset_account_id` and `cogs_account_id` now keeps the item's accounts.

- **An edit that can't be posted changes nothing.** Saving a posted document from the web
  app wrote the document first and its journal entry second. When the second step was
  refused (a closed period, a filed sales tax period, a total of zero, not enough stock),
  the document kept the edit while the books kept the old amounts. Invoices, sales receipts,
  credit memos, bills, vendor credits, reimbursements and journal entries were affected. Both
  are now saved together or not at all: the form keeps what you typed and says why, and after
  you unlock a closed period the same save goes through whole. Files you attach to a bill or
  expense are stored only once the save is. **For older records:** a document left different
  from its journal entry stays as it is. Open it, check it and save it again to bring the two
  together.

- **A stock adjustment that can't be posted no longer leaves a draft behind.** Saving one into a
  closed period showed an error page and left an unposted adjustment in the list. The dialog
  now stays open with the reason, and offers to unlock a closed period as other forms do.
  Unposted adjustments left earlier can be deleted from the list.

- **Editing a bill payment keeps what it left on account.** A payment can be larger than the
  bills it pays when it was recorded through the REST API or imported from QuickBooks. Opening
  one under **Bill payments** and saving it, even unchanged, cut it down to the part that was
  applied: the bank entry shrank and the vendor's credit disappeared, without a message. The
  form now shows the payment's amount and how much of it is left on account, and changing the
  Apply column only moves money between the two. A payment that names the same bill twice is
  no longer cut to the last of them, and a customer payment that names an invoice twice keeps
  both amounts applied. **For older records:** a payment already cut down stays as it is, and
  shows up as smaller than the bank's when you reconcile. To restore one, update it through the
  REST API with its full amount, or record the missing part as a cheque coded to Accounts
  Payable for that vendor.

- **A paid bill can't be edited below its payments.** The web app and the REST API accepted a
  lower total, which left more applied to the bill than it came to. It is now refused, as it
  already was for invoices: reduce the amount applied on the payment first, or enter a vendor
  credit. This includes employee reimbursements and bills imported from QuickBooks. A bill that
  is already below its payments can still be edited, but not to a lower total.

- **An unpaid invoice edited to less than zero gets the right message.** The edit was refused
  because "Receipts have already applied 0.00 to this invoice", though nothing had been paid. It
  now says that the invoice has no lines or a zero total.

- **Invoices and bills made from an order keep their place on it.** Saving such an invoice from
  the invoice form, or updating it through the REST API, dropped the link between its lines and
  the order's, so the order showed the goods as still to invoice and could be invoiced twice.
  Bills made from purchase orders did the same. The links are now kept; a line you remove, or
  change to another item, goes back on order. **For older orders:** links already lost are not
  restored, so check the invoices or bills listed on an order before you bill it again.

- **Voiding an invoice frees the hours billed on it.** Hours from time tracking stayed marked as
  billed after the invoice was voided, so they could be neither billed again nor edited. They
  are billable again now, as they already were when the invoice was deleted. Hours on an invoice
  voided before this version stay marked: delete that voided invoice to free them.

- **One recurring document that can't be posted no longer stops the others.** An invoice the books
  refused, because an item was out of stock or a tax period was filed, ended the night's run for
  the whole organization, and it failed again every night. Now that invoice stays a draft and the
  schedule shows Needs attention, with the reason and how many are waiting, until you post or
  delete the last of them. If a draft can't be created at all, the schedule is paused instead. The
  owners get one email about it, and every other schedule carries on. Recurring journal entries
  work the same way. Schedules that were held back create what they missed, with the original
  dates, on the first run after you upgrade.

- **An invoice a schedule posts after its due date starts at the first overdue reminder.** When a
  schedule caught up on missed dates, the customer could get a final notice the same morning for an
  invoice they had never seen. Its reminders now count from the day it was posted. A schedule that
  emails its invoices sends only the newest one that posted. The others reach the customer with
  their first reminder, which attaches the invoice, if payment reminders are on for that customer.
  If they are off, send those invoices yourself.

- **A deleted recurring schedule stops creating documents.** It used to go on creating them after
  it was deleted. Check for drafts or posted invoices you did not expect from a schedule you
  deleted.

- **Recurring documents and payment reminders follow your organization's own calendar day.** East
  of UTC, which includes the United Kingdom in summer, they went out a day late. An estimate or a
  membership is also good through the whole of its last day; west of UTC it ended a day early.

- **Customers are never asked for more than they owe.** The portal's Total due, its card payment
  and payment reminders ignored credit on the customer's account, such as a credit memo or a
  payment not yet applied to an invoice. They now take it off, currency by currency, and a customer
  whose credit covers everything gets no reminder.

- **Customer emails and portal pages show the right currency.** Invoice emails, reminders, estimate
  emails and receipts labelled a foreign-currency amount with your home currency's code. They now
  use the document's own currency, and so do the portal's invoice and estimate pages and the
  estimate PDF.

- **A payment schedule whose percentages add up to exactly 100% is accepted.** Some combinations,
  such as 41.06%, 52.4% and 6.54%, were refused as more than the invoice total, or left the
  schedule a cent short.

- **A journal entry can be taken out of the books only once.** A draft made with **Reverse**
  still posted after its original had been voided, or after another reversal of it was posted,
  and an entry with a posted reversal could still be voided. Each took the amount out twice.
  All of these are now refused, on the page and over the API, and Reverse is no longer offered
  on an entry that has been reversed. To undo a reversal, void the reversal itself. Entries
  reversed twice before are not changed: look for two entries that reverse the same one, and
  void the extra.

- **An entry with a long number can be voided.** The reversing entry is numbered after the
  entry, and past 21 characters the result was longer than the database allows, so the void
  failed. Long numbers are now cut to fit and stay unique. The same goes for the next number
  offered on a document, and for the numbers a QuickBooks import makes up.

- **Recurring journal entries keep the fund.** Memorizing an entry, or saving a schedule,
  dropped the fund from every line, so the drafts it made had none. It now goes from the entry
  to the schedule to each draft, as the class, location and contact already did. Schedules
  saved before have no fund: open each one and choose it.

- **An asset corrected partway through its life is depreciated to the right total.** After its
  cost, salvage value or useful life was changed, the months to come were worked out as if the
  asset had started over, so the total came to too much or too little. What is left to
  depreciate is now spread over the months still to come. Entries already drafted or posted
  keep their amounts, months in a closed period count at the amount the page says to record by
  hand, and an asset nobody corrected keeps its schedule to the cent. When no months are left
  to take the difference, the asset's page says how much to record yourself.

- **A deleted asset no longer depreciates.** The nightly run went on drafting its months, so
  **check your "Monthly depreciation" drafts before you post them**, and the ones you have
  posted. Each pair of lines starts with the number and name of its asset: take out the pair of
  an asset that is no longer under Accounting → Fixed assets, or delete the draft if it has no
  other. One already posted can be edited the same way.

- **Depreciation is drafted once the month has ended where you are.** West of UTC, which is
  all of Canada and the United States, a month was drafted on its last day instead of the day
  after.

- **A sales receipt, its refund and an expense post to the fund on their lines.** The fund was
  saved on the line but left off the journal entry, so fund balances and fund reports missed
  it. The income or expense now posts to it, and so does the cost of a tracked item. Entries
  already posted are not changed: a sales receipt gets its fund when it is next edited and
  saved, and an expense has to be voided and entered again. A refund takes its amount out of
  the fund only if the sale went into it. If a receipt already has a refund when you edit it,
  save the refund's credit memo again too.

- **An amount too large to record is an error on its field.** It used to stop the page with a
  server error. The largest amount is 9,999,999,999,999.99, and the calculator in amount
  fields shows Error past it. One line of an invoice, bill or other document can come to
  9,999,999,999.99, as over the API, and the form says so on the line.

- **Two people voiding or reissuing one donation receipt at once cancel it once.** Each could
  get a corrected receipt of their own. The second person now gets a message.

- **Reports count foreign-currency sales and purchases in home currency.** The sales and
  purchases reports, Open Invoices, Open Bills and the cash-flow forecast added US dollars
  to Canadian dollars as if they were the same. Each invoice, bill, credit, receipt and
  expense now counts at the exchange rate saved on it, and the totals match the ledger to
  the cent. These reports and their Excel and PDF copies say **Amounts in CAD** (or your
  home currency) when you use more than one currency, and Open Invoices and Open Bills also
  show what is owed in the customer's or vendor's own currency. Only the reports change;
  the books were right.

- **No more credit a customer or vendor doesn't have.** Open Invoices, Open Bills, Receive
  payment and Pay bills compared a foreign balance with a home-currency one, and could
  show the difference as available credit. They now compare like with like.

- **More screens no longer mix currencies.** The dashboard's recent transactions, an
  invoice's credit-limit check, membership dues and revenue, and the cost filled in for a
  new asset use home currency. Pay bills in a batch shows a total for each currency. Open
  Purchase Orders, Voided/Deleted Transactions and a member's invoices name the currency
  of a foreign amount. If you recorded an asset from a foreign bill or cheque, check its
  cost.

- **T4A and 1099 totals are right for a cheque moved from a foreign to a home-currency bank
  account.** The slip kept the amount converted for the old account. If you moved a posted
  cheque to a contractor that way, check the slips you have filed.

- **An aging report for a past date shows what was owed that day, by due date.** A/R Aging
  and A/P Aging put an invoice or bill that has been paid since then under Current, however
  overdue it was, and Open Invoices and Open Bills left it out. Each document's balance is
  now worked out for the date you pick, from the payments, credits and voids dated on or
  before it, and the total still matches Accounts Receivable or Accounts Payable on the
  balance sheet. A document in another currency counts at the rate saved on it. The
  open-invoices statement and the API's `ar-aging` and `ap-aging` follow the same rule.
  Reports as of today don't change, unless a payment is dated ahead: its invoice or bill
  stays open until that day. Past-date agings you saved or printed may differ from a new
  copy; nothing in the books changed.

- **The cash-basis income statement takes discounts off and counts each credit once.** It
  left out a discount on a whole invoice, so income was too high. When a credit memo or
  vendor credit settled an invoice or bill, the credit was counted but the invoice or bill
  was not. Sales tax you can't claim back on a bill was missing too. Once every document is
  settled, net income is now the same on the cash basis as on the accrual basis. Voiding a
  payment took its income or expense out of the year it was received or paid in; it now
  comes off at the date of the void, and the earlier year stays as you reported it. If you
  used cash-basis figures for a period with any of these, run the report again.

- **On SQLite, reports include the first and the last day of the period.** The income
  statement, cash flow, general ledger, budgets, customer and vendor statements and the
  year-end reports built on them (T3010, GIFI, T2125 and others) left out entries dated on
  the first day. The sales and purchases reports, T4A and 1099 totals left out documents of
  an imported QuickBooks history dated on the last day. If you have filed T4A or 1099 slips
  from such a history, check them. MySQL installs were not affected.

- **On SQLite, the all-accounts General Ledger export lists each entry once.** With more
  than 300 entries it could repeat some, and with 300 or more on one day it might never
  finish. The totals at the top were right.

- **The fiscal year changes at midnight where the organization is.** Away from UTC, the
  year-to-date figures moved to the new year some hours early or late. In Vancouver, the
  chart of accounts showed the new year's zero balances from the afternoon of the last day.
  The fiscal quarter in the report date choices had the same problem.

- **An invoice due today is not overdue.** The overdue-receivables insight counted it as
  late for organizations away from UTC, and the open-invoices statement could show it one
  day late. East of UTC, that insight also gave the oldest invoice a day too few, and the
  record-month insight could miss a record.

- **The dashboard's cash flow chart shows six different months.** On the 29th, 30th or 31st
  a shorter month could be missing and another shown twice.

- **Creating a combined report group with organizations whose Reports you can't open shows
  a message.** It ended in an error page. No group was created then, and none is now.

- **T2125: the first-year CCA follows the rules in force.** The schedule allowed CCA on only half
  the cost of every addition. The accelerated investment incentive suspends that rule for
  property acquired since November 21, 2018, and the law passed in March 2026 raised the
  first-year amount again for property acquired after 2024. A $1,000 desk (Class 8) put in
  service in 2026 now gives $300 of CCA instead of $100, and computers (Class 50), Class 12 and
  manufacturing equipment (Class 53) are deducted in full. Each asset follows its own acquired
  date, in-service date and class, up to the end of 2033, and older additions keep the half-year
  rule. A new Base amount for CCA column shows what the rate applies to. Manufacturing
  equipment acquired after 2025 moves to Class 43, as the CRA requires: keep it in a category set
  to Class 53. If you have filed a return for an earlier year, the page can now show a
  different amount of CCA for that year than you claimed, usually more. What you filed does not change: enter the opening UCC from
  that return, and ask your accountant before you amend it.

- **T2125: the schedule says what to check before you use it, and prorates a short year.** If
  your business started or ended during the year, the CRA allows only part of the CCA: the claim
  × the days in business ÷ 365. LineLedger doesn't know the day you started, so the usual
  12-month period shows the full amount with a warning. Choose a period shorter than 12 months,
  such as June 1 to December 31, and the most you can claim is shown under each figure. The
  warning also covers property bought from a relative, personal use, property you sold,
  recapture, terminal losses, the cost limit for a passenger vehicle, and Bill C-43, which was
  not yet law in December 2026. It is on the page, the PDF and the CSV.

- **T2125: the CCA schedule uses the fiscal period shown.** It read the calendar year the period
  ends in, so an April-to-March business counted assets put in service after its year had ended
  and missed those from its first nine months. Additions now come from the period on the report,
  and choosing another year shows that year's opening UCC. Check the period before you print an
  older schedule again: the figures may differ for a fiscal year that is not the calendar year.

- **T2125: the opening UCC is checked before it is saved.** Text that isn't an amount was saved as
  zero, "12,500.00" as $12.00, and a negative amount was accepted, each with a message saying it was
  saved. The opening UCC for Class 10.1 and Class 14.1 could not be saved at all. Amounts are
  now read as they are elsewhere, and an invalid one shows an error and changes nothing.
  Compare the opening UCC of each class with last year's return, above all for Classes 10.1 and
  14.1: LineLedger can't tell which saved figures were wrong.

- **An employee who worked in two provinces gets a T4 for each.** They got one T4, with their
  current province in box 10. Slips now follow the province on each posted pay run, as the CRA
  asks: after a move from Ontario to Quebec, one T4 has the Ontario pay and CPP, the other the
  Quebec pay and QPP, and the RL-1 covers the Quebec pay only. This applies to the T4 page, PDFs,
  CSV, summary, CRA XML and the employee portal, which gives both slips in one PDF. A year
  already finalized keeps its slips, and the T4 page says when they need correcting: if you
  haven't filed them, unlock and finalize again; if you have, send the CRA amended or additional
  slips. Run the migrations: a new column on `payroll_slip_filing_lines`.

- **CPP and QPP share one yearly maximum when an employee moves to or from Quebec.** Each plan
  had its own, so an employee earning $78,000 who moved to Quebec in April paid $214 too much. What
  was withheld for the other plan now counts, converted at the ratio of the two rates, as the CRA and
  Revenu Québec require; CPP2 and QPP2 count the same way. Posted pay runs don't change: the next
  ones withhold only what is left, and an employee who already paid too much gets it back on
  their tax return.

- **EI stops at the right maximum after a move to or from Quebec.** It stopped at the new
  province's maximum premium, which is lower in Quebec, so an employee earning $78,000 who moved in
  April paid $69 too little to Quebec and $69 too much from Quebec. The maximum now follows where
  the year's first insurable earnings were paid, each at its own rate, as the CRA's formulas say. The
  employer's share follows. Posted pay runs don't change: the next ones catch up or stop.

- **The CRA XML no longer marks an employee exempt for a year they paid into the plan.** The
  CPP/QPP, EI and PPIP exempt codes followed today's payroll setup, even when the exemption was
  turned on partway through the year. Moving an employee to or from Quebec also keeps their
  CPT30 date and QPIP exemption, which the year's slips still need.

- **T4 box 26 and RL-1 box G count small pays from earlier releases.** A pay at or under the
  period's CPP exemption was stored without pensionable earnings, so the slip left it out. Slips
  now add it back. The posted pay runs don't change.

- **Pay statements show year-to-date amounts as of their own pay date.** Printing an older
  statement again counted the pay runs after it. Two runs on one pay date count in the order
  they were made.

- **QPP stops on January 1 after the year an employee turns 72.** It was deducted with no upper
  age. If you paid a Quebec employee past that age, ask Revenu Québec to refund the employer's
  share, and correct or refund the employee's before you issue the RL-1. Posted pay runs don't
  change.

- **Cash pay marked as not taxable is left out of T4 box 14 and RL-1 box A.** No tax was withheld
  on it, but the slips still reported it as income.

- **Donation receipts, donations, grants and memberships keep their amounts when edited.** The
  forms filled amounts in as "CA$50.00", which they could not read back. Editing a draft
  receipt set its advantage to zero, so it could be issued for too much; editing a member
  removed their dues override; editing a membership level set its dues to zero; and donations,
  receipts, grants and Recognize revenue refused to save until the amount was typed again.
  Amounts are now filled in plainly, and one that can't be read is an error on its field.
  **Check your records:** receipts already issued are not changed. Use the new Advantage has no
  value filter, compare each with your own records, and reissue any that state too much. A lost
  dues override or level amount can't be found again by LineLedger: look for members and levels
  whose dues are not what you expect.

- **A non-profit that registers as a charity later can use the T3010 and issue receipts.**
  Settings → Tax & filing said it files the T3010, but the report and the receipts refused it,
  because its organization type is set once and wasn't Charity.

- **A deferred contribution can't be recognized twice.** A release dated before an earlier one,
  or the same grant released on its own page and on the Statement of Operations page, could take
  the deferred account below zero and count the revenue twice. Both now check the account on
  that date and every later one. Entries already posted are not changed: a deferred account
  with a balance below zero on the Statement of Financial Position is the sign of one.

- **A replacement donation receipt prints the number of the receipt it replaces**, as the CRA
  requires. So do replacement receipts issued before, when they are printed again.

- **Donation receipts print where they were issued and the whole address.** The place of issue
  and the second address line of the charity and the donor were missing.

- **UK and other day-first statements import on the right dates.** A CSV whose first rows fell
  on days 1 to 12 was read month first, and 15/03/2026 became 3 March 2027. A PDF could mix
  both orders, and one that closes in January put its December rows in the wrong year.
  Statements already imported keep their dates: where they are wrong, use **Undo import** and
  import the file again.

- **Bank files with accented names import.** A CSV or OFX file saved as Windows-1252, common
  with Excel and banks in Quebec, stopped with a server error when a payee had an accent.
  Files in UTF-16 are read too, and an Excel file that is damaged or isn't one says so instead
  of showing an error page.

- **DR and CR next to an amount are read as signs.** "45.00DR" without a space came in as a
  deposit, and an overdrawn balance such as "50.00DR" gave a PDF's transactions wrong
  amounts. The same goes for "OD", "Dr.", a minus sign after the amount, "-£45.00" and the
  longer minus sign some banks print.

- **Files with a Debit or Credit column get the right signs.** Some banks, such as Capital One
  360, print every amount without a sign and say Debit or Credit in another column. That
  column is now read, in English and French, and you can pick it in the mapping step.

- **PDF statements that print the balance or the date once a day are read.** A row's amount
  could be taken for its balance, and rows without their own date were left out. Rows are now
  checked against the next printed balance, and the ones that don't add up to it are listed as
  unreadable. A bank statement with no opening balance, no running balance and no signs gives
  nothing to check against, so look those over.

- **Files without headings keep their first transaction.** It was taken for the headings. The
  mapping step now shows each column's number and first value.

- **Opening and closing balance rows are no longer imported as transactions** when the file
  gives them a date and an amount.

- **More ways of writing a date are read,** such as 2026-Jan-15, Jan-15-26 and 15/Jan/2026.

- **The review screen lists transactions in the file's order.**

- **Credit card statements keep charges and payments apart.** The mapping step now takes its
  suggestion from the balance owed, so a month with more refunds than purchases isn't
  suggested the wrong way round, and the reconciliation opens with what is owed as a negative
  balance, as the books carry it. PDF card statements, which have no such question, imported
  every charge as a payment; their plain amounts are now charges, and those with CR or a minus
  are payments. Check card statements you imported from a PDF: where the signs are wrong, use
  **Undo import** and import the file again.

- **Amounts with a decimal comma are read in every format.** An OFX file with "-45,00" came in
  as 4,500.00, and a CSV in which every amount was over a thousand ("-1.250,00") as 12.50. PDFs
  with decimal commas are read too.

- **A newest-first bank file no longer comes in with its signs reversed.** When two
  transactions in a row had the same amount, the running balance was taken as proof that
  withdrawals were positive, and every line was turned round. The closing balance of such a
  file is also the one after the last transaction of the day, not the first.

- **Two identical transactions on one bank statement are both imported.** Two coffees of the
  same amount on the same day look alike in a CSV, Excel or PDF statement, and the second
  was marked "Already imported" and left out of the books. The app now counts them, so both
  come in, and importing the file again, or one that overlaps it, still recognizes every one.
  If an earlier import skipped one, import the same file again: the missing transaction
  comes up to be added, and the rest are skipped. If you entered it by hand since, skip it.

- **A transaction on two overlapping statements is recorded once, whichever is imported
  first.** With both statements waiting for review, importing one and then the other posted
  the shared transaction twice. Each line is now compared with the account's other statements
  when the file is uploaded, again when it is imported, and when it is added from
  **For Review**. One that another statement already brought in is skipped, and the app says
  how many were. That includes a statement imported again in another format, such as OFX
  after CSV, as long as both show the transaction on the same date.

- **The app asks when it can't tell whether two statements show the same transaction.** Two
  files of one kind, such as two CSVs, can have a transaction of the same date and amount
  with a different description: the bank changed it, or it is a second purchase. The line
  comes up as a **Possible match** with the entry the other statement has. Confirm it to skip
  the line, or choose **Not a match**, now also on the import screen, to add it.

- **An entry in the books is matched to one statement line.** A second charge of the same
  amount could be matched to an entry an earlier statement already had, or two lines of one
  statement could be offered the same entry, so the second charge was never recorded. Each
  entry now goes to one line, the closest in date. A payment recorded after the import is
  offered to the closest line too. If the entry was voided, changed to another amount or taken
  while a statement waited, the line takes another entry of its date and amount, or the import
  stops and asks about it when there is none.

- **Editing an entry keeps it matched to its bank statement line.** Saving a journal entry,
  payment, deposit or cheque again, even to correct its memo, cut it off from the statement
  line it was matched to, and the next charge of the same amount could be matched to it and
  never recorded. The match now stays, as long as the entry is for the same amount on the
  same bank account. Matches lost before are found again by date and amount the next time a
  statement is uploaded or **For Review** is opened.

- **A statement left waiting no longer ticks what another reconciliation has cleared.** If
  you reconciled the month by hand and imported its statement later, its transactions were
  counted a second time, and completing that reconciliation took them from the first one. A
  reconciliation now counts only its own lines. Reconciliations already completed are not
  changed.

- **Correcting a reconciliation's service charge or interest keeps it in the statement's
  month.** The old entry was reversed on the day you made the correction, so the statement's
  month showed both the old charge and the new one, and the month of the correction a credit.
  The same happened on cancelling or undoing a reconciliation. The reversal now takes the
  entry's own date. Reversals already posted stay where they are: look for "Edit
  reconciliation", "Cancel reconciliation" or "Undo reconciliation" in the journal, dated in
  another month than the entry they reverse.

- **Suggested transfers pair the closest dates.** In **For Review**, a withdrawal from a few
  days earlier could be paired with a deposit that another withdrawal of the same amount
  matched to the day, so a bill could be recorded as a credit card payment.

- **A statement can be imported after some of its lines were added in For Review.** The
  import stopped with "This transaction has already been added to your books." and could not
  be finished. Those lines are now ticked on the reconciliation with the rest.

- **CSV imports read amounts the way the spreadsheet wrote them.** `1234,56` came in as
  123,456.00 and `1.234,56` as 1.23. The migration wizard, the Opening balances workspace and
  the item import now read decimal commas, spaces and points between thousands, brackets, a
  minus sign on either side and `$`, `£` or `€`. When `1,234` could mean two things, the other
  figures in the file settle it. Opening balances brought in from such a file before this
  release are still in your books as they were read: compare them with the old system and
  import or enter them again where they differ.

- **An amount that can't be read is an error on its row, never zero.** An opening trial
  balance with `(2,350.00)` or a typing error in a cell skipped that row without a word and
  removed the balance the account already had. The same cell made a fixed asset's accumulated
  depreciation, an item's price or a transaction in a QuickBooks history zero. Each is now
  named in the preview and nothing is changed. A history import still brings in the other
  transactions, and its Review step lists the ones it left out.

- **The inventory import reads a quantity of `1,200` as 1,200, not 1.** Useful life, reorder
  points and discount percentages are read the same careful way: "5 years" is an error, not
  5 months.

- **Dates in CSV imports follow the file and your country, and the preview writes them out.**
  `05/03/2026` was read as May 3, also in the United Kingdom, and February 30 became March 2.
  The order is now taken from the other dates in the file. If none settles it, dates with
  slashes follow your country and dates with dashes or points are read day first, with a
  warning in the preview. A date that doesn't exist is an error. This covers outstanding
  cheques, deposits in transit, fixed assets, open invoices and bills, and QuickBooks
  histories.

- **Importing a QuickBooks history again no longer posts it twice.** Transactions were
  recognized by the date as the file wrote it, so the same history saved again by Excel was
  added a second time. They are now recognized by the date itself, including those an earlier
  version imported, and the preview shows which will be skipped. If the books seem to hold
  the history with other dates or amounts, the import stops and asks first. A history that
  was imported with wrong dates or amounts stays as it is: abandon that migration, which
  removes the imported history, before you import the corrected file.

- **Choosing another history file replaces the first one.** It was added to it, so a
  corrected file was imported together with the one it corrected. Choose all the files of a
  history at once.

- **Identical transactions in a QuickBooks history are all imported.** Without the Trans #
  column, two transactions with the same type, number, date, accounts and amounts were taken
  for one, such as two coffees on one day. Each now goes in, and files that overlap are
  still matched one for one. Histories imported earlier may lack the second one: import the
  same file again, and the preview says how many it adds.

- **A QuickBooks item list is imported without the rows LineLedger has no item for.** Sales
  tax items and groups and fixed assets are left out and named in the preview. So are items
  with a percentage for their price, such as a surcharge, which came in with a price of
  zero. Discounts still keep their percentage.

- **Files saved by Excel work in every import.** Plain "CSV" (accented names) and
  "CSV UTF-8" (the first column) were misread by the template imports of the wizard and by the
  Opening balances imports, so "Café Montréal" was not found. Row numbers in messages now
  also count blank rows, so they match the spreadsheet.

- **An amount typed with a decimal comma is read as it was meant.** `50,00` in an amount field
  was read as 5,000.00, because every comma was taken for a thousands separator. `50,00`,
  `1234,56`, `1 234,56` and `1.234,56` are now read with their cents, also inside a
  calculation in the field and when pasted into the calculator. `1,234` is still one thousand
  two hundred thirty-four. A comma that separates neither thousands nor cents, such as
  `1,234,56`, is refused instead of guessed at. Amounts already saved are not changed: if you
  type amounts with a comma, check for ones a hundred times too large.

- **Deleting an organization's logo no longer deletes one that another organization still
  uses.** Copies restored before 1.5.0 share their original's logo file. Permanently
  deleting such a copy, or removing or replacing its logo, took the original's logo away
  too. A file another organization still uses is now kept, and goes with the last one.

- **Permanently deleting an organization also deletes the backup it was restored from.** A
  backup uploaded for a restore is normally deleted as soon as the restore finishes. If
  that file was still on the server, the purge left it there, with the organization's whole
  books in it. Uploads left by failed or abandoned restores are still deleted after 7 days
  (`RESTORE_UPLOAD_RETENTION_DAYS`), and one that could not be deleted is now tried again
  every day.

- **A finished restore is no longer reported as failed when its upload can't be deleted.**
  With backups on object storage, an error while deleting the upload marked the restore
  Failed although the organization had been restored.

- **Backups from older versions are corrected as they are restored.** An upgrade corrects
  some values in the organizations you have, but a backup made before that upgrade brought
  the old values back. Now a restore puts a BC or Yukon organization backed up before 1.2
  on its own province's time rather than US Pacific time, gives it English as its language
  if the backup has none, and marks card payment methods as cards in a backup from before
  1.4, so the US 1099 Summary leaves those payments out. Organizations already restored
  from such a backup keep what they have: check the time zone and language on the
  organization's settings page, and the card setting on its payment methods.

- **A restored older backup also gets the data corrections `app:upgrade` makes.** They only
  ran on organizations already on the server. Without them, a foreign invoice voided before
  1.4 left its foreign amount on the books, and the next Home Currency Adjustment posted a
  gain or loss on it. An invoice whose customer was deleted before 1.5 did not open. The
  corrections now run on the new organization right after the restore. If one fails, the
  restore stands and the restore page and the command say so; the next `app:upgrade` makes
  it. `app:upgrade` also corrects copies restored earlier.

- **A purge is recorded even when the storage refuses to delete a file.** On object storage
  a refused delete made `companies:purge-deleted` report a purge that had gone through as
  failed, and nothing was written to the security log. Now the purge is recorded, with the
  files left behind named in the output, the log and the security log.
  `backups:prune-expired` goes on with the other files, tries a refused one again the next
  day, and exits with an error so the scheduler alerts you.

- **Restored stock movements point at their own document's line.** They kept the line
  number of the original organization's document. Nothing in the app reads it, so no
  quantity, cost or report was wrong.

- **An upgrade that is interrupted can be run again.** When `app:upgrade` was stopped half way
  by a deploy timeout, a full disk or a restart, the next run failed at the first column that
  was already there, and the Docker container, which runs it each time it starts, never
  started again. From this release `app:upgrade` goes on from where it stopped. Two of its
  data steps could also leave something out when they were stopped: a role made from a
  member's old sections could be left with no permissions, and a customer or vendor brought
  back as inactive could be missing from the audit trail. Each is now done completely or not
  at all. If an earlier upgrade was cut short, look under **Settings → Users and roles** for
  a role such as "Custom: Customers, Reports" with nothing ticked, and tick what it should
  have.

- **Error messages and confirmations are in French for people who work in French.** Some 430
  messages were still in English: why a cheque, pay run, bank reconciliation, statement
  import, tax return, grant or donation receipt was refused, why a record can't be voided or
  edited, and problems found in an imported file or a backup. The confirmations on the cheque
  pages, field errors such as "this field is required", login errors and the email about a
  new sign-in are in French too. The REST API still answers in the server's default language.

- **"Void" reads as a status in French.** Lists, filters and badges showed **Annuler**, the
  name of the button. They now show **Annulée** or **Annulé**, to agree with the document.
  A duplicate bank line reads **En double** rather than **Dupliquer**.

- **Lists, pickers and dates follow the reader's language.** Report comparisons, the reports
  in a management package, statuses, recurrence choices, account types, control accounts,
  payment terms such as "Due on receipt", provinces, currencies, weekdays and month names
  were in English on French pages. Accounts are shown by their French name on transfers,
  deposits, expenses, bills and the other documents, as they already were in the chart of
  accounts. Names you typed yourself are shown as you typed them.

- **French pay statements use the French abbreviations.** CPP, EI, QPP, QPIP and SIN print
  as RPC, AE, RRQ, RQAP and NAS, as the rest of the app already wrote them.

- **Messages about someone else editing a record read correctly in French.** They now say
  "cet enregistrement (facture)" rather than leaving out the article.

- **Lapsed and Expired memberships read differently in French.** Both showed as a form of
  "Expiré". The badges are now **Active**, **Échue**, **Expirée** and **Annulée**. A gift of
  money on a donation or receipt reads **Don en argent** instead of **Caisse**.

- **Why something stopped no longer depends on who set it off.** The note on opening balances
  that could not be applied was saved in the language of the person who made the change. Notes
  like this now show in each reader's language, or in the organization's document language when
  they quote a name, a date or an amount. The same goes for paused recurring schedules, webhook
  endpoints and report emails, and for bank statement, ledger and backup imports that failed.

- **Payroll accounts can have any number and name.** 1.5.9 stopped payroll from posting to
  unrelated accounts that have its numbers, and finds a payroll account that was
  renumbered or renamed, but not one that was both. Payroll now finds its accounts by what
  they are for. `app:upgrade` marks them, adds missing ones, and names any unrelated
  account that pay runs were already posted to, as 1.5.9 does. No migration.

- **Reimbursements work when Employees is turned on after setup.** The setup wizard leaves
  out the Employee Reimbursements Payable account while Employees is off, and nothing
  added it later, so no reimbursement could be posted. It is now added when you turn
  Employees on, and by `app:upgrade` where it is missing. No migration.

- **`app:upgrade` no longer stops when a deleted organization still has a draft that a
  release before 1.5 only hid.** Since 1.5.0, the step that finishes those deletes looked the
  organization up the way the app does, which doesn't find a deleted one. The upgrade ended
  with "No query results for model [App\Models\Company]" before it corrected the customer
  and vendor balances, every time it ran; on Docker, where it runs at start-up, the app
  container didn't start. The step now skips a deleted organization and says so. If the
  organization is restored, the next `app:upgrade` finishes its deletes. No migration.

- **Browsers and password managers are asked not to fill Account no. on customers and
  vendors.** The box was named and labelled like a bank account number, so one of them could
  offer or enter the number typed for the last customer, and saving would have kept it on the
  wrong one. No migration. (#495)

- **Documentation shows "&" and apostrophes as they are.** Picture captions printed `&amp;`,
  and note headings, mostly in French, printed `&#039;`. No migration.

- **Finalizing opening balances no longer reopens a closed period.** Finalize & lock set
  the closing date to the opening date even when the books were already closed through a
  later one, and so did finishing a QuickBooks import. A later closing date now stays, and
  the message and the audit log state the date that applies. Un-finalize releases only the
  lock finalizing set, and puts back the earlier one it replaced. If you finalized opening
  balances or an import after closing a later period, check your closing date under
  Organization settings. No migration.

- **A paused recurring invoice, bill or journal entry shows Paused in its list.** It
  showed Ended, although it could still be resumed. No migration.

- **A draft of a fixed asset's monthly depreciation can be deleted.** Delete was offered
  and then refused. The month opens again, so the nightly run drafts it afresh for any
  asset that still depreciates automatically; the dialog says so. Posted depreciation is
  voided instead, and the message now says that. No migration.

- **A journal entry names the entry it reverses, or was reversed by, by its number.** The
  badges showed an internal record number that matched nothing else on screen. No
  migration.

- **A gift in kind worth exactly $1,000 no longer needs an appraisal.** The form asked for
  one over $1,000, as the CRA recommends, but issuing the receipt refused at exactly
  $1,000 too. No migration.

- **The Employees list shows what each employee is owed.** Owed to employee stayed at 0.00
  after a reimbursement was posted, because reimbursements are owed on their own payable
  account and the column only read Accounts Payable. It now shows unpaid reimbursements,
  plus any ordinary bills if the person is also a vendor. The column appears only for
  members with View balance on employees. No migration.

- **Pay bills no longer shows a credit an employee doesn't have.** With an employee
  chosen, the form compared their open reimbursements with Accounts Payable and offered
  the whole amount as available credit. It now compares them with the reimbursements
  account, so credit appears only when there is some, such as an overpayment. No
  migration.

- **A pay run with Quebec employees now shows what was withheld from them.** The pay run
  page had no column for QPP, QPIP or Quebec income tax, so CPP and provincial tax read
  $0.00 and the row didn't add up to net pay, and Adjust had no fields for them. A run
  that pays someone in Quebec now has those columns and a Total row, and Adjust offers
  QPP, QPP2, QPIP and Quebec tax. The amounts posted, remitted and put on slips were
  already right. No migration.

- **Payroll cheques for Quebec employees list every deduction.** The stub printed with the
  cheque left out QPP, QPIP and Quebec income tax, so it didn't add up to the net pay on
  the cheque. No migration.

- **Pay statements opened from a pay run print in the organization's document language.**
  They came out in the language of whoever opened them, unlike every other document.
  Regular pay, vacation pay and other standard earnings are now translated on the
  statement and the cheque stub too, whoever calculated the run. No migration.

- **The employee payroll form says where time-off policies really are:** Settings →
  Payroll → Time-off policies, not Payroll. No migration.

- **AI assistants connected with an API key work again on servers without Passport keys.**
  Every tool answered "Invalid key supplied" on an installation that never ran
  `passport:keys`, which only OAuth connections need. A request signed in with an API key
  now goes by that key alone and what its creator may do, and an OAuth connection by its
  own user alone. No migration.

- **The screen that authorizes an AI assistant is in French for people who use LineLedger
  in French.** It was in English whatever the person's language. No migration.

- **`EXCHANGE_RATE_DRIVER=null` really turns off automatic exchange rates.** The setting
  was ignored and rates were still fetched. `null`, `none` and an empty value now all mean
  off, and while it is off `rates:health` and `/health/fx` no longer expect fresh rates.
  An installation with the variable left empty was fetching rates before: remove the line,
  or set `frankfurter`, to keep that. No migration.

- **The buttons for an API key stay in view when the key belongs to a connected app.** On
  Settings → Security, the app's address pushed Edit, Rotate and Revoke out of the box,
  even on a wide screen. The badges now wrap, and on a phone the buttons sit below the
  key. The text shown when there are no API keys was also reworded. No migration.

- **An organization whose name ends in a period no longer gets two.** Settings → Security
  and the Connect an app screen said "Demo Company Inc..". No migration.

- **The statement import's "flip the sign" checkbox looked ticked when signs were not
  being flipped.** When the app had already worked out a file's columns and asked you to
  check them, the checkbox could show ticked while the amounts were read as they are. It
  now shows the setting the import will use. No migration.

- **Undo last reconciliation could be refused after reconciling an older statement.** With
  an older statement reconciled after a newer one, the Reconcile page picked the newest
  statement, which can't be undone first, and showed that statement's ending balance as
  the next beginning balance. The page now uses the reconciliation completed last, as the
  undo itself and the next reconciliation always did. The suggested statement date and
  "Last reconciled on" follow it too. No migration.

- **A receipt that could not be read automatically gave no reason.** When the reading
  service could not be reached or returned an error, the review page opened with empty
  fields and no notice. It now says the document could not be read and to enter the
  details by hand. No migration.

- **Negative amounts on charts had the minus after the dollar sign.** Report and dashboard
  charts showed "$-2K"; they now show "-$2K", in the tooltips as well and in any currency.
  No migration.

- **On purchase orders, vendor credits, sales receipts and invoice templates, the totals
  under the lines were one column to the left of the Amount column.** Subtotal, Tax and
  Total now sit under Amount, whichever optional columns such as Class and Location are
  on. No migration.

- **A Subtotal line on an invoice, estimate or credit memo page showed tax of 0.00 beside
  a total that included tax.** It now shows the tax of the lines it adds up, so the row
  adds up. Only the page changed: saved amounts, printed documents and the ledger are the
  same. No migration.

- **The setup wizard's last step and Settings → Combined reports said "company" where the
  rest of the app says "organization".** Both now say organization, in English and French.
  No migration.

- **The demo organization's Branded Mug tracked stock but was listed as a Service item.**
  The demo data now creates it as an Inventory item; its stock and every balance are the
  same as before. No migration.

- **The Customers and Vendors lists showed every open balance to members without View
  balance.** The Open balance column, and sorting by it, now show only to someone whose
  role has View balance on that activity. The same now goes for customer statements (the
  page, its PDFs and emailing one), the balances in the bank register, the unit costs and
  stock value in Stock on hand and an item's history, and the unit costs in the
  assistant's inventory answer. An invoice that puts a customer over their credit limit
  still says so, without the amounts. The Owner and roles with Full access see what they
  saw before; of the predefined roles, only Purchasing (vendor balances, stock costs and
  value) and Inventory (vendor balances) see less. No migration.

- **Reimbursements can be posted and paid again after the Employee Reimbursements Payable
  account is renamed.** The app looked for that account by its name, so a new name stopped
  every reimbursement with "Missing system control account" and dropped it from Owed to
  employee. It is now marked as what it is, whatever its name and code. The migration adds
  a column to accounts and marks the ones that still have their name; a new `app:upgrade`
  step, `accounts:mark-system-roles`, finds the ones that were renamed by the
  reimbursements posted to them, keeps their names, and says so where it can't be certain.
  Restored older backups get the same step.

- **Editing a saved payment no longer shows that payment as credit the customer or vendor
  has.** Receive payment and Pay bills showed "available credit" for what the payment
  itself had paid, and a net owing that was too low. They now leave the payment, and any
  refund of it, out of the balance, so only other credit shows. No migration.

- **The credit limit warning on an invoice is right after you change its customer.**
  Moving a posted invoice to another customer took its old total off the new customer's
  balance, so going over their limit could pass without a warning. No migration.

- **Pages and messages showed an internal record id where you expect a document number.**
  The entry links on a donation, a grant and a donation receipt, the source of a fixed
  asset, an item's stock history, the attachment index and the audit log now show the
  entry or document number, such as "Bill BILL-000012". A bank reconciliation, which has
  no number, goes by its account and statement date, on its page, in messages and in the
  memos of new service-charge and interest entries; memos already posted keep their text.
  The attachment index also links cheques, expenses, reconciliations and contacts to their
  page, and shows a link only when your role can open it. No migration.

- **A sentence that ended in a name ending in a period was written with two, as in
  "contact Demo Company Inc..".** This showed in emails, the customer portal, deadlines,
  site administration and many other messages, in English and in French. Every translated
  sentence now ends with one period. No migration.

- **The interface now says "organization" everywhere it means your organization.** The
  setup wizard, settings, invitations, backup and restore, reports, site admin and error
  messages still said "company" in many places, in English and in French ("entreprise").
  The settings menu groups the current organization's pages under "This organization", the
  reports hub has "Organization & Financial" and "Combined / Multi-organization", and the
  wizard's last step shows "Organization name" and "Organization type". Addresses,
  commands, API fields and API key scopes are unchanged. No migration.

### Security

- **A payment line on an invoice now needs permission on payments.** Adding a Payment item to
  an invoice, on a draft too, needs Create on payments received; changing its item or amount
  needs Modify, and removing it needs Delete. The Sales role therefore can't record a payment
  that way, as it could in 1.6.0-rc.1, but can edit the rest of such an invoice, except its
  customer, date and exchange rate, which belong to the payment too. An API key needs
  `receipts:write` as well as `invoices:write`. Voiding or deleting the whole invoice needs no
  permission on payments.

- **API: `accounting:read` doesn't open every report, as it did in 1.6.0-rc.1.** Reports are a
  scope of their own, `reports:read`, which no domain scope covers. Each report also accepts its
  own domain's scope, as the API guide says: `accounting:read` opens the trial balance, profit and loss,
  balance sheet, cash flow and general ledger, but not the agings or sales tax. The API keys
  page lists Reports on its own.

- **API: a refused permanent delete gives the kind of record in the way, not its details.** A
  reconciliation, tax return, stock item or fixed asset that stops `DELETE …?permanent=true` is
  no longer named in the answer. The web app still names it.

- **API: malformed paging and filter parameters are a `422`, not a `500`.** This covers a page
  number too large for any list, an array where one value is expected, and a `cursor` that no
  list returned. Text that wasn't a cursor used to restart the list from its first page without
  saying so.

- **API: updating a bank reconciliation with many marked lines is much faster.** The lines are
  checked together instead of one query each.

- **Requests to join an organization compare email domains exactly.** Accented domains are kept
  in their DNS form and never taken for the unaccented one, and the domain is checked again
  when a request is approved.

- **Public mail domains can't be opened to requests.** Domains where anyone can get an address
  (gmail.com, outlook.com, yahoo.*, internet providers such as shaw.ca or comcast.net) are
  refused under Who may ask to join, and one allowed earlier no longer counts.

- **Webhooks can't crowd out other work on a shared queue.** Without `WEBHOOKS_QUEUE`, at most
  `WEBHOOKS_MAX_QUEUED_SHARED` (6) webhooks of all organizations together are on the default
  queue; the rest wait and are sent in turn. A queue of their own is unaffected. New migration:
  an index on `webhook_deliveries.queued_at`.

- **A restore adds only people you already work with.** With `RESTORE_USER_MATCHING=instance`
  (the default), a restore in the app matches the backup's users only to people who already
  share an organization with whoever restores it; the rest of the work is attributed to that
  person. Restores from the command line or by a site admin still match any verified user. New
  migration: `company_restores.from_console`.

- **Only a key's creator or an owner can add scopes to it.** A key acts with the
  permissions of the person who created it, so letting one do more, by adding scopes or
  by clearing them for full access, is now for that person or an owner of the
  organization. For a key with no recorded creator, it is for an owner. Anyone whose role
  can manage API keys can still take scopes away, rename, rotate and revoke any key; a
  rotated key belongs to whoever rotated it. Nobody can add scopes to a key that an app
  received through the connect link. Existing keys keep the scopes they have. No migration.

- **Password prompts allow six tries a minute.** Closing the books, changing a closed
  period, signing out other sessions, changing your password, deleting your account and
  approving an app now limit tries the way the Confirm password page does: six a minute for
  each person, all of these prompts together, then a message that says how long to wait. The
  right password, or a confirmation from your identity provider, gives the tries back.
  Changing a password in the employee portal has the same limit of its own. No migration.

- **The customer portal shows an invoice only once it has been issued.** The invoice page and its
  PDF now answer "not found" for a draft.

- **A restore takes only an organization's own settings from a backup.** The settings it
  may bring back are now on a fixed list. Anything only the site administrator or the app
  itself sets, now or in a later version, is left out.

- **Livewire updated to 4.4.13.** Its release notes list security fixes and recommend
  updating. People with a page open during the upgrade should refresh it.

## [1.5.10] - 2026-12-24

**Highlights.** A security release. **Upgrade now if you use payroll.** The sign-in link
emailed with an invoice, statement or reminder could also open the employee portal, with that
person's pay statements and tax slips, when the customer is an employee too. The Cheques list
and the Vendor Activity report showed net pay to members who can't open pay runs. AI assistant
connections are tightened, and two dependencies have security updates. One migration, no new
settings. See `UPGRADING.md`.

### Security

- **The employee and customer portals now need separate sign-ins.** A link sent with an
  invoice, statement or reminder opens the customer portal only; pay statements and tax slips
  need a sign-in made at the employee portal. An employee who is also a customer can still open
  their invoices from the employee sign-in. Employees who are signed in when you upgrade have
  to sign in again. Adds a migration (`portal_login_links.audience`).
- **Changing a contact's email address ends their open portal sessions.**
- **People who share an email address each get their own portal sign-in link**, in an email
  that names them, and a portal password signs in the person it belongs to. If two of them
  chose the same password, they sign in with a link.
- **An API key needs its own write scope for each portal a contact signs in to**
  (`customers:write`, `employees:write`) to change that contact's email address, as well as its
  creator's permissions.
- **Adding an employee who isn't a customer yet as a member needs permission to modify
  employees.**
- The Cheques list shows payroll cheques only to members who can open pay runs.
- The Vendor Activity report lists vendors only, and shows a vendor's payroll entries only to
  members who can open pay runs, on screen and in its downloads.
- Changing the bill, invoice or tax chosen for a line in For Review now needs Modify on
  Banking, like accepting it. Members without it see these choices as read-only.
- The bank register's balances can be read only with View balance.
- **AI assistant writes are confirmed by whoever proposed them.** An API key confirms only
  proposals made with that key, and a person signed in with OAuth confirms their own from any
  app they connected.
- **Confirming a proposal twice at the same moment saves it once.** The second confirmation
  returns the first one's result.
- **A proposal's preview shows everything it will save**: the due date, memo, message to the
  customer, vendor reference and line memos, each kept on one line.
- **Disabling an account also ends AI connections still being set up.** A disabled account's
  connection is refused outright, and approvals not yet collected are cancelled when an account
  is disabled, a member is removed or a connected app is revoked.
- **The MCP contact listings follow the Customers and Vendors permissions separately**, and
  looking up an account's activity by contact no longer finds employees for someone who can't
  view Employees.
- **The screen that connects an AI app shows the address you will be sent to**, the
  organizations the app will reach and what it can do there. Registering a new AI app is now
  limited per address.
- **OpenSpout updated to 5.16.2** for GHSA-84qc-g7hh-cwgg: a crafted XLSX or ODS file could use
  up the server's memory when it was read, as when a bank statement is imported. Lock file only.
- **pki-framework updated to 1.6.5** for GHSA-p4fv-3wh4-fgcj: a crafted certificate chain could
  keep the server busy. Lock file only.

## [1.5.9] - 2026-12-22

**Highlights.** **If you run payroll, upgrade soon:** with most of the setup wizard's
industry charts, pay runs posted wages, CPP and other deductions to unrelated accounts that
had payroll's numbers. The upgrade gives payroll its own accounts and names the ones
affected. The grand total of the all-accounts General Ledger no longer counts other
organizations' entries, and three dependencies have security updates. No migrations, one new
`app:upgrade` step and no new settings. See `UPGRADING.md`.

### Security

- **The all-accounts General Ledger adds up your organization's entries only.** On an
  installation with more than one organization, the **Grand total** under the report and the
  line count at the top of its Excel file also counted the entries of the others. They now
  cover the entries the report lists. No names or entries of another organization were shown,
  the rows and every other report were right, and nothing in the books changes. If you kept a
  copy of that total, run the report again.

- **league/commonmark updated to 2.11.1** for an advisory published on 2026-12-22
  (GHSA-3jp3-hwvj-8g9p, rated medium): about 32 KB of crafted Markdown could use up PHP's
  memory. LineLedger uses it to render its emails. Lock file only.

- **phpseclib updated to 4.0.5 and jmespath to 2.11.0.** Both had advisories published on
  2026-12-21. `phpseclib/phpseclib` moves from 4.0.4; the new version fixes 13 advisories, 4
  rated high. Passport uses it for the OAuth signing keys. `mtdowling/jmespath.php` moves from
  2.9.2; the new version fixes one rated high (GHSA-c9fr-hwjh-j52m). The AWS SDK uses it for
  S3 storage. Lock file only.

### Fixed

- **Payroll no longer posts to unrelated accounts that have its numbers.** Payroll looked
  for its accounts by number, and seven of the setup wizard's ten industry charts use
  some of those numbers for something else: a contractor's wages went to 6200 Tools &
  Small Equipment and CPP to 2400 Customer Deposits & Retainage Held, with no error.
  Payroll now uses an account only if it is payroll's own, and gets one under the next
  free number when another account has the usual one. No migration.

- **If you already ran payroll with one of those charts:** `app:upgrade` has a new step,
  `payroll:backfill-accounts`, that names each unrelated account pay runs were posted to.
  Nothing is moved, and payroll keeps using it so that what you owe stays in one place. To
  separate them, change that account's number, save the organization under Settings →
  Organizations, and move what payroll already posted there with a journal entry.

- **Pay runs post after a payroll account is renumbered.** Changing the number of a
  payroll account stopped every pay run with "Missing payroll account". One that has both
  a new number and a new name still isn't found; the message now says what to do. No
  migration.

## [1.5.8] - 2026-12-19

**Highlights.** Customers, vendors and membership levels can have a second default tax, such
as QST beside GST. Invoices can be emailed as a PDF with no links, and customer emails show
your logo. **Four fixes affect the books, so upgrade soon:** refunding a foreign-currency
credit memo posts the right amounts, a deposit no longer takes a foreign-currency payment at
face value, tax on a tax code with no tax agency is refused instead of posting to income, and
a filed sales tax return protects the second tax on a line as well as the first. API keys and
bank reconciliations keep payroll details to people who can open pay runs. Two migrations, no
backfills and no new settings. See `UPGRADING.md`.

### Added

- **A second default tax for customers, vendors and membership levels.** Each takes up to two
  **Default tax codes**, such as GST and QST, as items and accounts already did. Both fill in
  when you pick the customer or vendor on any form, and on invoices made from time entries
  and membership dues, on recurring documents and on imported bank transactions. The API
  reads and writes it as `default_secondary_tax_code_id` on contacts; an update that sends
  only `default_tax_code_id` keeps the second code unless the first one changes. One
  migration.

- **Send invoices as a PDF only, with no links.** Settings → Invoices → **What invoice emails
  contain** chooses between the PDF with a link to view and pay online (the default, as
  before) and the PDF only. With the PDF only, no sign-in link to the customer portal is
  created. Payment reminders and recurring invoices emailed automatically follow it too.
  Estimates keep their link, which customers need to accept or reject. One migration.

- **Your logo on customer emails.** Invoice, reminder, estimate and statement emails show the
  organization's logo at the top, embedded in the message, in place of its name. It is the
  document logo, or the sidebar one when there is none. SVG logos are left out, since many
  mail apps block them, and the name shows instead.

- **CC my business email by default.** A switch in Settings → Invoices ticks the box on
  invoice and estimate emails, and copies the organization on payment reminders and
  recurring invoices emailed automatically.

### Changed

- **Tax pickers say a line can take two taxes.** The menu opens with "Pick up to two taxes"
  and counts them, and once one is picked **+ Add a second tax** shows under it. This is on
  every form with a tax picker, except for UK organizations, where VAT is a single code.

### Fixed

- **A filed sales tax return protects a line's second tax too.** Once a return is filed, its
  period takes no more of that tax. Only the first tax code on each line was checked, so
  with GST first and QST or PST second, a new or edited document could still change what
  the filed QST or PST return had reported. Both are checked now on invoices, sales
  receipts, credit memos, bills, vendor credits and cheques, in the web app and the REST
  API; expenses already did. If you file QST or PST, compare each filed return with the
  balance of its payable account. No migration.

- **Tax on a tax code with no tax agency no longer posts to income.** A tax code could be
  saved without an agency, and then had no payable account to post its tax to. An invoice,
  sales receipt or credit memo that used one charged the customer the tax and posted it to
  the line's income account, so income was too high and no tax return showed the tax. On a
  bill, expense, cheque or vendor credit, recoverable tax went to whichever line's account
  had the largest amount instead of being claimed back. On a vendor credit, so did tax you
  can't claim back; it now comes off its own line's account, as the bill put it there.
  - **What happens now.** Such a document is refused when you post it, or save it again once
    it is posted, and the message names the tax code and where to set its agency. That goes
    for the web app, the REST API (`422`) and the AI assistant. A recurring invoice set to
    post automatically is left as a draft, the other schedules still run, and the schedule
    is marked Needs attention. A code whose tax is zero, and purchase tax you can't claim
    back (part of the cost), still need no agency.
  - **Saving a tax code** that charges tax on sales, or recoverable tax on purchases, asks
    for the agency, in Settings and over the API. An integration that creates such codes
    has to send `agency_id`. An API update that leaves `agency_id` out now keeps the
    agency; it used to clear it, which is one way a code lost its own.
  - **See whether this happened to you.** Open Settings → Lists → Tax codes. Any document
    with tax on a code marked **Needs an agency**, active or not, is affected; if none is
    marked, no code lacks one now. The codes a new organization starts with all have their
    agency. Note the marked codes, then choose the agency for each (or deactivate and
    delete one you never used).
  - **Correct what is already posted.** Nothing posted is changed for you. Open each
    invoice, sales receipt and credit memo that used the code and save it again without
    changing anything: its tax moves from income to the agency's payable account, and onto
    the Sales Tax report for its date. A document still to be corrected shows tax in its
    totals but has no "Sales tax" line in its journal entry. Do this before you credit an
    old sale, or the credit memo takes tax out of an account it never went into. Bills,
    cheques and vendor credits with recoverable tax are corrected the same way; a posted
    expense has to be voided and entered again. If a save is refused because the period is
    closed, the agency's return for it is filed, or the money is reconciled, leave the
    document and add the tax to your next return as a Collected adjustment coded to the
    income account: filing then moves it to the payable account.

  No migration.

- **Voiding the same document twice at once reverses it once.** When two people voided the
  same invoice, payment or other posted document at the same moment, both could go through
  and reverse it twice. The second is now told it has already been voided.

- **Refunding a credit memo in a foreign currency posts the right amounts.** In an
  organization that keeps its books in CAD, refunding a 1,000.00 USD credit memo, by cheque
  or by card, on the web or through the REST API, was recorded as 1,000.00 **CAD**: the bank
  paid out too little, the CAD receivable was charged instead of the USD one, and the USD
  credit stayed on the books, where every period-end revaluation restated it. A refund is now
  in the credit memo's own currency. The credit comes off the receivable at the rate the
  credit memo was booked at, the bank posts at the refund's rate, and the difference goes to
  Exchange Gain or Loss, as it does when a customer pays a foreign invoice.
  - **Where the money can come from.** A cheque has to be drawn on a bank account in the
    credit memo's currency (those used to be refused). A card refund can come from a bank
    account in that currency or in yours, with an Exchange rate box for the rate your bank
    used. A cheque on any other account, a card refund out of Undeposited Funds, and a draft
    refund cheque left from before are refused with a message that says what to do.
  - **Find the ones booked wrongly.** Run `php artisan integrity:check`. It now names each
    of these refunds and the credit memo it pays back. The same check runs every night and
    at the end of `app:upgrade --verify`, so if you have any, expect its email and a failed
    check there until they are corrected; the upgrade itself is done. On the credit memo's
    page, the Refunds list shows such a refund in your own currency.
  - **Correct them.** Void or delete the refund, then refund the credit memo again with
    **Refund to client**, entering the rate from your bank statement. The customer's balance
    and the foreign receivable then come to zero. A void is dated the day you do it, so
    reports for earlier dates still count the wrong refund; a delete takes it out of its own
    date, but needs that period open. A refund that is on a deposit has to come off it first.
    If you put one right with a journal entry at the time, reverse that entry too. Earlier
    revaluations reversed themselves the next day and need nothing.
  - **API integrations.** `POST /credit-memos/{id}/refund` takes `amount_cents` in the credit
    memo's currency and an optional `fx_rate`. For a foreign credit memo, Undeposited Funds is
    now a `422`; so is an `fx_rate` on one in your own currency, where it used to be ignored.
  - Refunds in your own currency post exactly as before. No migration.

- **A foreign-currency payment or sales receipt can't be put on a deposit.** Undeposited
  Funds holds such a receipt at its value in your own currency, but a deposit counted the
  foreign figure as if it were yours: 1,000.00 USD received at 1.40 went into the bank as
  1,000.00 CAD, and 400.00 CAD stayed in Undeposited Funds for good. The Deposits screen no
  longer lists such receipts, and a deposit that names one is refused, in the web app and
  over the REST API (`422`), as is posting a draft saved with one. Receive foreign money
  straight into the bank account instead.
  - **See whether this happened to you.** Look through the Undeposited Funds account for
    payments and sales receipts in another currency. Any that is still there, or that a
    deposit took, needs correcting.
  - **Correct it.** If a deposit holds the receipt, edit the deposit and untick it, or void
    the deposit if it holds nothing else. Then edit the payment or sales receipt and set
    **Deposit to** to the bank account the money went into, with the exchange rate your bank
    used. If you cleared the difference with a journal entry at the time, reverse that entry
    too.

  No migration.

- **"CC my business email" copies the organization's address.** On invoices, estimates and
  customer statements the copy went to the email the sender signs in with. It now goes to the
  organization's Email address, or the reply-to address in Settings → Invoices when that is
  blank, or the sender's when both are. The dialog shows the address under the box, and an
  address already in To, CC or BCC isn't copied twice.

- **A vendor's default expense account fills in on purchase forms.** The vendor form said it
  pre-fills the account on new bills, but only the bank import and the receipt inbox used it.
  Picking the vendor now fills it on every line with no account yet, on bills, expenses,
  cheques, purchase orders, vendor credits and recurring bills, and brings the account's
  default taxes and Business use %. An account already on a line is never replaced, and an
  inactive default is skipped. Expenses and cheques now also take the vendor's default tax
  code, as bills already did.

- **The link under an email's button is a link again.** Invoice, reminder, estimate, statement
  and pay portal sign-in emails showed the fallback address as raw `[address](address)` text.
  It is now a link, and the plain-text part shows the address alone.

### Security

- **API keys follow the payroll rule on journal entries.** Payroll detail in the ledger is
  for people who can open pay runs, and an API key is now held to that like the person who
  made it. For a key made by someone who can't open pay runs, `/api/v1/journal-entries` gives
  the entries of pay runs, payroll cheques and remittances, and the entries that reverse them,
  as "Payroll" with their number, date, status and totals. The memo, employees and lines are
  withheld, and opening or changing such an entry answers `403`. Keys made by the Owner or by
  anyone who can open pay runs, and keys with no recorded creator, work as before. An
  integration that needs payroll lines needs one of those. No migration.

- **Bank reconciliations follow the payroll rule too.** For someone who can't open pay runs,
  payroll cheques and remittances read "Payroll" with their amount on the reconcile page, a
  finished reconciliation and its CSV, Excel and PDF downloads, as they do in the bank
  register. Reconciling them works as before.

- **Guzzle updated to 8.8.1.** `guzzlehttp/guzzle` moves from 8.7.0, with `guzzlehttp/psr7`
  from 3.6.1 to 3.7.0, which it requires. It fixes GHSA-jxpx-53gf-mvvw (published 2026-12-17):
  on PHP application servers that run on the CLI, such as RoadRunner and Laravel Octane, a
  `Proxy` request header could become the HTTP proxy for the app's outgoing requests. The
  supported setups aren't affected: the Docker image and DigitalOcean run FrankenPHP in
  classic mode, Forge runs PHP-FPM, and development uses `php artisan serve`, none of which
  the advisory affects. Lock file only.

## [1.5.7] - 2026-12-16

**Highlights.** Symfony moves to 8.2.2 for security advisories published on 2026-12-16, so
upgrade soon. A bank deposit can be applied to a customer's open invoices from the
statement import or For Review, and For Review finds payments recorded after the import
instead of counting them twice. Estimates can be emailed to customers, who accept or
reject them online. Each customer can have their own default email messages, and the
Journal Entries list has filters, columns and downloads. Three migrations, no backfills
and no new settings. See `UPGRADING.md`.

### Added

- **Filters, columns and downloads on the Journal Entries list.** Narrow the journal by
  period or your own start and end dates, account, type (what created the entry), who
  posted it and status. Each filter in use shows as a tag you can remove, and filters and
  sorting stay in the address, so a view can be bookmarked. **Columns** adds the name,
  accounts, posted date and who voided an entry and when, and is remembered per user and
  organization. **Show lines** lists each entry's accounts with debits and credits, like
  the General Ledger. **Download** saves every matching entry as CSV or Excel, for members
  who may print. Members who can't open pay runs still see payroll entries as "Payroll",
  with no accounts or lines.
- **A default invoice email message per customer.** The customer form's **Payment & billing**
  tab has a **Default message on invoice emails**. It pre-fills the message when you send that
  customer an invoice and goes out with their recurring invoices. Left blank, the default
  message in Settings → Invoices is used, as before. Sub-customers have their own too. The
  API reads and writes it as `invoice_email_message` on contacts. One migration.
- **Email estimates to customers** (#397). **Actions → Send by email** on an estimate sends it
  with the PDF attached, to up to 10 addresses, with a subject and message you can edit.
  **Save & send** on the estimate form saves and opens the same dialog. The estimate lists
  every email sent, and the estimates list marks the ones that have been emailed. The default
  message comes from the customer, then Settings → Invoices; the API reads and writes the
  customer's as `estimate_email_message` on contacts. One migration.
- **Customers can accept or reject an estimate online.** The email links to a page with the
  estimate and its PDF, with no sign-in. The answer sets the estimate's status and is kept
  with the customer's name, note and the total they saw. The link works through the
  estimate's expiry date (90 days when it has none), and an answer is refused if the estimate
  changed after the page was opened.
- **An email when a customer answers an estimate.** Whoever sent the estimate is told straight
  away that it was accepted or rejected, with the customer's name, note and total. If they have
  left or can no longer see estimates, the Owner is told instead.
- **Choose the fields on estimates.** The estimate form has the **Fields** menu invoices have,
  and the estimate page has **Columns**. They share the organization's invoice settings, so
  an estimate now starts with the fields your invoices show instead of all of them. With the
  Account column hidden, lines take the default sales account.
- **A log warning when a reverse proxy isn't trusted.** If a proxy reports HTTPS but isn't in
  `TRUSTED_PROXIES`, email verification links give a 403 and file uploads fail, with nothing
  to say why. The log now names the address to add, at most once an hour. On Docker it shows
  in `docker compose logs app`. Nothing is trusted automatically.
- **Apply a bank deposit to a customer's invoices.** Money in on a bank statement can now pay
  open invoices from the import review screen or For Review, the way money out pays bills. When
  one open invoice has the exact amount, or a chosen customer's invoices add up to it, it is
  filled in for you; **Apply to invoices** splits a payment across several, pays one in part, or
  keeps what is left as customer credit. Confirming records the customer payment into that bank
  account and marks the invoice paid. Undoing the import takes it back. One migration.
- **For Review finds payments recorded after the import.** Opening For Review checks waiting
  lines against the books again, so a customer payment, deposit or bill payment you entered
  after importing the statement shows as a **Possible match** to confirm, instead of a line that
  would count the money twice. An entry you marked **Not a match** isn't offered again.

### Changed

- **Account descriptions on hover in the Chart of Accounts.** Hovering over an account's
  name shows its description, or "View ledger" when it has none. Clicking the name still
  opens the ledger.

### Fixed

- **A possible match left in For Review can be confirmed there.** When a statement import
  found an entry of the same amount but wasn't sure, and you didn't decide during the import,
  For Review showed an ordinary line to categorize, and accepting it posted the money a second
  time. The row now shows the entry, with **Confirm match**, which posts nothing, and **Not a
  match**. Until you choose, the line can't be accepted, split, bulk-categorized, paired as a
  transfer or matched to a receipt. Excluding it and including it again keeps the match. The
  Banking help page now covers matching a customer's invoice payment and undoing an import.
- **For Review shows the bill a line is about to pay.** With a bill suggested, the list under the
  Category read "Record as expense" until you touched it, though accepting paid the bill.
- **Built-in invoice email text follows the customer's language.** With no default message set,
  the text was in the sender's language while the rest of the email was in the customer's.

### Security

- **Symfony updated to 8.2.2.** `symfony/http-foundation`, `http-kernel`, `routing`, `mime`,
  `mailer`, `serializer`, `error-handler` and `psr-http-message-bridge` move from 8.2.1. They
  fix advisories published on 2026-12-16, among them CVE-2026-149647 (a `#` in the query string
  let clients bypass signed URLs through the PSR-7 bridge), CVE-2026-149602 and CVE-2026-149622
  (clients could choose their IP behind a trusted proxy) and CVE-2026-149610 (bare line feeds in
  a message sent as SMTP commands). Lock file only; no other dependency changed.

## [1.5.6] - 2026-12-14

**Highlights.** Global search finds documents by amount, date, account, contact and
line description, and covers every kind of document. Mixed-use expenses can book only
their business share, with GST/HST and QST input tax credits prorated. A statement
import can be undone, a fixed asset takes the depreciation already recorded before it
was added, and credit card CSV imports ask how the file signs charges. Invoice and
statement emails now go out From the configured address, so SMTP logins stop refusing
them, and the Opening balances fixed-asset and inventory imports no longer fail. Two
migrations, no backfills, and one new optional setting, `MAIL_NO_REPLY_ADDRESS`. See
`UPGRADING.md`.

### Added

- **Global search finds amounts, dates and more.** The ⌘K search box now finds a
  document by its amount (`4405.44`, `$4,405.44`, or `4405` for anything in that
  dollar), including a line's amount, and by its date (`2026-10-27`, or `2026-10`
  for the month). Several words must all match, so `fortis 2026-10` finds Fortis's
  October cheques. It also searches the bank or payment account, the linked
  contact, references and line descriptions, and now covers expenses, sales
  receipts, estimates, sales orders, purchase orders, vendor credits, transfers and
  payroll cheques. Each row shows the date, who it is for, the bank account or memo,
  a translated status and the amount. A document's number or an exact amount comes
  up as a **Best match** on top; ↑/↓ and Enter move through and open results; and
  **View all** opens the list page filtered the same way, since the list pages'
  own search boxes now search the same fields. A journal entry that a document
  posted only matches on its entry number, so it no longer repeats the document.

- **Business use of mixed-use expenses.** For a cost that is only partly business,
  such as a home phone used 60% for work. Switch on **Business use of expenses** in
  the organization's Features, then give an Expense account a **Business use %** in
  the Chart of Accounts. Expenses, bills, cheques and employee reimbursements then
  fill in that percent on the line; you can change it per line. The line keeps the
  full receipt but books only the business share, of the amount and of each tax, so
  GST/HST and QST input tax credits are prorated too. The personal share is not
  booked. The document, its print and the journal memo show the split. The API takes
  and returns `business_use_percent` on accounts and on bill and cheque lines.
- **Undo a statement import.** **Banking → Import statement** lists an account's
  imported statements with **Undo import**. Undoing one deletes every transaction it
  added (journal entries, expenses, bill payments, transfers; each leaves its usual
  deleted-transaction record), unticks its matches to transactions already in the
  books, and removes the import so the same file can be imported again. It refuses,
  and says why, while any of those transactions can't be deleted, falls in a closed
  period, or sits on a completed reconciliation.
- **Depreciation already recorded on a fixed asset.** The asset form takes the
  depreciation already in the books before the asset was added (carried over from
  another system, or the whole cost when it was expensed on purchase), and the API
  takes it as `prior_depreciation_cents`. It covers the schedule's earliest months,
  so automatic depreciation never books it again, and the Depreciation card counts it
  in **Accumulated depreciation** and **Net book value**. Nothing is posted. The
  fixed-asset CSV import fills it from `accumulated_depreciation_to_date`.

### Changed

- **Credit card CSV imports ask how the file signs charges.** A card statement with
  one amount column now stops at the mapping step with the columns already filled in
  and asks whether charges are positive (AMEX and most card exports) or negative,
  pre-choosing the answer from the file and remembering it for that layout. Before,
  such files were taken as positive-for-money-in, so every AMEX charge was booked as
  a payment.
- **A fixed asset's schedule says when it is only a projection.** With automatic
  depreciation off, its months show **Projected** rather than **Pending**, and months
  covered by depreciation already recorded show **Recorded before**.

### Fixed

- **Invoice and statement emails now arrive through SMTP set up at Admin → Email.**
  Mail sent in an organization's name (invoices, statements, payment reminders,
  report emails, pay-portal messages) went out From a made-up `no-reply@` on the
  configured domain. Most SMTP logins own a single mailbox and refused or silently
  dropped those messages in the queue worker, while the test email, sent from the
  configured address, arrived. That mail now comes From the configured address, still
  under the organization's name with Reply-To pointing at it. **Operators sending
  through Resend or SES who want the old no-reply From set `MAIL_NO_REPLY_ADDRESS`**
  (for example `no-reply@books.example.com`).
- **Sending an invoice or statement no longer says "sent" when it was only queued.**
  The message reads **queued for delivery**, and **Admin → Email** gains **Send a test
  through the queue** (the way an invoice goes out), a warning when queued email is
  waiting with no queue worker running, and a list of emails that failed in the last
  24 hours with the mail server's error.
- **The fixed-asset and inventory CSV imports in Opening balances no longer fail with
  a server error.** Their preview rows lacked what the import dialog shows, so every
  preview crashed. A file saved by Excel as CSV UTF-8 (with a byte-order mark) also
  read its first column as missing, and a file missing a required column now shows
  that as an error in the dialog.

## [1.5.5] - 2026-12-13

**Highlights.** An Income or Expense account can carry two default tax codes (GST and
QST in Quebec), invoices can be numbered with a fixed suffix such as the year, sales
documents gain a **Contract signed with** field and a choice of where registration
numbers print, and a paid foreign-currency invoice prints the home-currency total it
was recorded at. Dismissed Inbox items can be restored or deleted with their files,
invited people join their organization instead of being asked to set one up, and
date fields stop taking six-digit years. Laravel 13.46 and the other dependency
updates fix new security advisories. Three migrations, no backfills and no new app
settings. See `UPGRADING.md`.

### Added

- **Invoices can be numbered with a fixed suffix** (#376). **Settings → Invoices →
  Numbering** offers **Counter with a fixed suffix**: new invoices get a counter
  followed by text the organization sets, such as the year (876/026). Changing the
  suffix to /027 continues the counter (877/027) instead of restarting it, and
  invoices already issued keep their numbers. The invoice form, the API, the MCP
  tools and recurring invoices all number this way; a deleted number is never reused,
  and numbers in other formats are ignored. With no suffix set, the default,
  numbering is unchanged.
- **Choose where registration numbers print** (#379). **Settings → Invoices → Tax &
  footer** has **Where registration numbers print**: **At the bottom of the page**,
  as before and still the default, or **Under the document title**. It applies to
  invoices, estimates, sales orders, credit memos, receipts and statements, which now
  share one block for the GST/HST and provincial numbers.
- **Contract signed with** (#379). Estimates, sales orders and invoices take an
  optional **Contract signed with** (up to 100 characters), printed as "Contract
  with" next to the P.O. number. It carries from an estimate to the invoice or sales
  order it becomes, and from a sales order to its invoice. On the invoice form it is
  in the **Fields** menu, and an invoice that already has one always shows it. The
  invoice API and the MCP `get-invoice` tool include it as `contract_contact`.
  Fulfilling a sales order now also carries its **Customer PO #** to the invoice.
- **A paid foreign-currency invoice prints its home total** (#379). Under **Balance
  Due**, in grey, it shows the home-currency total the invoice was recorded at
  ("Recorded in CAD"), in both invoice layouts. Issued and partly paid invoices print
  only the document currency, as before.
- **An account can carry two default tax codes.** In **Chart of Accounts**, an Income
  or Expense account now takes up to two **Default tax codes** (for example GST and
  QST in Quebec), and picking the account on a line fills in both, each applied
  separately. **Expenses** and **Reimbursements** lines now pick up the account's
  defaults too, as bills and cheques already did. The API exposes the second code as
  `default_secondary_tax_code_id` on accounts.

### Security

- **Dependencies updated past new security advisories.** `laravel/framework` 13.46.0
  fixes six advisories published on 2026-12-09, among them operator injection in the
  two-argument form of `whereRelation()`, `wherePivot()` and `whereNot()`, an open
  redirect past `RedirectResponse::enforceSameOrigin()`, and `X-Forwarded-Prefix`
  values from trusted proxies reaching generated URLs and password-reset mail.
  `smalot/pdfparser` 2.15.0 fixes endless recursion on a self-invoking form XObject
  (GHSA-2fjp-6r8q-fg35), and `masterminds/html5` 2.13.0, dompdf's HTML parser, fixes
  GHSA-pj59-fvjc-74pp and GHSA-6c7p-58mg-f5jv. The other Dependabot updates come
  along (`livewire/livewire` 4.4.12, `laravel/fortify` 1.45.0, `laravel/passport`
  13.13.0, `setasign/fpdi` 2.6.11, `resend/resend-php` 1.20.0, `vite` 8.4.2, `chart.js`
  4.6.3). Every printed document (cheques, T4 slips, invoices, statements, pay stubs,
  reports, statutory accounts) renders pixel for pixel as before.
- **TCPDF stays on 6.11.4.** The fix for its SSRF advisory (GHSA-w76r-cf73-c2vx) is
  TCPDF 7, a new engine that FPDI cannot drive yet, so T4 slips, merged PDFs, report
  packages and UK statutory accounts would stop printing. LineLedger never gives TCPDF
  a URL, which the advisory needs, so `composer.json` ignores that one advisory with
  the reason recorded beside it.

### Fixed

- **Dismissed Inbox items can be restored or deleted with their files** (#378).
  Dismissing hid an item for good: there was no list of dismissed items and no way
  to delete the file it held, which stayed in storage and in the Attachment index.
  The Inbox now switches between **Active** and **Dismissed**. **Restore** puts a
  dismissed item back (Promoted if it became a document, otherwise Needs review), and
  **Delete** removes an item and its file for good, after you confirm, on any row that
  has finished reading and never became a document. An item that became a bill or
  expense keeps its file until that transaction is deleted. In the **Attachment
  index**, an Inbox file now reads Inbox with its file name, marked "(dismissed)"
  when it is, and links to its review page or the Inbox. No migration.
- **A typed date goes in the way it reads.** A date field had no upper bound, so
  Chrome's year segment took up to six digits. Typing 20231115 left the field empty,
  and typing a US-order 11152023 into a year-first field made it 111520-02-03, which
  the server refused as "not a valid date". People entering historical fixed assets
  read that as the app refusing their 2023 date. Every date field without its own
  bounds now gets a range of 1900 to 9999, so the year moves on after four digits, and
  the browser flags a year typed in the wrong order (1115-02-23) before the form is
  sent. The calendar picker is unchanged.
- **The asset form warns before drafting depreciation for months that have already
  ended.** With automatic depreciation on and an in-service date in the past, the form
  says how many monthly entries LineLedger will draft and the month they start from,
  leaving out months on or before the closing date. If those months are already in the
  books, for example in balances carried over from another system, it points to
  setting a closing date or to the Opening balances import.
- **The fixed-asset CSV import checks dates in its preview.** A date it couldn't read
  used to pass the preview and then abort the whole import at commit. An ambiguous
  `05/11/2023` was silently read as May 11. Dates are now read year first
  (`2023-11-15`, optionally with a time), and as slashed day/month only when the order
  is clear (`15/11/2023` and `11/15/2023`). Anything else is a row error in the
  preview, and so is an in-service date before the acquired date.
- **An invited person joins the organization instead of being asked to set one up.**
  The invitation was remembered only by the browser session that followed the email
  link, so signing up at the site directly, confirming the email address in another
  browser, or a link that could no longer be used all ended on **Setup your
  organization**. Someone signed in with no organization and an invitation waiting
  for their confirmed address now lands on a **You've been invited** screen with a
  **Join** button, and the wizard is one click away under **Set up a new organization
  instead**. Following the link while signed out opens the sign-up form (or the log-in
  form if the address already has an account, or sign-ups are closed) with the
  invitation named and the address filled in. A link that can't be used says why
  (expired, sent to another address, organization deleted) and what to do. Only an
  address its owner has confirmed is matched to invitations, even with
  `REQUIRE_EMAIL_VERIFICATION=false`; there, someone who never confirms joins with the
  emailed link as before. No migration.
- **The two-factor sign-in screen says where the code comes from.** It now names the
  authenticator app, says the code is never sent by email or text message, and points
  to recovery codes. People were waiting for a code that never arrives.
- **Box 6 no longer says "excluding VAT" on a Flat Rate Scheme return** (#323). Under
  the scheme Box 6 holds the flat rate turnover including VAT, but its description
  still read "Total value of sales and all other outputs, excluding VAT". On a return
  under the scheme it now reads "including VAT on Flat Rate Scheme sales", on the VAT
  Return report, its CSV export and the tax return page. The figure itself was already
  right and is unchanged, and a return that is not under the scheme keeps HMRC's
  wording. No migration.

## [1.5.4] - 2026-12-07

**Highlights.** Payments, invoices, bills and the other foreign-currency documents have
an **Exchange rate** box, so each one can post at the rate your bank or supplier used,
and payments show the exchange gain or loss they posted. UK organizations on HMRC's VAT
Flat Rate Scheme get flat-rate VAT returns, an organization can turn AI features off, a
draft tax return can be deleted and a draft donation receipt voided, Docker installs can
choose MySQL 9.7, and the passkey libraries move past new security advisories. Two
migrations, no backfills and no new app settings. See `UPGRADING.md`.

### Added

- **An organization can turn AI off.** The organization edit page has an **Allow AI
  features** switch, on by default so nothing changes until someone turns it off.
  While it is off, LineLedger sends nothing from that organization to an AI service
  (no AI-written daily insight, receipt reading, category suggestions or AI help
  with bank statements), whatever each feature's own switch says, and both MCP
  servers answer it with 403, by API key and by OAuth. The other AI switches are
  greyed out with a note, including **Read receipts automatically** under Settings →
  Inbox email; their settings, the organization's API keys and its authorized
  applications are kept and work again once the switch is back on. The REST API is
  not affected. Each change is recorded as `ai_features_setting_changed` on the
  Security tab of the Audit Logs report. No migration: the setting lives in the
  organization's existing settings.
- **Delete a draft tax return.** A draft sales tax return could only be edited or
  filed, so one started by mistake stayed on the list for good. Its Actions menu now
  has **Delete**, with the same dialog and the role's same Delete permission as any
  other draft: the return and its adjustments are removed, the audit log and the
  Voided/Deleted Transactions report keep a record of it, its number is not handed out
  again, and an old link to it opens that record. A filed return is a legal filing and
  is still voided, never deleted, and a voided return stays on file. Through the API,
  `DELETE /tax-returns/{id}` now deletes a draft the same way. It used to only hide the
  row (a soft delete), which kept it in the database and off that report; it still
  answers `204`, and `409` for a filed or voided return. Drafts the API hid in earlier
  releases are finished by `app:upgrade`'s existing `deletions:purge-soft-deleted`
  step, each leaving a "Draft (earlier release)" record. No migration.
- **Void a draft official donation receipt.** A draft receipt made by mistake had no
  way out: it could not be deleted, and only an issued receipt could be voided. A
  draft's page now has **Void**, which asks for a reason as voiding an issued receipt
  does. The draft was never issued and posted nothing, so nothing is reversed; the
  serial number it took when it was saved stays on file as void and is never used
  again. A receipt voided this way does not hold back the donation it was made from:
  the donation can still be deleted, and the void receipt stays on file without it.
  Issued receipts void and reissue as before.
- **A payment takes the exchange rate your bank used.** Receive payment and Pay bills
  show an **Exchange rate** box when the customer or vendor is in a foreign currency.
  It starts as the rate on file for the payment date and says where that rate came
  from, fetched automatically or entered by hand in Settings. Type your bank's rate
  over it and the payment converts at that rate: the bank side posts at it, the
  invoice or bill is cleared at the rate it was booked at, and the difference posts
  to Exchange Gain or Loss. The rate is saved on that payment only and never adds or
  changes a rate under Settings → Currencies. A filled-in rate follows the date; a
  typed one stays. Editing a posted payment shows its saved rate, with **Use the rate
  on file** beside it, and saving a new rate reposts the payment in place. Until now
  a payment took the rate on file once, the first time it posted, with nowhere to see
  or change it, so a manual rate entered afterward to match the bank changed nothing.
  Payments made from Pay multiple suppliers still take the rate on file; edit one
  afterward to give it your bank's rate. No migration.
- **Payments show their rate and their exchange gain or loss.** A foreign-currency
  payment's page lists its exchange rate, its home value and the exchange gain or
  loss it posted. On a foreign invoice each row under Payments reads "Paid at 1.35"
  with that payment's gain or loss on the invoice, beside the invoice's own rate in
  the Home equivalent row, and a foreign bill's Payments applied table says the same
  under a line giving the rate the bill was booked at. Home-currency documents look
  as they did.
- **The API takes and reports a payment's rate.** Creating or updating a receipt or
  a bill payment accepts an optional `fx_rate` (home units per 1 foreign unit, above
  zero, at most 8 decimal places; send a string). Left out on create, the payment
  takes the rate on file when it first posts, as before. Left out on update, the
  saved rate is kept even when the date changes; sent, it replaces the rate and a
  posted payment is reposted. On a home-currency payment `fx_rate` is a 422. Both
  resources now report `currency_code`, `fx_rate` and `home_amount_cents`, all
  `null` in the home currency.
- **Remove a manual exchange rate.** Each of your own Manual rows in the rates table
  on Settings → Currencies has a **Remove** button, for anyone who can change
  settings. Fetched rates are shared by every organization on the server and have
  none. Your manual rates now stay in that table however old they are, because an
  old one keeps applying until a newer one is entered. Under the form, a note says
  when a manual rate applies: from its date until you enter a newer one, and only to
  transactions entered after you save it.
- **Invoices, bills and other documents take their own exchange rate too.** Invoices,
  bills, credit memos, vendor credits, sales receipts, cheques, expenses and deposits
  in a foreign currency have the same **Exchange rate** box as the payments, below
  their lines, filled in with the rate on file for the document date. Type another
  rate and the document posts at it; the rate is saved on that document only. A
  filled-in rate follows the date, so moving an invoice to another date now brings
  that date's rate with it. Before, a posted invoice kept the rate of the day it was
  first posted whatever date it was moved to, and nothing on the form showed it. A
  typed rate stays, with **Use the rate on file** beside it. On a posted document or
  payment, a saved rate that is the rate on file for its date follows a new date the
  same way; any other saved rate stays until someone changes it. The box is read-only,
  with the reason, while posted payments are applied to an invoice or bill (they clear
  it at its rate) or while a deposit holds a sales receipt or customer payment. Credit
  memos, vendor credits, sales receipts, cheques, expenses and deposits now show their
  exchange rate and home value on their page. Through the API, invoices, bills, credit
  memos, cheques and deposits take an optional `fx_rate` with the same rules as
  payments and report `currency_code`, `fx_rate` and their home value. A cheque,
  expense or deposit moved to a bank account in another currency drops the old
  account's rate. No migration.
- **UK VAT Flat Rate Scheme** (#323). A UK organization on HMRC's Flat Rate Scheme
  can turn it on for its VAT agency under Settings → Lists → Tax codes, with its own
  flat rate from each date (16.5% is filled in to start with, and a second row covers
  the first-year reduction or any later change) and the day it left the scheme. The
  VAT Return report and tax returns then follow HMRC's VAT Notice 733: Box 1 is the
  flat rate VAT on turnover including VAT, Box 6 is that turnover, and purchases reach
  Boxes 4 and 7 only when they are accounted for outside the scheme. On an invoice for
  £10,000 plus £2,000 VAT, a 16.5% flat rate makes the VAT owed £1,980, not £2,000. A
  period that holds a rate change, or the day the business joined or left, is worked
  out in parts.
  - On a tax return each line has an **Outside the scheme** checkbox, for a single
    purchase of capital goods of £2,000 or more including VAT (its VAT is reclaimed)
    and for the sale of those goods (its VAT is due in full). VAT keyed to the VAT
    account in a manual journal entry is always due in full. Voiding a transaction
    that an earlier, filed return accounted for outside the scheme is outside it too,
    so the VAT reclaimed is repaid and the VAT paid in full comes back in full; tick a
    vendor credit or credit memo yourself when the bill or invoice it corrects was
    outside the scheme.
  - Filing posts the scheme's effect in the same journal entry as the return's
    adjustments, dated the last day of the period: the flat rate VAT less the VAT
    charged goes to a **Flat Rate Scheme VAT Adjustment** income account and the
    input VAT not reclaimed to an **Irrecoverable VAT** expense account, both created
    for you. VAT Payable then ends the period at the return's net owing. The
    calculation is frozen on the return with the nine boxes, and voiding the return
    reverses the entry.
  - The API sets the scheme up on a tax agency (`flat_rate_scheme` and the two
    account ids), takes `outside_scheme_journal_line_ids` on a tax return, and returns
    `vat_boxes`, `flat_rate` and each line's `flat_rate_treatment` on a filed one. The
    MCP company profile, tax codes listing and sales tax tool, and the "Sales tax to
    set aside" insight, follow the scheme too. The Sales Tax report still shows the
    VAT in the ledger, with a note pointing to the VAT Return.

  An agency that is not on the scheme is unchanged, apart from the two tax return
  fixes listed under Fixed. Eligibility, the limited cost business test, the
  cash-based and retailer's turnover methods and Making Tax Digital submission are
  not covered, and a void dated across a change of rate or the day the business
  joined or left is corrected with an adjustment; see United Kingdom & VAT in the
  in-app docs. Migrations:
  `add_flat_rate_scheme_to_tax_agencies_table` adds a nullable
  `tax_agencies.flat_rate_scheme` and the nullable account columns
  `flat_rate_income_account_id` and `flat_rate_expense_account_id`;
  `add_flat_rate_to_tax_returns_table` adds a nullable
  `tax_returns.outside_scheme_journal_line_ids` and `tax_returns.flat_rate`, and a
  nullable `tax_return_lines.flat_rate_treatment`. No backfill and no `app:upgrade`
  step.
- **Choose the MySQL version for Docker installs.** `MYSQL_VERSION` in `.env` sets the
  image for the `mysql` and `backup` containers. It defaults to 8.4, so nothing changes
  until you set it, and 8.4 stays the version LineLedger is tested on. 9.7 also works,
  but the move is one-way: README → MySQL version has the steps, including the
  `mysql_native_password` check, since MySQL 9 removed that sign-in method.
  `docker-compose.yml` and `.env.example` changed. On a Droplet, `lineledger upgrade`
  now refuses a release whose compose file would start MySQL 8.4 on a 9.7 database,
  and copies an `image:` line edited by hand into `MYSQL_VERSION` before it replaces
  the compose file.

### Fixed

- **A foreign payment's home value follows its amount.** `home_amount_cents` on a
  receipt or bill payment was set once, when the rate was first locked, so editing
  the amount of a posted foreign payment left the old home value behind. The Form
  1099 totals read that column for bill payments. It is now brought back to the
  amount at the payment's rate every time the payment is saved or posted.
- **A voided manual journal entry cancels out on a tax return.** Tax keyed straight
  to an agency's payable account in a journal entry counts as collected (a credit) or
  as an input tax credit (a debit). Voiding the entry wrote the opposite line, and
  that line was counted by the side it landed on, so a voided credit left both
  Collected and the input tax credits too high by the same amount. The net owing was
  right, but the two figures (Boxes 1 and 4 on a UK VAT return) were not. The void
  now comes off the figure the entry went into, on tax returns, the Sales Tax report
  and the VAT Return report. Filed returns keep the figures they were filed with.
- **Boxes 6 and 7 follow the line that stays on a UK VAT return.** When an invoice or
  bill was voided in the period it was posted in and only one of its two lines was
  left off the return, its value before VAT was dropped from Box 6 or 7 altogether
  while its VAT stayed in Box 1 or 4. Each line now takes its own half of the value.

### Documentation

- **Multi-currency docs cover a payment's own rate.** A new section explains typing
  your bank's rate on a payment, correcting it on a posted one, and where the
  exchange difference shows; the page also says when a manual rate applies and how
  to remove one, and no longer says a payment always locks the rate in force on its
  date. Another section, **Change the rate on a document**, covers the box on invoices,
  bills and the other documents, and when it is read-only.
- **Where the exchange rate box is.** Customers, Vendors and Banking now say that a
  foreign-currency invoice, bill, cheque or deposit has an **Exchange rate** box below
  its lines, and link to Multi-currency. The Settings → Currencies screenshot there is
  retaken to show the **Remove** button on a manual rate and the note on when a manual
  rate applies.

### Changed

- **Dependencies updated.** `livewire/livewire` 4.4.11, `laravel/passport` 13.12.0,
  `laravel/mcp` 1.3.0, `laravel/nightwatch` 1.30.7, `openspout/openspout` 5.15.4,
  `smalot/pdfparser` 2.14.0 and `resend/resend-php` 1.19.0, with the Symfony
  components they share moving from 8.1 to 8.2.0 and Guzzle to 8.6.4; `vite` 8.4.1,
  `autoprefixer` 10.7.1 and `concurrently` 10.1.0 in the front end; Pint 1.32.3,
  Pail 1.3.0 and Pao 1.1.6 among the development tools; and the setup-node action
  (7.2.0) in CI. No migrations and no configuration changes.

### Security

- **Passkey libraries updated.** `web-auth/webauthn-lib` 5.3.18,
  `spomky-labs/pki-framework` 1.6.4 and `spomky-labs/cbor-php` 3.4.3, the libraries
  behind passkey sign-in (required through `laravel/passkeys`). They fix advisories
  published on 2026-12-04 and 2026-12-05, among them GHSA-3m9m-888v-4275: an `x5c`
  sent as a CBOR map bypassed attestation chain validation. Lock file only; no other
  dependency changed.

## [1.5.3] - 2026-12-06

**Highlights.** Each organization now chooses how amounts print on its documents:
left on Automatic, French invoices, statements and reports write 1 234,56 $ and
English ones $1,234.56. French text uses the official French abbreviations
throughout, editing an attachment's description works again, and the docs
screenshots show the current sidebar. One migration, no backfills and no
configuration changes. See `UPGRADING.md`.

### Added

- **Money format.** Settings → Organizations has a **Money format** beside the paper
  size. Left on Automatic, the default, each document follows its own language: a
  French invoice, statement or report prints 1 234,56 $ and 9,975 %, an English one
  $1,234.56 and 9.975%. Until now every document printed 1,234.56, French ones
  included. Picking 1,234.56, 1 234,56 or 1.234,56 applies that format to every
  document whatever its language. It covers invoices and the other forms, statements,
  report PDFs, quantities and tax rates on them, and the amounts in customer emails.
  Screens keep 1,234.56, and cheques and slips printed on the official CRA and Revenu
  Québec forms keep those forms' layout. Migration: adds a nullable
  `companies.money_format`.

### Changed

- **French uses the official French abbreviations throughout.** French screens,
  documents and docs said CPP, EI, QPP, QPIP, CRA, ROE, GIFI, CCA and WSIB/WCB in
  places, beside RPC, AE and RRQ elsewhere, so a French pay stub mixed both. They
  now say RPC, AE, RRQ, RQAP, ARC, RE, IGRF, DPA and CSPAAT/CAT everywhere, with TPS,
  TVH, TVQ and TVP for the sales taxes. Form names that are the same in both
  languages (T4, T4A, PD7A, RL-1, TD1) are unchanged.

### Fixed

- **Editing an attachment's description works again.** On the attachments list under
  Documents, clicking a file's description did nothing: the page's description field
  and its edit action shared a name, and the browser took the field. A test now
  checks every page for such a clash.

### Documentation

- **Docs screenshots show the current app.** 150 screenshots taken before the
  Deadlines entry joined the sidebar now show it, and those of the settings pages show
  the Users and roles entry. Nine of them are retaken in full because the page itself
  had changed too, such as the customer form's Document language field. The
  organization settings screenshot shows the Money format, and an unused screenshot of
  the old members list is removed. The getting-started manual mentions the Money
  format.

## [1.5.2] - 2026-12-05

**Highlights.** Each organization now chooses the paper its PDFs print on, and Canadian
and American organizations move from A4 to Letter. Report PDFs print in the
organization's document language, so a Quebec organization's financial statements
come out in French. The in-app documentation and the getting-started manual are
refreshed for 1.5.2. One migration, no backfills and no configuration changes. See
`UPGRADING.md`.

### Added

- **Paper size.** Settings → Organizations has a **Paper size** beside the document
  language: Letter (8.5 × 11 in), Legal (8.5 × 14 in) or A4. Invoices, estimates,
  statements, receipts, reports and every other PDF print on it. Until now every PDF
  printed on A4. An organization in Canada or the United States now defaults to
  Letter, one anywhere else to A4, existing organizations included, until someone
  picks a size. Cheques, the CRA and Revenu Québec slips and the UK statutory
  accounts keep their own forms' sizes. Migration: adds a nullable
  `companies.paper_size`.

### Changed

- **Report PDFs print in the organization's document language.** The income
  statement, balance sheet, cash flow, trial balance, agings, ledgers, sales tax,
  bank reconciliation, payroll summaries and the other report PDFs were English-only.
  They are now translated, and print in the language the organization's invoices go
  out in, whether downloaded, printed, emailed or sent on a schedule. The report on
  screen stays in the viewer's language. Combined reports across several
  organizations print in the viewer's language.
- **Remittance periods and tax agencies are named in your language.** The PD7A and
  Revenu Québec remittance pages and PDFs name the period in the active language
  ("juin 2026", "T2 2026"), and the sales tax report names each agency the way the
  rest of the app does ("Agence du revenu du Canada" in French).

### Documentation

- **In-app docs audited for 1.5.2.** Every page under Help was checked against the
  app. Paper size and report-PDF language are described wherever a reader prints, and
  pages that had fallen behind now cover Delete on estimates, sales orders, sales
  receipts, bills, journal entries and tax payments, the file storage limit, the
  Upcoming deadlines card, reactivating a currency, the payroll Experimental label
  and its newer fields, the Audit log activity a custom role can be given, the site
  administration Email page, and the MCP server's Upcoming deadlines tool.
  Screenshots whose screens had changed were retaken.
- **Getting-started manual refreshed for 1.5.2.** *LineLedger: Your First Month* was
  re-run end to end: 29 of its 34 figures were retaken (the v1.5.2 footer, the
  Deadlines sidebar entry, the wizard's Payroll switch, Users and roles), the prose
  matches the current app, and the PDF is rebuilt on Letter paper.

### Fixed

- **`composer update` without dev packages.** The `post-update-cmd` hook ran
  `php artisan boost:update` unconditionally; on a production server without dev
  packages Boost isn't installed, so the command failed and the failure reached the
  error tracker even though the hook ignored it. The hook now runs it only when
  `vendor/laravel/boost` exists.

## [1.5.1] - 2026-12-04

**Highlights.** A security patch. Laravel moves to 13.45 for a numeric-validation
advisory, and a foreign currency you deactivate under Settings → Currencies can be
reactivated there again. No migrations, no backfills and no configuration changes.
See `UPGRADING.md`.

### Security

- **`laravel/framework` 13.45.0.** Fixes GHSA-c25c-x5r7-2v5m (CVE-2026-142610,
  high): numeric validation could spend excessive resources on input with an extreme
  exponent. Every version from 13.0.0 before 13.44.1 is affected, 1.5.0's 13.43.0
  included. No other dependency changed.

### Fixed

- **Reactivate a foreign currency.** Deactivating a currency under Settings →
  Currencies was one-way: the row showed no action once inactive, and the Enable
  list left the currency out because the organization already had it. An inactive
  currency now shows **Reactivate**, which turns it back on with the same AR and AP
  control accounts it had before rather than creating new ones.

## [1.5.0] - 2026-12-03

**Highlights.** Users and roles in the manner of QuickBooks Desktop Enterprise, with
API keys and MCP connections held to the same permissions; Delete as QuickBooks
Desktop does it, for every transaction you can void and for list records nobody uses,
with a Voided/Deleted Transactions report and the audit log keeping what was deleted;
a filing and payment deadlines calendar; nightly organization backups, with
`backup:verify` to prove they restore; an MCP server that reads what is on an invoice;
and security fixes that keep organizations sharing an installation further apart.
Anyone hosting people who don't all trust each other should upgrade.

Before upgrading, know that **`INBOUND_EMAIL_ENABLED` must now be `true` if you forward
documents by email**, that bank-statement AI is off for each organization until it is
turned on, and that `app:upgrade` permanently removes the drafts earlier releases only
hid. Eight migrations and two new `app:upgrade` steps. See `UPGRADING.md`.

**Payroll for 2027 is not in this release.** LineLedger calculates payroll for pay
dates through December 31, 2026 and refuses later ones rather than use superseded
rates. The 2027 tables and further payroll improvements will come in a future
release, once Revenu Québec publishes its 2027 *Source Deduction Table for Québec
Income Tax* (TP-1015.TI-V), expected soon.

### Added

- **Users and roles.** Settings → Users and roles replaces the member list on
  the organization page, in the manner of QuickBooks Desktop Enterprise:
  - **Roles** say what people may do, area by area and activity by activity:
    None, Full, or Partial with View, Create, Modify, Delete, Print and View
    balance ticked. Fifteen predefined roles come with every organization
    (Full Access, Accountant, External Accountant, Bookkeeper, Accounts
    Receivable, Sales, Accounts Payable, Purchasing, Banking, Inventory, Payroll
    Manager, Payroll Processor, Time Tracking, Fundraising and View-only). Their
    permissions can be edited and reset to the default; their names can't. New
    roles can start blank or as a copy of another.
  - **Users** hold one or more roles, and may do whatever any of them allows.
    Invitations name the roles too. The Owner keeps full access and isn't
    assigned roles.
  - **Permission access by roles** (Reports → Accountant & Taxes) sets every
    activity against the roles you pick, with a CSV export.
  - Narrowing a role, or a user's roles, asks first and signs out whoever loses
    access. Nobody but the Owner can hand out more than they hold, change their
    own roles or edit a role they hold.
  - What a role can't do isn't offered: the sidebar leaves out pages it can't
    open, and New, Edit, Void and Delete buttons are hidden instead of
    answering "403". Someone who may create but not change a record lands on
    its page after saving rather than its edit form.
  - Balances need **View balance**: cash, receivables and payables on the
    dashboard, the chart of accounts' balance column, account balances in
    search, the API (`balance_cents` is `null`) and the MCP chart of accounts
    and contact lookups. Net income and the dashboard charts need financial
    reports, and each daily insight shows only to people who can open the
    report it points to.
  - Payroll detail on the general ledger (employee names on payroll cheques and
    net-pay lines, and the link to the pay run) shows only to people who can
    open pay runs; everyone else sees "Payroll" with the amount.
- **The API and MCP follow the same permissions.** An API key can do no more
  than the person who created it may do now, and stops working for anything
  they lose. MCP connections made with an API key are held to their creator's
  permissions too; until now they skipped section checks.
- **Delete a transaction, as in QuickBooks Desktop** (#241). Invoices, sales
  receipts and customer payments now have **Delete** in their Actions menu,
  whether draft, posted or voided. A deleted transaction leaves your books and
  every report as if it was never entered: its lines and journal entries go
  (for a voided one, the void's reversing entry too), any stock it moved comes
  back, and a payment's invoices show as owing again. Nothing disappears
  without a trace:
  - the audit log records each deletion with a full copy of what was deleted,
    who deleted it, when and why, and its chain still verifies;
  - the new **Voided/Deleted Transactions** report (Accountant & Taxes) lists
    every transaction voided or deleted in a period, and opens a deleted one
    as it stood, struck through, with its audit trail. An old link to a
    deleted document opens that record too;
  - a deleted document's number, and its journal entry's number, are never
    handed out again automatically.

  The confirmation lists anything that has to be dealt with first, with a link
  to each: a payment applied to the invoice, a deposit holding the receipt, a
  refund of a payment's credit, a fixed asset made from it, a completed bank
  reconciliation or a filed tax return that includes it, stock of an item on it
  that has moved since, a Stripe card payment, or an official donation receipt.
  A transaction dated in a closed period needs the same override as any other
  change there. Delete uses the role's existing **Delete** permission (the one
  Void uses). An owner can switch off deleting posted and voided transactions
  under organization settings, for void-only books; drafts can always be
  deleted. Deleting a draft is now a real delete everywhere it is offered,
  rather than hiding the row.
- **Delete for every other transaction you can void** (#241). Credit memos, bills
  and reimbursements, bill payments, vendor credits, expenses, cheques,
  deposits, transfers and manual journal entries now have Delete, whether
  draft, posted or voided, and so do estimates, sales orders and purchase
  orders. Deleting a bill payment shows its bills as owing again; deleting a
  deposit returns its payments to Undeposited Funds; deleting a bank-feed
  journal entry puts its statement line back for review; deleting a bill or
  expense the inbox made sends the inbox document back to review with its
  file. It is refused, with a link, while a payment is applied to the bill, a
  refund pays back the credit memo, an invoice or bill came from the order, an
  accrual reversal points at the journal entry, or the payment is in a year
  whose T4A slips are finalized. A voided journal entry's reversal goes with
  it, never on its own. A deleted cheque's number stays spent on its bank
  account. "Delete draft" on journal entries and reimbursements is now this
  Delete, and removes the draft for real. If a document is posted or voided
  elsewhere while its Delete dialog is open, confirming shows what deleting it
  would do now and asks again.
- **The API can delete.** `DELETE /api/v1/{resource}/{id}?permanent=true`
  deletes any invoice, receipt, credit memo, bill, bill payment, cheque,
  deposit, transfer or journal entry as if it was never entered (204), with an
  optional `reason`. It answers 409 with a `blockers` list when something still
  depends on the document, and 422 for a closed period (the API never
  overrides one). New `POST …/void` endpoints void a posted document. Plain
  `DELETE` keeps voiding a posted document for now, with a `Deprecation`
  header pointing at `POST …/void`; on a draft it now deletes it for real and
  keeps the record. The deleted transaction's page says when a delete came
  through the API.
- **Delete stock adjustments, tax payments, donations and grants.** A stock
  adjustment comes out with its stock movements while nothing has moved that
  item since; the Stock adjustments list has a delete button on each row. A
  grant goes with its award entry and every revenue recognition. A donation
  takes its draft official receipt with it, but one an official receipt was
  issued for (or issued and later voided) can only be voided, as CRA rules
  require. A tax payment the filed return's snapshot includes is refused. The
  API's `DELETE …?permanent=true` covers stock adjustments and tax payments
  too.
- **Delete list records nobody uses.** An account, customer, vendor, employee,
  item, tax code, payment method, payment term, class, location, fund or asset
  category entered by mistake can be deleted once it is inactive and nothing
  uses it (no transaction, template, budget or saved report names it). The
  list pages show a delete button on inactive rows; a refusal says what still
  uses the record. An employee never paid goes with their payroll setup, a
  bundle with its own components. The audit log keeps a copy.
- **API:** `DELETE` on items, asset categories, accounts, contacts, tax codes,
  payment methods and terms now removes the record for good, and refuses
  (409) one that is still used or that the app relies on. It doesn't require
  the record to be inactive first. Contacts were previously soft-deleted.
- **Delete pay runs, payroll cheques and remittances.** Payroll's delete is
  the strictest: a posted pay run can be deleted only while no later posted
  run in the year pays the same employees (delete newest first), no recorded
  remittance covers its pay date, its T4 and RL-1 slips aren't finalized and
  none of its cheques is posted. Deleting it reverses the vacation and
  time-off it accrued and releases its time entries; its draft and voided
  cheques go with it. A deleted payroll cheque reopens a Paid run and frees
  the employee for a new cheque. Deleted payroll records are shown only to
  members who can open pay runs.
- **Upgrade: finish the deletes earlier releases only hid.** `app:upgrade`
  runs a new step, `deletions:purge-soft-deleted`. Drafts that Delete draft
  only hid before (soft delete) are removed for good. Each one leaves a
  "Draft (earlier release)" record on the Voided/Deleted Transactions
  report and in the audit log, and its number stays reserved. A soft-deleted
  row that holds a journal entry or a Stripe payment is listed and left
  alone. Soft-deleted accounts, contacts, items and asset categories nothing
  uses are deleted. Ones still in use come back as inactive (the contact API
  used to hide contacts that had history), so their documents open again.
  `--dry-run` reports what it would do.
- `integrity:check` reports a journal entry whose invoice, sales receipt or
  payment no longer exists, and a posted or voided one whose journal entry
  no longer exists.
- **Deadlines: a filing and payment calendar for each organization.** A new
  Deadlines item sits under Dashboard in the sidebar. Each deadline (a GST/HST
  return, a PST remittance, payroll source deductions, WCB reports, employer
  health tax, corporate instalments, a licence renewal) has a schedule:
  - Its periods (monthly, quarterly, every N weeks or months, yearly, or set
    dates each year, from a first period start).
  - When each period is due (N months after it ends, on the same day, a set
    day or the last day of the month, plus N days), and whether a weekend due
    date moves to the Friday before or the Monday after.
  - When it stops, and the date to track it from.

  The deadline's form previews the next six due dates as you type. Each due date
  is assigned to a staff member and marked done with who did it, on what date,
  the amount, a confirmation number, notes and the receipt or confirmation
  file. A due date can also be marked not required, moved, reassigned or
  reopened. Edited due dates keep their changes when the schedule changes.
  The page has four views: a month calendar, a list grouped by overdue, this
  week, the next 30 days and later, a fiscal-year tracker laid out like a
  filing spreadsheet, and every deadline with its schedule in words.
- **Add suggested deadlines.** LineLedger proposes the deadlines an
  organization probably has, from its country, province or state, organization
  type, fiscal year and payroll settings, plus a few choices it doesn't store,
  such as the GST/HST filing period and the VAT stagger. Each suggestion cites
  the official page its rule comes from:
  - Canada: GST/HST, BC, Saskatchewan and Manitoba PST, QST, CRA and Revenu
    Québec source deductions, T4/T4A and RL-1, WorkSafeBC, BC and Ontario
    employer health tax, the T2 return, balance and instalments,
    T1/T2125, T3010, T1044, T5013 and T5018.
  - UK: VAT, PAYE, Corporation Tax, CT600, Companies House accounts and the
    confirmation statement, and Self Assessment.
  - US: Forms 941, 940, W-2, 1099-NEC, 1040-ES, 1120, 1120-S, 1065 and 990,
    plus a state sales tax template.
- **Deadline emails.** The assignee gets a reminder on the days each deadline
  asks for (7 days and 1 day before by default), then an overdue reminder the
  day after and weekly up to four times. Each member can also get a daily or
  weekly summary, and can turn either off under Email settings. A new hourly
  `deadlines:notify` command sends them, once a day per organization from 07:00
  in its own timezone. It never sends one twice and never sends a catch-up
  burst. A Dashboard card lists what's coming up, and the sidebar item shows
  how many deadlines are overdue or due this week.
- **New permission: Deadlines** (View, Create, Modify, Delete), under Reports in
  the role editor. Full Access, Accountant, Bookkeeper and External Accountant
  get it in full, View-only can view, and Payroll Manager can view and complete.
  **Roles you have customized don't get it automatically; grant it under
  Settings → Users and roles.** Removing someone, or taking away their access,
  unassigns their open deadlines.
- The Business Q&A MCP server gains `upcoming-deadlines-tool` (read-only).
- **Nightly organization backups from the command line, and a way to prove
  they restore.**
  - `backup:export` now takes organizations by slug as well as id, several at
    once, or `--all`.
  - With `--output=<dir>` it writes each backup straight into a directory,
    which suits a nightly cron:
    - each file lands at `<dir>/<slug>/<slug>-<UTC time>Z.zip`, written
      atomically and readable by its owner only;
    - a `sha256sum`-format checksum sits beside it;
    - `--keep=<n>` deletes all but each organization's newest *n*.
  - Without `--output` it makes the in-app backup as before.
  - The new `backup:verify <zip>…` proves a backup restores, and restores
    completely:
    - It checks the ZIP itself: every table file is present and matches its
      recorded hash and row count, every attachment file is inside, every
      reference resolves, the books balance and the audit chain is intact.
    - Then it restores the backup for real inside a database transaction that
      is always rolled back. It compares every restored row with the backup,
      column by column, and checks the copy's account totals, ledger integrity
      and files.
    - `--quick` skips the trial restore. `--json` is for scripts.
  - `backup:export --verify` does the same for each backup it has just made.
    Every command exits non-zero on a failure, so a scheduler can alert on it.
  - `backup:import` is now also `backup:restore`. It takes `--owner=<id or
    email>`, and with `--verify` it compares the restored organization with the
    backup. See README → Backups.
- **The Business Q&A MCP server can read what is on an invoice.** Three new
  read-only tools: `get-invoice-tool` returns one invoice in full — every line
  as typed (description, quantity, unit price, account, tax codes and G/P/E
  tax flags, and whether the line is a service, a pass-through disbursement or
  tax), tax by code, totals, the payments applied, the balance due and the
  customer's address — as text or, with `format: json`, as one object;
  `invoice-lines-tool` searches lines across invoices by item, customer,
  description, account and dates, with counts and totals; and
  `customer-payments-tool` lists a customer's payments and what each paid,
  card and cheque refunds, credit memos, and the credit they still hold. An
  assistant no longer has to rebuild an invoice from account ledgers.
- **`find-contact-tool` returns contact details:** billing and shipping
  address, email, phone, terms and API id, shown only to a connection that may
  view that customer or vendor. Tax numbers and notes stay out.
- **`account-balance-tool` pages and filters.** `limit` (up to 500) and
  `offset` replace the fixed ten most recent lines, the answer says how many
  more there are, and `contact` and `reference` (an entry number, or a
  document number in the memo) narrow the lines. On a payroll line hidden from
  the connection, `reference` and `contact` match the entry number only.
- **`list-invoices-tool`** shows each invoice's API id and balance due and
  filters by invoice number.
- **An installation can limit each organization's file storage.**
  `ATTACHMENT_QUOTA_MB` caps the attachments an organization keeps: receipts,
  bills, statements, documents and every other uploaded file. An upload that
  won't fit is refused, with how much of the limit is used, on every upload
  screen, the bank statement import and emailed receipts; deleting files frees
  space at once. The Documents page shows the usage. Backups and logos don't
  count. Unset, there's no limit, as before.
- **Long jobs can have a queue of their own.** `HEAVY_QUEUE` names the queue for
  backups, restores, QuickBooks ledger replays and bank statement imports, so one
  organization's import doesn't hold up everyone's mail. It needs a worker of its
  own; unset, they run on the default queue as before.
- **The signed-out pages name their site's country.** On an operator's
  per-country sites (`APP_URL_CA` / `_US` / `_GB`), the sign-in, registration
  and password pages show the site's country under the logo. They also say that
  each country's site has separate accounts that can't be moved, and link the
  other countries' sites. An installation on any other host shows nothing new.
- **An installation can limit the countries new organizations are created in.**
  `COMPANY_COUNTRIES` lists any of `CA`, `US` and `GB`; left empty, all three
  are offered, as before. The setup wizard and the organizations page then offer
  only those countries, and a restore refuses a backup of an organization from
  anywhere else. For an operator running one site per country (`APP_URL_CA` /
  `_US` / `_GB`), both point to the sibling site that hosts the other countries,
  and the signed-out country banner lists first the sibling matching Cloudflare's
  `CF-IPCountry` header. Organizations already on the installation are
  unaffected.
- **Features can be kept behind two-factor authentication.**
  `TWO_FACTOR_REQUIRED_FOR` lists any of `customer_email` (every email to a
  customer or employee: invoices, reminders, statements, portal sign-in links,
  report emails to people outside the organization, recurring auto-email),
  `ai` (receipt OCR, AI categorization, AI bank import, AI daily insights),
  `invitations`, `api` (creating API keys, connecting an assistant over MCP)
  and `stripe_connect`. A listed feature runs only once the organization's
  owner, and whoever is using it, has turned on two-factor authentication.
  Until then the person is told so and pointed at Settings → Security, AI
  falls back to the built-in path, scheduled reminders and report emails to
  outsiders wait, and any customer email that gets past those is held when it
  would be sent. The switches, Invite, Create API key, Connect Stripe and the
  email dialogs show the requirement. Empty, the default, changes nothing.
- **Organization backups can be restored on a server shared by unrelated
  customers.** With `RESTORE_USER_MATCHING=restorer`, a restore matches only
  the person restoring by email; every other user in the backup is attributed
  to them, as an unmatched user always was, so a crafted backup can no longer
  confirm that someone else has an account on the server or make them a member
  of the copy. `instance`, the default, matches as before.
- **Bank-statement import has its own AI switch per organization.** With
  `BANK_IMPORT_AI_ENABLED` and a key set, **Use AI to read bank statements** on
  the organization's edit page decides whether that organization's statements
  may go to Anthropic.
- **An organization can be made read-only**, for a hosting layer to build on
  (`App\Contracts\CompanyAccess`; a self-hosted install never has one). Every
  member, the Owner included, can then only look: pages, the API and MCP
  refuse every change and nothing can be posted or voided. The organization's
  scheduled work (recurring documents, depreciation, payment reminders,
  scheduled reports, deadline emails, time-off accrual, daily insights) and
  inbound email skip it. Reports still run, the Owner can still export a backup
  or delete the organization, and members can still raise a support ticket and
  manage their own account. A card payment Stripe has already settled is still
  recorded. Its pages carry the notice the hosting layer gives.
- **A self-hosted install can let people in without confirming their email.**
  `REQUIRE_EMAIL_VERIFICATION=false` lets every account create or join an
  organization straight away: registration sends no verification email,
  changing an address doesn't lock anyone out, and the "verify your email"
  page sends people on. New installs from the Docker `.env` template, the
  Droplet and App Platform start with it off, so a server without working mail
  doesn't strand anyone. Unset, it stays on: the hosted service and existing
  installs keep requiring verification as before. With it off, an address
  still only counts as verified once its owner follows a link sent to it (or a
  site admin marks it), joining an organization still takes the invitation's
  emailed link, and a password reset on an unverified account marks it
  verified.

### Changed

- **Payroll is marked experimental.** An Experimental badge and a notice show wherever
  payroll is switched on or reached, and whoever turns payroll on for an organization
  confirms they understand and will check its results before paying employees or
  filing. Organizations already using payroll aren't asked. The calculations are
  unchanged.
- **Organization backups now include budgets and the bank feed.** Budgets,
  saved bank-import mappings, imported statements and their lines were left out
  of backups. That meant the bank-feed review queue, and the fingerprints that
  stop a re-imported statement from creating duplicates, were lost on restore.
- **Backups keep employee portal passwords.** Every restored employee used to
  lose portal access until someone reset their password. A backup now reads
  every table from a single consistent snapshot on MySQL, and records which
  attachments had no file when it was taken.
- **A restore refuses a damaged backup** that its per-file checks used to let
  through: a table file the manifest lists but the ZIP lacks, a table file the
  manifest doesn't list, or a `users.json` that doesn't match its hash.
- **Deleting an organization now erases its data after a 30-day grace period.**
  When an owner deletes an organization, members still lose access at once, but
  the organization used to stay in the database until a site admin purged it by
  hand, even though the dialog said it was permanently deleted. It now gets a
  purge date, and a new daily job, `companies:purge-deleted` (03:00), erases it
  for good once that date passes: its ledger, documents, attachments, backups
  and logos. `COMPANY_PURGE_AFTER_DAYS` (`config/companies.php`) sets the grace
  period. Until it ends, a site admin can restore the organization from Site
  Admin → Companies, and restoring cancels the purge; the Deleted banner there
  shows the date. The delete dialog now says all this, and the delete is
  recorded in the security log. Organizations a site admin marks as deleted, and
  ones deleted before this release, get no purge date and are left for an admin
  to restore or purge.
- **The AI features now run on Claude Sonnet 5.5.** Receipt reading, AI
  categorization, AI bank import and AI daily insights default to
  `claude-sonnet-5-5` (was `claude-sonnet-4-6`). Their answers now come back
  as structured JSON, which the newer model requires. New
  `INBOX_OCR_EFFORT`, `BANK_IMPORT_AI_EFFORT` and `INSIGHTS_AI_EFFORT` settings
  set how much it thinks, `low` by default; leave one empty for a model without
  effort support. When the model declines a request or its answer is cut off,
  the feature falls back to manual entry or the built-in wording, as on any
  other failure, without telling the user to try again.
- **Bank-statement AI is off for each organization until it is turned on.**
  Setting `BANK_IMPORT_AI_ENABLED` used to send every organization's
  unreadable statements to Anthropic; now an organization's Owner (or anyone
  who can change its settings) turns on **Use AI to read bank statements**
  first, as with receipt reading and AI daily insights.
- **`INBOUND_EMAIL_ENABLED` is now the switch it was documented as.** It was
  never read, so the inbound-email webhook answered whenever an organization
  had turned email forwarding on. While it is `false`, the default, the
  webhook answers 404: set it to `true` if you forward documents by email.
- **Mail sent through Resend waits for a free slot.** Resend refuses more than 10
  requests a second; LineLedger now sends 5 a second by default, shared by every worker
  (`RESEND_PER_SECOND`, `0` turns it off).
- **CI boots the self-host stack on every image before publishing it**, both without
  `APP_KEY` and through the documented `key:generate` step.

### Fixed

- **Restored organizations are now exact copies.** A restore copied some
  references with the ids they had in the original organization, wherever the
  row they named was restored later. On the same server those ids named the
  original's rows; on another server they named nothing, or failed the restore
  outright. Affected:
  - the source document of every posted journal entry;
  - a voided entry's link to its reversal;
  - the record each audit-trail row is about;
  - a stock adjustment's stock movements, so voiding a restored adjustment
    reversed its entry but not its stock;
  - the FIFO layers a sale consumed;
  - an inbox document's link to its item;
  - parent accounts, contacts, item categories and folders created after
    their children.

  These references are now completed once every table is in.
- **Ids inside settings are now remapped:**
  - a reconciliation's marked lines;
  - a tax return's excluded lines;
  - the remembered reconciliation accounts;
  - the last bank account a screen showed;
  - a saved report's account, contact, class, location and fund filters.

  A reference to a record deleted before the backup now restores empty rather
  than pointing elsewhere.
- **A restore next to the original no longer shares its logo files.** Before,
  changing or purging either organization's logo deleted the other's.
- **A restore no longer fails on certain users and settings:**
  - two people from the backup who have no account on this server had
    preferences that collided, so the restore failed. Those preferences are
    now left out;
  - a text or yes/no user preference failed the whole restore on MySQL.
- **A backup of a deleted organization restores as a live one.** Previously
  the copy came back deleted.
- A queue worker no longer keeps an organization bound after exporting it.
- A failed `backup:import --sync` is marked failed rather than left running.
- **The reversing entry a void writes is now locked in the journal.** It
  carried no source, so the journal treated it as a manual entry: anyone could
  void it (bringing the voided document's amounts back), reverse it, edit it
  or change its header. The journal page now withholds those actions, the
  journal form sends you back to the entry, and the API refuses a `PATCH` (409)
  or `DELETE` (422). The voided original keeps managing it.
- **`DELETE /api/v1/journal-entries/{id}` no longer voids an entry another
  document created.** On an invoice's, a bill's or a filed return's posted
  entry it voided the entry behind the document's back, leaving the document
  posted on top of a voided entry. It now answers 422, as it already did for a
  draft; void the document instead.
- **The API no longer deletes list records that are still in use.**
  `DELETE` on a tax code, payment method or payment terms erased it from every
  posted document line and ledger line that named it, and on a customer,
  vendor, employee or account it soft-deleted a record documents still pointed
  at. Each now answers 409, naming where the record is used; deactivate it
  instead. A system account (Accounts Receivable, Undeposited Funds, …) can no
  longer be deleted through the API at all. Unused records still delete.
- `list-invoices-tool` labelled a foreign-currency invoice's total as home
  currency; totals now print in the invoice's own currency.
- MCP name searches (`find-contact-tool` and the new tools) treat `%` and `_`
  literally on SQLite too, not only on MySQL.
- **The audit log no longer hides the evening's entries.** Its From and To
  dates are days in the organization's timezone, but the log compared them as
  UTC days, so for an organization west of UTC everything recorded between UTC
  midnight and local midnight (from 7 pm in Toronto, 4 pm in Vancouver) was
  missing until the next day. The dates now cover the organization's own days,
  and the times in both tables are shown in its timezone.
- **You can no longer delete your account while you own an organization.** It
  left the organization with no owner, so nobody could run it or delete it.
  Settings → Profile now lists the organizations you own; delete them first.
- **Receipt reading is offered only when the server can do it.** Settings →
  Inbox email showed the switch even when the operator hadn't turned receipt
  reading on, so turning it on did nothing.

### Security

- **Registering someone else's email address no longer leads to their
  access.** Three places trusted an address without proof that its owner set
  it:
  - A password reset on an account whose address was never verified now signs
    out its other sessions and revokes its OAuth (MCP) tokens, pending
    authorization codes and passkeys, and the security log records it as
    `account_reclaimed`. Before, someone who registered a person's address
    first could keep a session or MCP connection open and share whatever that
    person created or joined after reclaiming the account with a reset.
    Two-factor authentication and API keys are left alone.
  - Restoring a backup with `RESTORE_USER_MATCHING=instance` matches its users
    only to accounts with a verified address. An unverified account is treated
    like no account: its work is attributed to whoever restores, and it doesn't
    become a member of the copy.
  - Only a member's verified address counts as the organization's own when
    deciding whether email goes outside it, so a member can't switch their
    address to a customer's to get past the `customer_email` two-factor hold.
- **Organizations sharing an installation are kept further apart.** Anyone who
  runs LineLedger for people who don't all trust each other should upgrade; some
  of these could reach another organization's data.
  - Restoring a backup accepts only what a backup of this app contains: known
    columns, numeric ids, the types the app has, and files in the new
    organization's own folder. How much it may unpack to and how often someone may
    start one are limited (`RESTORE_MAX_UNPACKED_MB`, `RESTORES_PER_HOUR`,
    `BACKUPS_PER_DAY`), the files count toward `ATTACHMENT_QUOTA_MB`, a logo must
    be an image, and backups have unguessable names.
  - A queue worker starts each job with no organization bound, and a QuickBooks
    ledger replay runs in its own.
  - Lines, and the contacts, classes, items and funds they name, are always looked
    up within the organization, and an entry naming another organization's is
    refused when it posts.
  - The security log files an event under the organization it happened in. An
    organization no longer sees events about another one, or about the site's
    operator. Sign-ins are listed for people in one organization only.
- **Roles are enforced in more places.** A combined report group needs view access
  to financial reports in every organization in it (and Print to export), and
  meets each one's two-factor policy. Ticking, cancelling and undoing a bank
  reconciliation, filing a tax return and changing the invoice columns need
  Modify. The customer, vendor and employee pages open only their own kind of
  contact.
- **Changing the email address someone signs in to a portal with needs access to
  their record,** wherever it is changed from, and so does merging them. The
  change drops their portal password and unused sign-in links, and an employee is
  told at the old address.
- **API keys end with the account that made them.** Deleting an account revokes
  its keys and withdraws its unaccepted invitations, as removing a member does.
  A key whose maker is gone can do nothing; one made with no maker (the console)
  keeps its scopes as its only limit.
- **Invitations need a confirmed address**, and their codes never reach another
  member's browser. A verification link confirms only the address it was sent to,
  even if the address changes while it is being followed.
- **Public forms are limited by who they reach.** Portal sign-in links: 3 an hour
  per person and 60 per organization. Employee portal passwords: 10 tries an hour
  per account. Verification mail, address changes and support tickets are limited
  per account, and the MCP servers per connection and organization. A document or
  statement goes to at most 10 addresses, CC and BCC included. A password reset
  request answers the same for any address, and a portal nobody can sign in to is
  not found.
- **Text in emails is never read as Markdown**, so a name or message can't become
  a link or a remote image.

## [1.4.6] - 2026-12-01

**Highlights.** A small patch for self-hosters. `php artisan user:verify` lets an
account past "verify your email" when its link can't arrive, and the Docker guide
now says what to do when a verification email or a password reset never comes. No
migrations, no backfills and no configuration changes. See `UPGRADING.md`.

### Added

- **`php artisan user:verify <email>`.** A new account can't create its
  organization until it confirms its email address, and when mail isn't set up or
  isn't delivering, the link never comes. Site admins could already mark another
  account verified from `/admin` → Users; this does it from the server, which also
  covers a site admin stuck at the same page. It writes the security-log entry the
  admin action writes, with the console as the actor, finds the address whatever
  case it is typed in, and warns when the account is disabled and so still can't
  sign in.

### Changed

- **The Docker guide covers emails that never arrive.** README → Self-hosting with
  Docker → "If the verification email never arrives" gives the command, the admin
  action, how to see the mailer's error from `/admin` → Email, and how to set a new
  password from the server when no reset link can arrive. `docker/.env.example`
  points to the command from its mail settings.

## [1.4.5] - 2026-11-30

**Highlights.** A security patch. The Symfony components LineLedger runs on are
updated to 8.1.12 and the passkey library to 5.3.17, for advisories published in
November 2026. Invoices also take a Customer PO # through the API, credit memos
take negative quantities, and the Docker guide says what to do when the app
container won't start. The open Dependabot updates come along, including
Laravel 13.43. No migrations, no backfills and no configuration changes. An API
integration that saved a zero-total credit memo as a draft now gets a 422. See
`UPGRADING.md`.

### Added

- **Invoices take a Customer PO # through the API.** `POST` and `PATCH
  /api/v1/invoices` accept `customer_po` (up to 100 characters) and the invoice
  response returns it. It is the same "Customer PO #" the invoice form has always
  had; the API used to drop it without saying so.

### Changed

- **Credit memo lines take a negative quantity.** When a credit memo refunds one
  service and re-charges the customer for a substituted one, enter the re-charge
  as its own line with a quantity of -1 at the service's price. Sales by Item
  then counts that item as sold, in both quantity and amount, instead of the
  credit memo hiding the sale. The web form and `POST`/`PATCH
  /api/v1/credit-memos` both accept it; the API still refuses a quantity of zero
  (`"0.00"` included) and keeps `unit_price_cents` at 0 or above. Quantities are
  held to ±1,000,000 on both.
- **A credit memo's total must be greater than zero before it is saved.** The
  web form checks the Total it shows, tax included, on Save draft as well as on
  Post credit memo, and puts the error on the lines before anything is saved.
  It used to save the lines and then fail when the memo posted, which left an
  edited posted memo with lines its journal entry did not match. The API
  answers `422` naming `lines` ("The credit memo total must be greater than
  zero."), checked on the pre-tax subtotal as invoices are. **An integration
  that saved a zero-total credit memo as a draft (`"post": false`) now gets
  that 422**; posting one always failed.
- **Negative credit memo legs post as credits.** A credit memo line that nets
  negative on its account (a negative quantity, or the negative unit price the
  web form already accepted) now writes a credit to that account, and to tax
  payable when the line is taxed, rather than a negative debit. This applies to
  first posts and reposts, and voiding reverses it. A percentage discount on a
  negative-quantity line is ignored, as on every document (the line-discount
  rule is shared), so enter the re-charge at its net price.
- **The Docker guide says what to do when the app container won't start.**
  Compose reports every boot failure as `container lineledger-app-1 is
  unhealthy`, which hides the reason. README → Self-hosting with Docker now
  points to `docker compose logs app` and covers the usual causes: `APP_KEY`
  never pasted into `.env`, a database password changed after the first boot,
  and the 400 a browser gets on a host `APP_URL` doesn't name.
- **Dependencies updated.** `laravel/framework` 13.43.0, `laravel/fortify`
  1.43.0 with `laravel/passkeys` 0.3.0, `livewire/livewire` 4.4.9 and
  `livewire/flux` 2.22.0, `laravel/mcp` 1.2.1, `laravel/tinker` 3.2.0,
  `stripe/stripe-php` 23.1.0, `openspout/openspout` 5.15.2 and `setasign/fpdi`
  2.6.10; `chart.js` 4.6.2 and `autoprefixer` 10.7.0 in the front end; and the
  dependency-review (5.0.1) and CodeQL SARIF upload (4.39.5) actions in CI.

### Security

- **Symfony components updated to 8.1.12**: `http-kernel`, `http-foundation`,
  `mailer`, `mime`, `routing`, `serializer`, `property-access`,
  `property-info`, `string`, `type-info` and `var-dumper`, with
  `egulias/email-validator` 4.0.5. Only `composer.lock` changed. The advisories
  it fixes, all in versions before 8.1.12:
  - Inline fragments let untrusted forwarded headers change the URLs that
    `asset()` and `absolute_url()` build, an incomplete fix for CVE-2026-123339
    ([CVE-2026-133743](https://symfony.com/cve-2026-133743)).
  - A man in the middle could get around the mailer's `require_tls`
    ([CVE-2026-133751](https://symfony.com/cve-2026-133751)) and inject replies
    right after STARTTLS that the mailer trusted
    ([CVE-2026-133755](https://symfony.com/cve-2026-133755)).
  - The URL generator could still build URLs to another host, an incomplete fix
    for CVE-2026-45065 ([CVE-2026-133746](https://symfony.com/cve-2026-133746)),
    including through host placeholder values
    ([CVE-2026-133754](https://symfony.com/cve-2026-133754)).
  - The serializer, which passkey sign-in uses to read what the browser sends,
    didn't enforce `#[Ignore]` on the class a discriminator map or
    `object_to_populate` picks
    ([CVE-2026-133752](https://symfony.com/cve-2026-133752)), and its CSV
    encoder let a small payload crash PHP
    ([CVE-2026-133761](https://symfony.com/cve-2026-133761)). LineLedger
    doesn't decode CSV with it.
- **`web-auth/webauthn-lib`, the passkey library, updated to 5.3.17.** Only
  `composer.lock` changed. The advisories it fixes, all in versions before
  5.3.13:
  - CBOR data could make the server allocate memory before checking the length
    it declares, a denial of service
    ([GHSA-rxc4-cg58-jrpw](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-rxc4-cg58-jrpw)).
  - The decoy credentials offered for unknown users could be told apart from
    real ones, revealing which emails have an account
    ([GHSA-8gvp-8vj9-p3q7](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-8gvp-8vj9-p3q7)).
  - Attestation certificates sent as PEM text allowed forged packed and TPM
    attestations and an unauthenticated denial of service
    ([GHSA-c9p6-r72h-rp3x](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-c9p6-r72h-rp3x)).
  - Three metadata-service checks: a REVOKED status report could be ignored
    ([GHSA-p8cj-mmjr-5c2m](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-p8cj-mmjr-5c2m)),
    the attestation trust path went unverified under the null AAGUID
    ([GHSA-2jv3-c2vg-rhc4](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-2jv3-c2vg-rhc4)),
    and a metadata BLOB that does not chain to a trust anchor was accepted
    ([GHSA-p653-gg6c-rrjw](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-p653-gg6c-rrjw)).

## [1.4.4] - 2026-11-17

**Highlights.** The GIFI Statement now uses the CRA's codes and names, and
downloads as a GIFI file (.gfi) that tax software imports. QuickBooks
sub-accounts keep their parents on import, payment and tax pickers accept only
what they offer, and release candidates get a next channel of their own.
`laravel/framework` and `phpseclib` are updated for two advisories. One
migration, which moves accounts off mislabelled GIFI codes; no backfills and no
configuration changes. An API integration that records a receipt or bill
payment on an account other than a bank, card or Undeposited Funds now gets a
422. See `UPGRADING.md`.

### Added

- **A next channel for release candidates.** Release candidates such as
  `1.5.0-rc.1` go to a `next` channel only. A Docker install joins it with
  `LINELEDGER_VERSION=next`, a Droplet with `lineledger channel next` (or
  `LINELEDGER_CHANNEL=next` for the installer), App Platform with
  `./deploy.sh --tag next`, and Forge by deploying the `next` branch. Stable
  installs never see a release candidate. README → Release channels explains
  both channels, and the new `RELEASING.md` is the maintainer's runbook.
- **A GIFI file for tax software.** The GIFI Statement's Download menu now
  writes the standard GIFI file (.gfi, the "fichier IGRF" in French) that
  DT Max, Taxprep, ProFile, TaxCycle and Pro Tax import Schedule 100 and
  Schedule 125 from. It is refused, with the reason, while an account is under
  Unassigned accounts, the balance sheet is out of balance, or the period is
  not a fiscal year. Notes to the financial statements are not included.

### Changed

- **The `latest` image follows the newest final release by version.** It used
  to move to whichever release tag was pushed last. A release candidate would
  have moved it, and so would a patch to an older line.
- **`lineledger upgrade` never moves a Droplet backwards on its own.** With no
  version given, it leaves the install alone when the channel's newest release
  is older than the one installed. Naming a release still works, and points at
  the rollback steps first.
- **Current assets can use the Use to pay expenses switch.** It is off by
  default. A petty-cash account kept as a current asset now works under Paid from
  on both the Expense form and inbox review, once switched on.
- **The API holds receipts and bill payments to the accounts it documents.**
  `deposit_to_account_id` must be a bank or Undeposited Funds account, and
  `paid_from_account_id` a bank or credit card. Any account in the organization used
  to be accepted. **An integration that posts to another account, such as a clearing
  account, now gets a 422** and needs to use one of those. A document already saved
  on another account can keep it when updated.
- Dependency updates: `stripe/stripe-php` 23.0 (the Stripe API version moves
  to 2026-10-28.endive; LineLedger already passes the connected account on every
  call, which 23.0 now requires), `laravel/fortify` 1.42, `laravel/mcp` 1.2,
  `laravel/tinker` 3.1, `resend/resend-php` 1.18, `openspout/openspout` 5.14,
  `laravel/nightwatch` 1.30.6, Larastan 3.15, `laravel/boost` 2.10.4,
  `@laravel/passkeys` 0.4.1, Vite 8.3.8, Tailwind CSS 4.3.5,
  `laravel-vite-plugin` 3.2.1, Chart.js 4.6.1, `concurrently` 10.0.7,
  Autoprefixer 10.6.2, `@rollup/rollup-linux-x64-gnu` 4.68.2,
  `docker/login-action` 4.8.0 and the CodeQL SARIF upload action 4.39.3.
  ([#182](https://github.com/lineledger/lineledger/pull/182)–[#227](https://github.com/lineledger/lineledger/pull/227))

### Fixed

- **QuickBooks sub-accounts keep their parents (#229).** Importing a QuickBooks
  Account Listing into the Chart of Accounts placed every sub-account, such as
  Pass Through Expense:Hosting, at the top level. If an account had no number
  and shared its name with another account, the import stopped with a
  duplicate-code error. Sub-accounts now go under their parent, and the preview
  shows each account's parent. An account with no number gets a code from its
  name, ending in -2, -3 and so on when another account already has that code.
  Importing a newer listing skips the accounts an earlier import made, matching
  them by name and parent, and never merges an account into a seeded one that
  shares its name. An import now stops with an error when a row's parent is
  missing, is listed below it, or is a different account type. The template's
  parent_code used to be dropped silently in those cases. The transaction
  history import keeps two accounts with the same name apart by their parents.
- **GIFI codes match the CRA's.** Checked against the CRA's guide RC4088, the
  GIFI catalog put the wrong name on 18 codes: "8620 Insurance" is Employee
  benefits to the CRA, "8690 Interest and bank charges" is Insurance, and six
  were CRA totals such as 2589 Total long-term assets and 9367 Total operating
  expenses. Every name is now the CRA's, in English and French, and totals are
  no longer offered. An upgrade moves each account to the code the CRA uses
  for the name it showed, so an account on "8620 Insurance" lands on 8690
  Insurance, and restoring an older backup does the same. Bank accounts now
  default to 1000 Cash and deposits, other assets to 2420, other liabilities to
  3320, and retained earnings to 3600. Anyone who keyed an earlier GIFI
  Statement into a T2 return should check it against the corrected one.
- **Inbox review's Paid from matches the Expense form (#198).** It missed accounts
  switched on with Use to pay expenses, such as a Shareholder Loan, and offered
  every current asset, including Prepaid Expenses. **If you pay from a petty-cash
  account kept as a current asset, switch on Use to pay expenses for it in the
  Chart of Accounts**, or it no longer appears there. Existing drafts keep the
  account they were saved with.
- **Inbox review offers what the destination form accepts.** A bill now needs a
  vendor and a reimbursement an employee; a bill for anyone else could not be saved
  on the Bill form afterwards. Category lists leave out deactivated accounts and
  follow the document type, and a contact the page has cleared no longer comes back
  as a hidden payee.
- **Agents can't pay an expense from just any account.** The MCP expense tool
  accepted Prepaid Expenses, a revenue account or a loan that was not switched on.
  It now uses the Expense form's rule, and checks again when the proposal is
  confirmed.
- **The transfers API accepts accounts switched on with Include in transfers**, as
  the form always has. Neither the form nor the API accepts an accounts receivable
  or payable account any longer, even when switched on: a transfer has no contact,
  so that line would break the receivable and payable reports.
- **Tax pickers follow the document's direction.** Sales forms, customers and
  membership levels no longer offer a purchase-only code, and reimbursements,
  recurring bills and vendors no longer offer a sale-only one. Membership levels
  also stop offering deactivated codes. A document that already carries a code keeps
  it, including a second tax code, which some purchase forms used to drop from the
  list.
- **Defaults skip deactivated accounts.** A new pay run, an invoice from time
  entries, inbox review, and new invoice and sales receipt lines could all start on
  an account their own list no longer offered.
- **A deactivated account stays visible on documents that use it.** Bills,
  reimbursements, journal entries and their templates, deposits, and pay runs showed
  the field as blank, though the account was still saved.
- **Payment forms save only what they offer.** The bill payment, receipt and sales
  receipt forms listed the right accounts, but a crafted request could save any
  account in the organization. A document already on another account, such as a
  Stripe receipt on its clearing account, keeps it.
- **Tax defaults follow the document's direction.** Picking an item, contact, account
  or membership level could fill in a sale-only code on a bill, a purchase-only code
  on an invoice, or a deactivated code. A document now only takes a code its own
  picker offers, and a second code moves up if the first doesn't apply. Invoices from
  time entries do the same.

### Security

- **`laravel/framework` updated to 13.42 and `phpseclib/phpseclib` to 4.0.3.**
  Only `composer.lock` changed. The advisories they fix:
  - `laravel/framework`: a `Concurrency` task that prints user-controlled text
    could forge the framework's result message (CVE-2026-128083,
    [GHSA-63hm-g96r-2m2q](https://github.com/advisories/GHSA-63hm-g96r-2m2q)).
    LineLedger does not call `Concurrency`, so it was not exposed.
  - `phpseclib/phpseclib`, which Passport uses for its OAuth keys: no limit on
    the PBKDF iteration count when parsing an encrypted key, PFX or CMS file
    ([GHSA-w3p9-g4p2-h3rr](https://github.com/phpseclib/phpseclib/security/advisories/GHSA-w3p9-g4p2-h3rr)).

## [1.4.3] - 2026-11-05

**Highlights.** A security patch that updates the Symfony components LineLedger
runs on to 8.1.11, for eleven advisories Symfony published on November 4, 2026.
LineLedger's own code is unchanged. No migrations, no backfills and no
configuration changes; see `UPGRADING.md`.

### Security

- **Symfony components updated to 8.1.11**, and the Symfony contracts to 3.8.1.
  Only `composer.lock` changed. The advisories they fix:
  - `symfony/http-foundation`: generated URLs could point to a host chosen by the
    client; the `private_ranges` trusted-proxies shortcut (`PRIVATE_SUBNETS` in
    `TRUSTED_PROXIES`) trusted clients presenting an IPv4-mapped, 6to4, Teredo
    or NAT64 address as reverse proxies; path rules enforced in front of PHP
    could be bypassed by appending the path to the script name; HEAD requests
    bypassed the `methods` option of access-control rules (CVE-2026-118514).
  - `symfony/http-kernel`: inline fragments let untrusted forwarded headers set
    the host, scheme and port of URLs generated for the main request.
  - `symfony/routing`: host placeholders could match the start of the path in
    compiled URL matchers (CVE-2026-118516).
  - `symfony/serializer`, which passkey sign-in uses to read what the browser
    sends: the serializer built uploaded-file objects from request data
    (CVE-2026-118515); `DataUriNormalizer` opened data URIs with a non-lowercase
    scheme as local files; dotted keys got past `#[Ignore]` on nested objects.
  - `symfony/filesystem`: `Path` treated any prefix before `://` as a root.
  - `symfony/yaml`: some documents took exponential or quadratic time to parse.
    LineLedger only parses its own API spec.

## [1.4.2] - 2026-11-05

**Highlights.** A security patch for organizations with Custom members, whose
access is limited to the sections ticked for them: combined report groups,
search, scheduled report emails and attachment downloads now respect those
sections too. Editing a member on the organization page works again. No
migrations, no backfills and no configuration changes; see `UPGRADING.md`.

### Security

- **Section access now reaches combined reports, search, report emails and
  attachments.** Section access only guarded the organization's own pages, so a
  member walled off from Reports could still read full statements through a
  combined report group, and search, scheduled report emails and attachment
  downloads ignored sections altogether.
  - **Combined report groups** need Reports access in every member
    organization, to view and to edit, and re-check it on every action on an
    open page. A deleted organization drops out of every group, so its ledger no
    longer appears in combined statements. The New group and Add company lists
    only offer organizations whose reports you can open.
  - **Search** only returns the kinds of records whose pages you can open: a
    member with Customers alone sees invoices, credit memos, receipts and
    customers, not bills or journal entries. Contacts appear for the roles you
    can open.
  - **Scheduled report emails** pause when the person who scheduled them is
    removed from the organization, has their account disabled, or loses Reports
    access. Every send also re-checks that they can still open each report in
    it. The schedule shows as paused on Memorized Reports, and saving it again
    resumes it.
  - **Memorized reports** can only be filed into your own groups. A group id
    from a colleague was accepted, which would have emailed the report under
    their schedule.
  - **Attachment downloads** need the section of the record the file is
    attached to (a bill's receipt needs Vendors), or Documents, whose
    attachment index lists every record's files.
  - **Management report packages** only offer, and only download, reports you
    can still open.
  - **Reassigning an account's GIFI line** from the GIFI statement needs
    Accounting, as editing the account does; Reports alone only reads the
    statement.
  - Removing a member also moves their current organization off the one they
    left, so settings pages and search stop answering "403 Forbidden" for them.
  - A new test fails when an organization page is added without saying which
    section it belongs to.

### Fixed

- **Edit on a member opens its dialog again.** On the organization page, Edit
  beside a member did nothing, and saving a member's access or a closing date
  left the dialog open.

## [1.4.1] - 2026-11-02

**Highlights.** A patch for one serious 1.4.0 bug: on any installation whose
`APP_URL` isn't `localhost`, every action on an open page answered "400 Bad
Request". No migrations, no backfills and no configuration changes; see
`UPGRADING.md`.

### Fixed

- **Actions on an open page work again on a real hostname.** Since 1.4.0, every
  click that updates a page without reloading it answered "400 Bad Request", and
  nothing was logged. That included switching accounts or sorting in the bank
  register, moving between periods in a report and saving a form. It happened on
  any installation whose `APP_URL` isn't `localhost`. The check that re-confirms
  your access on each action looked the page up on `localhost`. With cached
  routes, which every deployment uses, that host was refused as untrusted. It now
  looks the page up on the host you are using.
  ([#180](https://github.com/lineledger/lineledger/issues/180),
  [#191](https://github.com/lineledger/lineledger/pull/191))

## [1.4.0] - 2026-10-29

**Highlights.** UK companies get **statutory accounts** (FRS 102 Section 1A or
FRS 105) as a PDF to file or a Word document to edit, and invoices get a second,
**Airy** layout. The rest is fixes. **Security:** an open page re-checks your
access on every action, the accounts, payments and deposits a form sends are
checked against your organization on the server, and outside local development
the app answers only on `APP_URL` and the new `TRUSTED_HOSTS` and trusts
forwarded addresses only from the new `TRUSTED_PROXIES`. **Foreign currency:**
bank-feed lines and journal entries on a foreign-currency account keep their
foreign amount, those accounts reconcile in their own currency, and a void takes
its foreign amount off too. **Payroll:** the T4, T4A, RL-1 and ROE files follow
the current CRA, Revenu Québec and Service Canada formats, TD1 claims, annual
maximums, vacation pay and Indian Act exempt income are handled correctly, and a
pay date past the loaded tax tables is refused. Restores keep employee SINs
readable and no longer collide with the organization they came from, and the
1099 Summary uses the $2,000 threshold for 2026. The late-October dependency
updates are in too, among them `laravel/mcp` 1.1.1, which limits what MCP's open
client registration accepts. Nine migrations and two new `app:upgrade` steps;
behind a load balancer, CDN or reverse proxy, set `TRUSTED_PROXIES` before you
upgrade, and on Forge or bare metal check `.env` for an unclosed double quote.
See `UPGRADING.md`.

### Added

- **Statutory accounts (UK)** — year-end accounts for small companies as one PDF,
  laid out the way an accountant presents them: cover, company information and
  contents, then numbered pages with the directors' report, the Statement of
  Comprehensive Income, Statement of Financial Position, Statement of Changes in
  Equity and notes (accounting policies, taxation, tangible fixed assets, debtors,
  creditors, share capital, related parties), each with the prior year. Choose
  FRS 102 Section 1A or FRS 105 (micro-entity). Periods are explicit dates, so a
  5 April year end works; figures are rounded line by line to whole pounds and
  cast. Every account maps onto a statutory line with a default from its type and
  name (dividends become a distribution, a director's loan a creditor) and an
  optional caption that groups accounts in the statements and notes. The company
  details — regime (UK Companies Act 2006 or the Isle of Man Acts), directors and
  shareholdings, policies, note text, approval and signatories — live on the
  report. Download as a PDF to file, or as a Word document (same layout, live
  page-number fields) to edit before filing; the Accounts tab summarises every
  year from the one picked to the latest. The documents are always in English,
  as Companies House takes them, and changing the mapping or the company
  details needs access to Accounting. New `accounts.statutory_line` /
  `statutory_label` columns; adds `phpoffice/phpword`.
- **Airy invoice layout** — a second invoice layout, chosen per form style
  (Settings → Lists → Form styles → Layout; the list shows each style's layout):
  your details top left and logo top right, a large INVOICE heading, Invoice to
  (and Ship to, when the customer has a shipping address) beside the number and
  dates, an Activity / Qty / Rate / Amount table with each line's item name in
  bold above its description, and the balance due under a dotted rule beside the
  customer message and payment instructions, with any payment or applied credit
  shown above it. It prints everything the classic layout does — terms, P.O.
  number, sales rep, shipping details, the payment schedule and the GST/HST,
  QST/PST or VAT numbers — in French for French-speaking customers and with any
  currency symbol. Make an Airy style the default to use it for every invoice,
  or pick it on one invoice. Existing styles keep the classic layout, which
  prints exactly as before. New `form_styles.layout` column.

### Changed

- **Bank register sorting** — the register now opens newest-first, and every
  column (Cleared, Date, Entry #, Memo, Payment, Deposit) sorts from its header;
  the choice is kept in the URL. A new **Balance** column shows the account's
  running balance after each line, always worked out in date order, so it stays
  correct whatever the sort, page or Show cleared setting. Long registers page
  50 rows at a time instead of loading every line at once.
- **No built-in sibling deployments.** `APP_URL_CA` and `APP_URL_US` no longer
  default to `books.lineledger.ca` and `books.lineledger.com`, which aren't run any
  more, so the guest country-switcher banner stays off unless you list your own
  sibling deployments. `SECURITY.md` now scopes reports to the source code; running
  deployments, including the public demo, are out of scope.
- Dependency updates: `laravel/framework` 13.39, `livewire/flux` 2.21,
  `resend/resend-php` 1.17, Guzzle 8.3.1, Carbon 3.15.1, `vlucas/phpdotenv` 5.8
  (see the upgrade notes), Larastan 3.13.1, Vite 8.3.5,
  `@rollup/rollup-linux-x64-gnu` 4.64.12 and the CodeQL SARIF upload action
  4.39.1.
  ([#145](https://github.com/lineledger/lineledger/pull/145)–[#152](https://github.com/lineledger/lineledger/pull/152))

### Fixed

- **Tax rows print the rate once.** The built-in tax names already include
  their rate, so totals read "GST (5%) 5.00%" on invoices, estimates, sales
  orders, credit memos, bills, purchase orders and vendor credits, on screen
  and in the PDF. The rate is now added only when the name doesn't already
  show it ("PST 7.00%" for a code named "PST"). If a name still shows an old
  rate, the real rate is printed beside it.
- **The classic invoice prints its document discount.** An invoice with a
  discount on the whole document printed the subtotal, tax and total with
  nothing between them, so the figures did not add up on the page. The
  discount now prints between the subtotal and the tax.
- **The classic invoice shows credits and write-offs.** When a credit memo or
  a write-off had closed part of an invoice's balance, the classic layout left
  it out: with no payment it printed only the total, as if the whole amount
  were still owed, and with a payment the balance due was less than the total
  minus the payment with nothing to say why. It now prints a Credits and
  adjustments line, and the balance due whenever anything has been settled.
- **The classic invoice prints your payment instructions.** The "How customers
  can pay" text from Settings → Invoices showed in the customer portal but
  never on the classic invoice PDF. It now prints under a How to pay heading
  in the footer of any invoice that still has a balance, as the portal does.
- **Backups of organizations with API keys restore again.** A backup never
  holds a key's secret, so the restore stopped with a database error for any
  organization that had ever created an API key, from the app or with
  `backup:import`. The keys now come back revoked, still linked to the audit
  entries they made, and the owner creates new ones. A restore that fails
  partway also no longer leaves an empty organization behind. Reported in #158.
- **Employee SINs survive a restore.** A restore wrote each SIN into the new
  organization unencrypted, where the app expects it encrypted, so every SIN in
  a restored organization was unreadable and sat unencrypted in the database.
  The T4 filed 000000000 in its place, the T4 PDF printed only the last four
  digits, the RL-1 and ROE exports failed, and the organization could never be
  backed up again. Nothing flagged it: `integrity:check` and `audit:verify`
  still passed. A restore now encrypts SINs with the server's own key, so they
  come back readable whichever server made the backup, with the same `APP_KEY`
  or another. Organizations restored before this release are repaired by
  `app:upgrade`, which now runs `backup:repair-encrypted-columns`: it encrypts
  the SINs a restore left unencrypted and lists any that this `APP_KEY` cannot
  decrypt, which have to be entered again (`--dry-run` shows both without
  changing anything). A SIN that can't be decrypted no longer stops a backup
  either: it is left out, and the restore preview says how many employees come
  back without one.
- **RL-1 and ROE exports file the unknown-SIN placeholder.** When a SIN can't be
  decrypted, for example after a database is restored under a different
  `APP_KEY`, the RL-1 and ROE XML exports failed. They now file 000000000,
  while the T4 XML export refuses such a SIN and names the employee.
- **Backups restore next to the organization they came from.** On the server
  that made it, a restore stopped with a database error for any organization
  that had ever invited a teammate, turned on inbox email, taken a card payment
  through Stripe or had an AI assistant propose a write, because it copied
  values no two organizations may share. The restored organization now gets
  its own: invitations never accepted, and an assistant's proposals still
  waiting to be confirmed, come back expired; inbox email comes back off, so
  mail to the original's forwarding address never reaches the copy; card
  payments keep the Stripe payment id in their reference. The same kind of
  failure as #158.
- **Voiding a foreign-currency document takes its foreign amount off too.** A
  void reversed each line in your home currency but not its foreign amount and
  rate, so a voided USD invoice, bill, credit memo, receipt, payment, deposit,
  cheque or transfer stayed on its accounts in USD. Every period-end revaluation
  then booked an unrealized gain or loss on that phantom balance, and voiding a
  credit memo or vendor credit that had closed an invoice or bill (Close settled
  balance) never re-opened it. Voids now carry the foreign amount and rate onto
  the reversing entry, and so does the draft Reverse creates from a journal
  entry. `app:upgrade` repairs earlier voids with a new step,
  `currency:backfill-reversal-memos`: it copies each original line's foreign
  amount onto the reversal, re-opens what a voided credit had kept closed, and
  lists any reversal edited since, which it leaves alone. `integrity:check` now
  reports a void that leaves foreign units behind. Revaluations already posted
  are not changed; see `UPGRADING.md`.
- **Foreign-currency bank lines post at their home value.** On a bank or
  credit-card account in a foreign currency, a line added from For Review or
  the statement import without a vendor or tax code (every deposit, and most
  fees and charges) was booked at the statement's foreign amount as if it were
  home currency, with no foreign amount kept: 100.00 USD went in as 100.00 CAD
  instead of 135.00 at a 1.35 rate. Home balances, exchange gains and losses
  and the period-end revaluation were then off by the exchange rate. These
  lines are now converted at the rate for the transaction date and keep the
  foreign amount, as expenses, deposits and transfers already did, so a line
  posts the same home value however it is recorded. Paying a bill from an
  account in the bill's own currency now also lowers that account's foreign
  balance, not only its home balance. A line with no rate for its date is
  refused until you enter one, and a line can't be categorized to an account
  in a third currency; record a transfer instead. Entries posted before this
  fix keep their amounts.
- **Foreign-currency accounts reconcile in their own currency.** A bank or
  credit-card account in a foreign currency could not be reconciled: the
  reconcile screen added up each transaction's home value, so a USD statement
  showing 1,000.00 never agreed with a 1,000 USD deposit booked at 1,400.00
  CAD, and the Difference reached 0.00 only if you typed a made-up balance in
  your home currency. Statement import compared the same home values, so it
  never matched the account's existing transactions and offered them to be
  added again. The reconcile screen, completed reconciliations and their CSV,
  Excel and PDF downloads, statement matching and the bank register now all
  work in the account's own currency, the one its statements are in. A
  service charge or interest entered when you reconcile is posted at its home
  value at that day's rate and keeps its foreign amount, instead of being
  booked as if it were home currency. A customer payment deposited straight
  into an account in the payment's own currency now raises that account's
  foreign balance too, so it reconciles and the period-end revaluation no
  longer counts it as a loss. A transaction recorded before its foreign amount
  was kept counts at the amount it was booked at when that was the
  statement's own figure (a line added from the statement feed, or a service
  charge or interest from an earlier reconciliation); any other counts as zero
  and is marked on the screen. If you reconciled a foreign account before by
  entering home-currency figures, correct the beginning balance of its next
  reconciliation with Edit details.
- **Journal entries on foreign-currency accounts record the foreign amount.** A
  journal line on a foreign bank or credit-card account, or a currency's
  receivable or payable account, kept only its home amount. So the documented
  way to open a USD bank account — a journal entry at the right exchange rate —
  left no US dollars behind its balance, and the next period-end revaluation
  wrote the whole balance off as an unrealized loss, even at an unchanged rate.
  A journal entry writing off part of a foreign invoice didn't reduce what the
  customer owed in their currency either, so Close settled balance couldn't
  close it. The journal form now takes such a line in the account's currency at
  an exchange rate filled in for the entry date (the rate a document would
  lock), shows its home equivalent read-only, and the entry's page shows the
  foreign amount and rate. The API takes and returns `currency_code`, `fx_rate`,
  `foreign_debit_cents` and `foreign_credit_cents` on journal lines and works out
  whichever is missing; a line that sends only home cents, like a recurring or
  template line, gets its foreign amount at the entry date's rate. The Opening
  Balances workspace no longer posts a draft trial balance target on a
  foreign-currency account: record that balance with a journal entry in the
  account's currency. Lines saved before the upgrade keep no foreign amount;
  `UPGRADING.md` says how to find and correct them.
- **An in-kind receipt created from a donation no longer books the gift
  twice.** Such a receipt can't be issued until the property is described, and
  the receipt form that takes the description also offered an Asset / expense
  account to debit. Picking one made Issue receipt post the gift a second time,
  doubling donation revenue and the asset in the statements and the T3010. A
  receipt created from a donation now never posts, whatever its draft says: its
  form shows the donation's donor, gift type, date and amount read-only and asks
  only for the receipt's own details, and saving or issuing drops any debit
  account. A stand-alone in-kind receipt still posts as before. An issued
  receipt that shows both a View donation and a View journal entry link was
  booked twice: Reissue it to reverse the extra entry, then issue the corrected
  draft and send it to the donor.
- **A receipt created from a donation stays in step with it.** Correcting a
  draft donation left its draft receipt at the amount, date, donor and gift type
  first keyed, and voiding a donation (a returned cheque) left its receipt
  issued and counted on the T3010. Saving a draft donation now updates its draft
  receipt, and voiding a donation voids its receipt, issued or draft, keeping
  the number. Issue receipt waits until the donation is posted — a draft may
  still be a pledge — and takes the donation's figures as they then stand. An
  issued receipt is never edited: if its donation still changes, which only a
  receipt issued before its donation was posted allows, it is voided and
  replaced by a corrected draft, as Reissue does. Reissue keeps the corrected
  draft linked to the donation.
- **The 1099 Summary uses the $2,000 threshold for 2026 and leaves out card
  payments.** It held every year to $600, so a vendor paid $600 to $1,999.99
  in 2026 showed as needing a 1099-NEC. The IRS threshold is $2,000 for
  payments made in 2026 and stays $600 for earlier years. The threshold now
  follows the report's year on screen, in the PDF and in the MCP
  `form1099-tool`, and a later year whose inflation-adjusted figure the IRS
  has not published yet says so and uses the latest published one. The report
  also counted card payments, which the card company reports on Form 1099-K
  and which don't belong on a 1099-NEC. It now leaves out bill payments and
  expenses paid from a credit card account, or made with a payment method
  marked **Card or payment app** (new in Settings → Lists → Payment methods
  for US organizations), such as a debit card or PayPal paid from the bank.
  Credit card starts marked, as does any existing method with "card" in its
  name; mark PayPal, Venmo and the like yourself. Cheques, ACH and wire
  payments always count. New `payment_methods.is_card` column, also on the
  payment methods API.
- **Taking accrued vacation settles Vacation Payable.** Under Accrue to
  liability, the default, vacation pay is expensed as Vacation Pay Expense as
  it is earned. But when an employee then took that vacation, the pay was
  expensed again as wages, Vacation Payable was never reduced, and the vacation
  pay balance on their setup page and in the employee portal didn't go down.
  Payroll expense was overstated by every dollar of vacation paid, and
  Vacation Payable only ever grew. Posting a run now charges the part of the
  vacation pay that the employee's accrued balance covers to Vacation Payable
  (or a Dollars policy's own liability account) instead of wages, and lowers
  the balance by the same amount. This applies to time off on a policy whose
  code is `vacation`, or on a Dollars policy. A salaried employee's salary
  keeps paying through vacation, so the hours they take count at their hourly
  rate. Pay beyond what has accrued is still paid and stays wage expense, and a
  Dollars policy no longer draws down an hours balance it doesn't have. Gross
  pay, source deductions, remittances and T4s are unchanged, voiding a run
  puts everything back, and runs posted earlier are left as they were (see
  `UPGRADING.md` to correct them). New `pay_run_line_earnings.accrual_relief_cents`
  column.
- **Pay runs dated past the loaded tax tables are refused.** A pay run dated
  in a year with no tables yet was calculated on the previous year's: a January
  2027 run reused the July 2026 CPP, EI and income-tax figures, although base
  CPP drops to 4.75% on January 1, 2027. A table now covers pay dates only to
  December 31 of its own year, so from January 1 a run can't be calculated or
  posted until that year's tables are added. The run stays a draft and says
  why, in English or French, instead of showing an error, and Use current basic
  amounts on the employee form no longer fills in last year's amounts. A run
  calculated on the old tables before this release can't be posted either. Pay
  dates through December 31, 2026 are unchanged.
- **Payroll withholds the right tax for TD1 claims of $0 and partial claims.**
  A TD1 total claim of $0 (claim code 0, for an employee with a second job) and
  a partial claim below the basic personal amount (a newcomer's prorated
  claim) were both credited the full basic amount, so too little tax was
  withheld: about $2,960 a year for an Ontario second job paid $1,500 every two
  weeks. The federal and provincial credits now use the claim as entered, as
  CRA's T4127 says, and a Quebec TP-1015.3-V line 10 of $0 gets no Quebec
  credit (deduction code O). A claim of an earlier year's basic amount still
  counts as this year's. Three hand-worked T4127 cases join
  `payroll:verify-calculations`.
- **Two pay runs can no longer both take the last of the CPP and EI room.** A
  regular run and a bonus run on the same pay date, or a run calculated before
  an earlier one was posted, each took the full room left under the annual
  CPP, CPP2, EI, QPP, QPP2 and QPIP maximums, so the employee and the employer
  paid too much. The year-to-date now counts every posted pay run and every
  calculated one that comes before it (by pay date, then the order the runs
  were created). Posting stops while an earlier calculated run for the same
  employee is unposted (post it, or save it back as a draft), asks for a
  recalculation when another run was calculated, posted or voided after this
  one was calculated, and refuses an adjustment that would go past a maximum.
  A run calculated before this release is recalculated before it posts. New
  `pay_run_lines.ytd_basis_hash` column.
- **Indian Act exempt income goes in T4 code 71, not box 14.** A new **Indian
  Act exempt income** switch on the Tax credits (TD1) card withholds no income
  tax and reports the pay under code 71 with box 14 at zero, and RPP
  contributions and union dues on it under codes 94 and 95; the T4 XML files
  them as `indn_empe_amt`, `indn_xmpt_rpp_amt` and `indn_xmpt_unn_amt`. EI
  still applies, and CPP or QPP only where you elected coverage on form CPT124
  (RR-2-V in Quebec), so without that election also turn on CPP exempt.
  **Income tax exempt** is unchanged: no tax withheld, but the pay is still
  taxable in box 14. If you used it for a status Indian employee, turn on the
  new switch for them: pay runs calculated before this release follow it, so
  their 2026 T4 moves to code 71. New `employee_payroll_profiles` and
  `pay_run_lines` `indian_act_exempt` columns.
- **T4 and T4A XML follow the CRA's current schema.** The CRA would have
  rejected every T4 and T4A file the app produced: they used the retired T619
  transmittal (an "MM" transmitter number, a hyphenated submission reference),
  element names the CRA doesn't define (`cpp2_cntrb_amt`, `ei_insur_ern_amt`,
  `fees_srvc_amt`, `tot_cpp_cntrb_amt`…) and no box 24, box 45 or summary
  contact. Both now follow the CRA's 2027 XML specifications (T619 2027V1,
  T4 2027V2, T4A 2027V1) and pass its schema package 1-27-1, which the tests
  check every generated file against. The T4 reports employer CPP and CPP2
  apart, QPP and QPIP rather than CPP for Quebec employees, and amounts tagged
  with an other-information code (30–99) or box 20, 44, 46 or 52, moving any
  past six onto an additional slip as the CRA asks. A T4A names an individual
  by name and SIN, or a business by its corporation name and business number.
- **T4 and T4A files carry the payroll (RP) account, not the GST/HST number.**
  Slips, summaries and the transmittal now use the Business Number and Payroll
  (RP) account from Settings → Payroll. The CRA XML download is refused, with
  what to fix listed on the T4 and T4A pages, until that account, the payroll
  contact (name, a 10-digit phone, email) and the new **Employer-offered dental
  benefits (T4 box 45)** code are set; an employee's payroll setup can override
  the code. An optional **Representative ID** covers a representative filing
  through Represent a Client. `CRA_TRANSMITTER_NUMBER` and
  `CRA_TRANSMITTER_TYPE` are no longer read, and `CRA_TRANSMITTER_LANGUAGE`
  now defaults to each organization's language. New
  `companies.payroll_dental_benefits_code` and `payroll_cra_rep_id`, and
  `employee_payroll_profiles.dental_benefits_code` columns.
- **Employee SINs are checked when entered.** Payroll setup accepts nine digits
  that pass the SIN check digit, or 000 000 000 when the employee hasn't given
  one yet (saved as no SIN). A SIN already on file that fails the check or no
  longer decrypts blocks the T4 XML and names the employee, instead of filing
  a bad number or 000000000, which the CRA allows only when no SIN was given.
  An employee with no SIN still files as 000000000, with a warning.
- **RL-1 slips report every box they compute the way Revenu Québec asks.**
  Box A left out taxable benefits given in kind (an employer-paid group life
  premium, say), so it came out lower than T4 box 14; box B added the second
  additional QPP contribution to the first; and the Employment Insurance
  premiums withheld from Quebec employees appeared nowhere. Following the RL-1
  guide (RL-1.G-V, 2026-10), box A now includes those benefits, box B is split
  into B.A (base and first additional QPP) and B.B (second additional QPP), and
  box C reports the EI premiums, on the RL-1 page, in the slips CSV, the slip
  and summary PDFs and the XML; boxes the guide leaves blank stay blank, and
  the summary splits the employer QPP contribution into its lines 22 and 24.
  The XML now files the slips under your Revenu Québec identification number
  and file number (for example 1234567890 and RS0001), set in a new Revenu
  Québec source deductions block in Settings → Payroll, instead of the GST/HST
  number, and waits until both are set. Slips finalized before this fix are
  shown as issued, with a note to unlock and finalize them again (and to file
  amended slips for any already filed). Official paper RL-1 slips still need a
  Revenu Québec authorization number, and Revenu Québec takes RL-slip XML only
  from software it has certified. New `companies.payroll_rq_identification_number`
  and `payroll_rq_file_number` columns.
- **The ROE Web XML is a file ROE Web accepts.** The download used made-up
  element names and numbered the blocks wrongly (the SIN as Block 14, the
  employee as Block 19), so it failed Service Canada's schema. It is now the
  ROE Web payroll extract, version 2.0, checked against that schema: Block 5
  carries your CRA payroll account (the Business Number and RP account from
  Settings → Payroll, never the GST/HST number), Block 6 the pay period type,
  Block 8 the SIN, Block 9 the employee's name and address, Block 15A the
  insurable hours rounded up to whole hours, Block 15C every consecutive pay
  period (0.00 for one with no pay), and Block 16 the three-character reason
  code with your payroll contact. It downloads as a `.BLK` file to upload in ROE
  Web with Upload a Payroll Extract File, where it arrives as a draft to check
  and submit. Without a payroll account or payroll contact, or before any pay
  is posted for the employee, the page says what to fix instead of downloading
  a file ROE Web would refuse.
- **The ROE reports all insurable earnings.** Each pay period on the ROE
  showed only the earnings under the EI maximum insurable earnings ($68,900
  for 2026), so a high earner's last pay periods looked like periods with no
  pay and their EI benefit rate came out too low. The ROE now reports every
  insurable dollar, as Service Canada requires, and the worksheet's Block 15B
  totals the last 14 biweekly (27 weekly, 13 semi-monthly, 7 monthly) pay
  periods, as the ROE guide counts them. T4 box 24 stays capped. New
  `pay_run_lines.roe_insurable_earnings_cents` column; pay runs calculated
  before it are read from their earning lines, so there is nothing to backfill.

### Security

- **Losing access now applies to pages already open.** Buttons, forms and
  searches on an open page checked that you were signed in, but not that you
  could still use the page, so someone removed from an organization, moved to a
  role or sections without that page, or no longer a site admin could keep
  working in it. Each action now re-checks what loading the page does:
  membership and role, section access, sections switched off for the platform,
  the organization's two-factor requirement, the portal audience and site-admin
  status. The organization the page works in must also still be yours,
  including in search and navigation on settings pages; the site admin area and
  the customer and employee portals keep their own rules.
- **Every account a form sends is checked against your organization.** Some
  forms took an account id from the page and used it as it came, so a tampered
  request could name an account of another organization. Each of these now
  accepts only your organization's own accounts, of the kind the field holds (a
  bank account to pay from, an expense to charge, a liability to owe): the
  journal entry form, including Save changes on a posted entry and Save as
  template, and the invoice form's Save as template; the penalty, interest and
  commission accounts on a tax-return payment; the service charge and interest
  accounts on a reconciliation; the For Review feed (Accept, bulk categorize,
  Split and Always do this) and the statement import wizard; and the payroll
  pages: pay runs, payroll cheques, the PD7A, Revenu Québec and workers'
  compensation remittances, and the wage, earning, deduction, pay schedule and
  time-off policy fields of an employee's setup. A bank-feed category also can't
  be the Accounts Receivable, Accounts Payable or Undeposited Funds control
  account, which the category picker already leaves out. Behind the forms,
  the ledger itself now refuses to post, repost or save a journal line on
  another organization's account, whichever form, API call or job built it.
  The API already checked these ids.
- **Payments and deposits are checked on the server before they are saved.**
  Receive payment, Pay bills (one payee or the batch page), Make deposit and
  the API now check every invoice or bill a payment is applied to, and every
  receipt on a deposit, against the database instead of trusting the copy the
  page or the request carried. A payment applies only to posted invoices (or
  bills) of the same organization and the same customer (or payee, and the
  same kind: vendor bill or reimbursement), for no more than each still owes.
  A deposit takes only posted receipts of the same organization that were
  received into Undeposited Funds, each once, not already on another deposit
  that hasn't been voided, and for the receipt's own amount. On the forms only
  the amounts you type and the receipts you tick come from the browser; which
  document a row names, and its open balance, stay with the server. Posting a
  draft payment or deposit later checks it again, in case the invoice was paid
  or the receipt deposited meanwhile. A refused line shows as a form error, or
  a 422 from the API, naming the document. Overpayments still stay on account
  as credit, and card refunds still net out of a deposit. **Self-hosters with
  more than one organization should upgrade.**
- **Pages stay within the organization you're working in.** The audit trail on
  a journal entry, the bank register, and the summary in the account, customer
  and vendor merge dialogs could be made to show another organization's audit
  events, bank and card balances, or record counts. Each now reads only the
  current organization's records, and the register answers another
  organization's account with "not found". Likewise, creating a fixed asset
  from a transaction line prefills only from your own organization's lines,
  the restore page shows and cancels only restores you uploaded, and removing
  a member acts only on a non-owner member of that organization. A new test
  fails the build when a page lets an id sent by the browser reach a query the
  organization filter doesn't cover.
- **`symfony/mime` 8.1.10** (from 8.1.7) fixes an email header injection through
  MIME parameter names that contain non-token characters
  ([CVE-2026-45070](https://symfony.com/cve-2026-45070)). LineLedger never takes a
  parameter name from user input (Symfony sets them: `filename`, `charset`, …),
  so it wasn't exposed; the update keeps the dependency audit clean. The release
  also escapes quotes and backslashes in quoted parameter values, such as
  attachment filenames.
  ([#160](https://github.com/lineledger/lineledger/pull/160))
- **`laravel/mcp` 1.1.1** (from 1.0.2) caps MCP's dynamic client registration
  at 10 redirect URIs of up to 1,024 characters each. MCP clients call that
  endpoint without signing in, and until now one registration could store any
  number of redirect URIs of any length.
  ([#145](https://github.com/lineledger/lineledger/pull/145))
- **Links in email always point at `APP_URL`, and the app answers only on its
  own host names.** Password-reset, email-verification, invitation and portal
  sign-in links were built on whatever host name the request that sent them
  arrived with, so a genuine email could carry its link to a site that isn't
  yours. Every link in an email is now built on `APP_URL`. Outside local
  development, a request for any host other than `APP_URL`'s, or one listed in
  the new `TRUSTED_HOSTS`, is refused with 400 Bad Request, and
  `X-Forwarded-Host` is no longer honoured from anyone.
- **Forwarded client addresses count only from proxies you name.** Every peer's
  `X-Forwarded-For`, `-Proto` and `-Port` headers were trusted, so on an install
  reached directly (the one-click Droplet, Docker publishing ports 80/443) a
  client could choose the IP address the sign-in throttle, the security monitor
  and the security and audit logs saw. The new `TRUSTED_PROXIES` lists the load
  balancers and proxies that may set them; it is empty by default, which trusts
  none, and the App Platform spec sets it to `*`.
- **The sign-in throttle also counts per account.** Besides five attempts a
  minute for one email address from one IP, an address now gets ten a minute in
  all, however many IPs they come from. `security:monitor` and Admin → Security
  also flag failed sign-ins grouped by the address tried, so guessing spread
  across many IPs still raises an alert.

### Upgrade notes

- **`APP_URL` must be the address people use.** Requests for any other host get
  400 Bad Request; list the other names an installation answers on, including
  any that Stripe's webhook or an inbound-email provider calls, in
  `TRUSTED_HOSTS`.
- **Behind a load balancer, CDN or reverse proxy, set `TRUSTED_PROXIES`** to the
  address it connects from, and have it pass the `Host` header through.
  Otherwise every visitor shows up with the proxy's IP, HTTPS goes undetected,
  and signed links (email verification, file uploads) fail. On **App Platform**,
  add `TRUSTED_PROXIES=*` to an existing app's environment before redeploying:
  `deploy.sh` doesn't update an existing app's spec. On **Forge** with a
  Cloudflare-proxied domain, use Cloudflare's IP ranges. The Droplet and Docker
  reached directly need nothing.
- **On Forge or bare metal, check `.env` for an unclosed double quote.**
  `vlucas/phpdotenv` 5.8 refuses to start the app ("The environment file is
  invalid!") where 5.7 silently ignored that setting and every line after it.
  Docker, the Droplet and App Platform pass settings as environment variables
  and aren't affected.
- See `UPGRADING.md` for the step-by-step.

## [1.3.1] - 2026-10-24

**Highlights.** A patch for the first sign-in on a new install: a site admin
without two-factor authentication is now told to turn it on before setting up
email, instead of landing on Settings → Security with no explanation. The
DigitalOcean Marketplace image build also passes DigitalOcean's image check, and
Livewire moves to 4.4.8 for a security advisory. No migrations, no backfills and
no configuration changes; see `UPGRADING.md`.

### Fixed

- **"Set up email" no longer dead-ends for a new site admin.** The site admin
  area needs two-factor authentication, so the banner's link sent an admin
  without it to Settings → Security with no explanation. The banner now says
  two-factor authentication comes first and links to it, and the Security page
  says why you were sent there (the site admin area, or an organization that
  requires two-factor authentication).
  ([#143](https://github.com/lineledger/lineledger/pull/143))
- **The Marketplace image passes DigitalOcean's image check.** The Packer
  build installs the pending Ubuntu security updates, removes DigitalOcean's
  agents and `/opt/digitalocean`, and ends by running DigitalOcean's
  `99-img-check.sh`, so a build that would be rejected fails before it makes a
  snapshot. ([#142](https://github.com/lineledger/lineledger/pull/142))

### Security

- **`livewire/livewire` 4.4.8** (from 4.4.7) fixes an authorization bypass in
  the `#[Authorize]` attribute
  ([GHSA-mhf7-xp6r-6qrc](https://github.com/advisories/GHSA-mhf7-xp6r-6qrc)).
  LineLedger doesn't use `#[Authorize]` or `#[Json]`, so it wasn't exposed;
  the update keeps the dependency audit clean.
  ([#144](https://github.com/lineledger/lineledger/pull/144))

## [1.3.0] - 2026-10-22

**Highlights.** LineLedger installs on a **DigitalOcean Droplet in one click**: create
a Droplet with a one-line user-data script (or, once DigitalOcean lists it, from the
Marketplace image), open its address and register. Every secret is generated on
first boot, and the `lineledger` command on the Droplet adds your own domain with
automatic HTTPS and upgrades to new releases. Site admins can now **set up outgoing
email in the app** (Admin → Email), and a fresh install works before email does. No
migrations, no backfills and no configuration changes; see `UPGRADING.md`.

### Added

- **One-click install on a DigitalOcean Droplet.** A Marketplace image (built
  from `docker/digitalocean/marketplace/` with Packer), or a one-line Droplet
  user-data script (`docker/digitalocean/droplet/install.sh`), installs Docker
  and the LineLedger stack and generates every secret on first boot. Open the
  Droplet's IP and register. `lineledger domain books.example.com` switches on
  HTTPS for your own domain, and `lineledger upgrade` backs up and moves to the
  newest release. See README → Deploy on a DigitalOcean Droplet (one click).
  ([#139](https://github.com/lineledger/lineledger/pull/139))
- **Email can be set up in the app.** Site admins enter SMTP settings in
  Admin → Email (the password is stored encrypted) and send themselves a test
  message. Settings saved there win over the `MAIL_*` environment variables.
  ([#139](https://github.com/lineledger/lineledger/pull/139))

### Changed

- **A fresh install works before email does.** With SMTP selected but no host
  (how a one-click install starts), outgoing mail is written to the log instead
  of failing the request that sent it, and the first account, which becomes
  the site admin, can sign in without verifying its address. Every later
  account still verifies. Site admins see a banner until email is set up.
  ([#139](https://github.com/lineledger/lineledger/pull/139))
- **Operator alerts with a blank address go to the site admins.** Security,
  ledger-integrity, failed-job, scheduled-task and exchange-rate alerts used to
  be skipped when their `*_ALERT_EMAIL` was set but blank; now they are emailed
  to every active site admin. An unset variable still falls back as before.
  ([#139](https://github.com/lineledger/lineledger/pull/139))

## [1.2.2] - 2026-10-22

**Highlights.** LineLedger can be deployed to **DigitalOcean App Platform** with
one command: `docker/digitalocean/deploy.sh` creates the database, file storage
and app in your own DigitalOcean account and generates every secret. This
release also makes backup restores and QuickBooks ledger imports work when the
queue worker runs on a different machine from the web server, and brings five
usability fixes reported from production. Two migrations, both run by
`php artisan app:upgrade`; no backfills and no configuration changes; see
`UPGRADING.md`.

### Added

- **One-command deploy to DigitalOcean App Platform.**
  `docker/digitalocean/deploy.sh` creates a managed MySQL cluster, two Spaces
  buckets with an access key limited to them, and the app (web, queue worker,
  scheduler, and a pre-deploy job that runs `php artisan app:upgrade`). It
  generates `APP_KEY`, the OAuth signing keys and the passkey secret, and stores
  them as encrypted app secrets. The only prompts are for mail. Running it again
  deploys the newest image. See README → Deploy on DigitalOcean App Platform.
  ([#137](https://github.com/lineledger/lineledger/pull/137))
- **The Docker image runs on hosts without a `.env` file or persistent disk.**
  The entrypoint writes a managed database's CA certificate (`DB_CA_CERT`) to a
  file for TLS. It skips generating OAuth key files when `PASSPORT_PRIVATE_KEY`
  is set, and reports why the database is unreachable on the first failed
  attempt instead of after two minutes.
  ([#137](https://github.com/lineledger/lineledger/pull/137))

### Fixed

- **Restoring from a backup and the QuickBooks ledger import work when the
  queue worker runs on a different machine from the web server.** Both stored
  the upload on the web server's own disk, so a worker elsewhere failed with
  "Restore bundle missing from disk". Uploads now wait on the backups disk
  (`BACKUP_DISK`), and the worker copies them down. Installs that keep backups
  on local disk behave exactly as before.
  ([#137](https://github.com/lineledger/lineledger/pull/137))
- **`storage:check` no longer warns that an S3-compatible store is outside
  the deployment's country** because of the AWS-style region it signs with.
  When `AWS_ENDPOINT` is set it says the region can't be checked.
  ([#137](https://github.com/lineledger/lineledger/pull/137))
- **Reconcile no longer loses a statement dropped in just before you finish.**
  The attachment drop zone uploaded without telling the page, so "Reconcile
  now" stayed clickable mid-upload and the late file was discarded. The button
  (and the Begin dialog's Continue) now waits for the upload, and the
  confirmation says how many files were attached.
  ([#134](https://github.com/lineledger/lineledger/pull/134))
- **Suggested cheque numbers skip labels.** After a cheque numbered `10300`
  and one labelled `e-transfer`, the next suggestion is `10301`, and it steps
  past numbers already used on the account, payroll cheques included.
  ([#134](https://github.com/lineledger/lineledger/pull/134))

### Changed

- **Screens remember your choices.** AR and AP aging remember "Owing only",
  the register remembers "Show cleared", and the last bank account you used is
  kept per user and organization, so it survives signing out (it was kept in
  the session before; pick it once more after upgrading). An explicit link or a
  memorized report still wins. Saving a cheque now counts as using its account.
  ([#134](https://github.com/lineledger/lineledger/pull/134))

## [1.2.1] - 2026-10-19

**Highlights.** Bank statements downloaded in **QuickBooks (QBO)**, **Quicken
(QFX)** or **OFX** format can now be imported. These are the formats most
banks offer as "Download to Quicken/QuickBooks", and the import page recommends
them, but uploads were rejected before they reached the parser. This release
also takes the October dependency updates, including a PDF-parser hardening
that matters because statement PDFs are untrusted uploads. No migrations, no
backfills and no configuration changes; see `UPGRADING.md`.

### Fixed

- **OFX, QFX and QBO statements are accepted on upload.** Banking → Import
  rejected real bank downloads in these formats with "The statement file field
  must be a file of type: csv, xlsx, xls, ofx, qfx, qbo, pdf.", even though
  they are supported. The files are plain text, so the upload check detected
  them as `.txt` (or `.xml` for OFX 2.x). The check now accepts that for the
  OFX family and CSV, while still requiring a supported file extension; PDF
  and Excel are checked as strictly as before.
  ([#130](https://github.com/lineledger/lineledger/issues/130),
  [#131](https://github.com/lineledger/lineledger/pull/131))

### Security

- **`smalot/pdfparser` 2.13.1** adds a nesting-depth limit and page-tree cycle
  detection against denial-of-service PDFs. LineLedger uses it to read PDF bank
  statements, which are user uploads.
  ([#132](https://github.com/lineledger/lineledger/pull/132))
- **`laravel/framework` 13.37** (from 13.35) includes the 13.36 fix that
  escapes inline Markdown in user input in Markdown mail, so a name or memo
  that reaches an email can't inject links or formatting.
  ([#132](https://github.com/lineledger/lineledger/pull/132))

### Changed

- Dependency updates: `laravel/passport` 13.10, `laravel/mcp` 1.0.2,
  `laravel/nightwatch` 1.30.4, `laravel/sail` 1.69, `openspout/openspout`
  5.12.2, `setasign/fpdi` 2.6.9, Symfony components 8.1.9, Vite 8.3.4, and the
  CodeQL SARIF upload action 4.39.
  ([#132](https://github.com/lineledger/lineledger/pull/132), superseding
  #118–#129)

## [1.2.0] - 2026-10-18

**Highlights.** LineLedger now speaks **French**: the staff app, customer and
vendor documents, emails, and both portals, with a language for each user, each
organization's documents and each customer. **United Kingdom** organizations
join Canada and the United States, with pounds sterling, an HMRC VAT chart and
codes, and a **VAT Return** that works out the nine boxes from the books. Tax
returns can be **adjusted and reconciled** to the ledger before filing, a
customer's **overpayment can be refunded** straight from the invoice, and the
lock date can **warn instead of block**, so year-end adjustments can be posted
after the bank is reconciled. Upgrading from 1.1.0 has no new backfills, but one
migration (BC and Yukon time zones) can't be rolled back, so take a backup first;
see `UPGRADING.md`.

### Added

- **French.** The staff app, customer and vendor documents (invoices, estimates,
  sales orders, credit memos, receipts, statements, bills, purchase orders,
  cheques), emails, and the customer and employee portals are available in
  French. Pick your own language under Settings → Profile; an organization has a
  document language, and a customer can have their own, which their documents,
  emails and portal use. Emails go out in the recipient's language. Signed-out
  pages (sign-in, onboarding, the portals) have a language switcher, and
  `?lang=fr` picks it from a link. A new Québec organization starts in French;
  existing organizations stay in English. Seeded account, tax and payment-method
  names are stored in English and shown in French, so renaming nothing changes
  how they post. French documents print ISO dates (`2026-03-04`) — a UK
  organization's keep day-first — and most amounts keep the `1,234.56` style. QST shows as
  9.975%, not 9.98%. Most report PDFs, the reconciliation and donation-receipt
  PDFs, and the in-app help's screenshots are still English.
  ([#51](https://github.com/lineledger/lineledger/pull/51),
  [#109](https://github.com/lineledger/lineledger/pull/109))
- **Provincial sales tax numbers on documents.** Settings → Invoices takes the
  QST, PST or RST registration number where the province requires one, and
  invoices, estimates and the other sales documents print it beside the GST/HST
  number. ([#51](https://github.com/lineledger/lineledger/pull/51))
- **United Kingdom** — a third jurisdiction (`GB`) beside Canada and the United
  States. A UK organization starts on pounds sterling, London time and an April
  fiscal year, with a British chart (Current Account, VAT Payable, Ordinary
  Shares), HM Revenue & Customs as its VAT agency — Isle of Man Customs and Excise
  for a Manx company — and Standard 20%, Reduced 5%, Zero-rated and Exempt codes.
  The wizard and settings speak UK (sole trader, Ltd, LLP; nation; postcode; "Are
  you VAT-registered?"), check VAT numbers for the GB format and store them
  `GB`-prefixed, and record a Companies House number that prints beside the
  "VAT No." on invoices and other forms. Printed forms use the document's own
  currency symbol and, for UK organizations, day-first dates (04/03/2026) and
  addresses without the nation code ("Reading, RG1 2EQ").
  Deploy it at a `.co.uk` / `.uk` host or with `APP_REGION=GB`; `APP_URL_GB` and
  `MARKETING_URL_GB` join the country switcher once set — both default to empty,
  so existing deployments show no UK link until the UK twin is live.
- **VAT Return (UK)** — a report that works out the nine boxes of an HMRC VAT
  return for a quarter from the books: VAT on sales and purchases (agreeing to the
  penny with the tax return for the same period, exclusions and adjustments
  included) and the ex-VAT value of sales and purchases coded to a VAT rate, in
  whole pounds; a void lands in the quarter of its reversing entry, as it does in
  the ledger. A UK tax return shows the same boxes and freezes them when filed.
  LineLedger does not submit the return — copy the boxes into Making Tax
  Digital software to file.
- **Insights** — the check that keeps AI-written insight copy to the amounts it
  was given now covers every currency symbol (£, €, …), not only `$`.
- **Branding from the environment** — a self-hosted instance replaces the mark on
  the sign-in, registration and onboarding screens with `BRAND_LOGO` (and, for a
  separate dark-theme variant, `BRAND_LOGO_DARK`), and names its own operating
  company in the footer's copyright line with `BRAND_FOOTER_OWNER`. Any path the
  browser can fetch works, including a `/storage/…` path that survives a deploy.
  `BRAND_SHOW_PROJECT_LINKS=false` drops the upstream version, licence, source and
  legal links beside it, keeping the copyright line and a plain version number —
  read the note in `config/brand.php` about AGPL-3.0 §13 before you do. Together
  with `APP_NAME` and the favicons in `public/`, this is the whole of what the
  trademark notice asks a self-host to replace, with no fork to maintain.
- **Support desk switch** — `SUPPORT_ENABLED=false` on a deployment whose support
  runs somewhere else: the Support entry leaves both account menus and `/support`
  stops answering. Nothing is deleted — tickets already raised stay readable in
  the admin portal, so switching it back on loses nothing. See
  `config/support.php`.
- **Pay an expense from a loan account** — a new **Use to pay expenses** switch on
  a current, long-term, or other liability in the Chart of Accounts adds it to an
  expense's Paid from, alongside bank and credit card. When an owner pays a business
  cost personally you can post it straight to their Shareholder Loan: debit the
  expense and any recoverable tax, credit the loan, in one entry with no clearing
  account. Off by default; system accounts such as the payroll payables can't be
  switched on. ([#50](https://github.com/lineledger/lineledger/issues/50))
- **Adjust a tax return before filing.** A draft return takes adjustments: a
  change to the tax collected or the input tax credits by any amount, or another
  amount such as a collector's commission, a bank fee, or a balance carried from
  an earlier period, each with an account and a memo. Coded to the agency's tax
  payable account, an adjustment only changes the return (the amount is already
  in the ledger). Coded to any other account, filing posts it against the tax
  payable account, dated the period's last day: a PST commission posts debit PST
  Payable, credit PST Commission Income. Voiding the return reverses that entry.
  The API takes `adjustments` on a tax return.
- **Reconcile a tax return to the ledger.** The return form and page set the
  return beside the agency's tax payable account. The panel shows the opening
  balance, the payments and refunds in the period, the tax collected, the ITCs,
  any excluded lines and the adjustments filing will post, then the balance after
  filing and the difference from the net owing. A return that doesn't agree with
  the ledger files only when you accept that difference. Filing freezes the
  reconciliation on the return.
- **Refund an overpayment — no credit memo needed.** When a customer pays twice
  (by card, then again by cheque) the second payment is an overpayment, kept as
  credit on their account. An invoice now lists its **Payments** and the
  customer's **Overpayment (customer credit)**, and **Refund to client** pays that
  credit back by card — a negative receipt to Undeposited Funds that nets into
  the next card deposit — or by cheque, as a draft refund cheque. Nothing is
  credited, so revenue is untouched, and the invoice stays paid by its original
  payment. A payment's own page shows its unapplied credit and offers the same
  refund. The API takes `POST /api/v1/invoices/{id}/refund`.
- **Refund-only deposits.** A deposit whose card refunds outweigh its receipts —
  or that holds only a refund — now posts with a negative total, as money out of
  the bank, matching the card processor's debit on the statement. It lists with
  the payments when you reconcile. Only a deposit netting to zero is refused.
- **The lock date can warn instead of block.** Close the books now has a mode.
  **Block** (the default, and what every existing organization keeps) still
  refuses a posting on or before the lock date, but an Owner or Admin can
  override that one transaction with their password. **Warn and confirm** lets
  anyone using the form carry on after confirming. Every override is recorded in
  the audit log (`period.lock_overridden`). The API, MCP and scheduled jobs never
  override. ([#105](https://github.com/lineledger/lineledger/pull/105))
- **Post year-end adjustments after reconciling.** A reconciliation now protects
  the lines it ticked, not every date it covered, so an adjusting entry dated
  July 31 can be posted after the bank is reconciled through September 30. It
  shows as uncleared on the next reconciliation. The journal form warns before
  posting into a reconciled period or a prior fiscal year.
  ([#105](https://github.com/lineledger/lineledger/pull/105))
- **Drag to resize line-item columns.** On the line tables of the sales, purchase
  and banking forms, drag a column edge to widen it; double-click the edge to
  reset it. Each browser remembers the widths per form. The Account column also
  starts wider. ([#79](https://github.com/lineledger/lineledger/pull/79))
- **Search opens an account's General Ledger.** Choosing an account in ⌘K search
  opens its General Ledger report instead of the Chart of Accounts (a member
  without Reports access still lands on the Chart of Accounts).
  ([#81](https://github.com/lineledger/lineledger/pull/81))
- **A UK demo.** `php artisan db:seed --class=UkDemoCompanySeeder` adds Thames
  Valley Trading Ltd (`uk-demo`), with two VAT quarters of trading (one filed,
  one left as a draft to file), and Laxey Craft Brewery Ltd (`iom-demo`) on the
  Isle of Man. It is separate from the main demo seeder and safe to re-run.
- **A Docker development stack.** The root `docker-compose.yml` runs the app,
  queue, scheduler, Vite and MySQL from your checkout for development; run the
  tests with `sh docker/pest.sh`. It is separate from the self-hosting compose
  file in `docker/`. See README → Develop with Docker.
  ([#51](https://github.com/lineledger/lineledger/pull/51))
- **The nightly integrity check reports over-refunded receipts** — a payment
  refunded for more than it brought in.

### Changed

- **Only two-decimal currencies can be a home currency.** Yen and other zero- or
  three-decimal currencies (JPY, KRW, BHD, KWD, …) are refused as an
  organization's home currency: amounts are kept in hundredths, so a JPY
  organization booked fractions of a yen, and a card payment would have charged
  a hundred times the invoice. The currency box in Settings → Organizations is
  now a list. An organization already on such a currency keeps it and can still
  save its other settings, but card payments and multi-currency are off for it,
  and a backup that holds one is refused on restore.
  ([#103](https://github.com/lineledger/lineledger/pull/103))
- **Reconciled lines are protected wherever they're edited.** Editing a posted
  invoice, bill, receipt, bill payment, sales receipt, credit memo or vendor
  credit could rewrite a bank line a completed reconciliation had ticked; that is
  now refused, as it already was for cheques and deposits. Editing a posted
  journal entry checks both its old and new date against the lock date, so an
  entry can no longer be moved out of a locked period.
  ([#105](https://github.com/lineledger/lineledger/pull/105))
- **Other deposits lines offer every account**, including expense and cost of
  goods sold, so a refund cheque can go back to the account it was paid from.
  ([#106](https://github.com/lineledger/lineledger/pull/106))
- **Switching organizations opens the Dashboard.** The organization switcher used
  to reopen the page you were on, which 404'd on any page naming a record of the
  organization you left. ([#75](https://github.com/lineledger/lineledger/pull/75))
- **The cheque payee address folds behind a one-line summary** of what will
  print, with Show / Hide; it opens by itself when a field needs fixing.
  ([#76](https://github.com/lineledger/lineledger/pull/76))
- **`storage:check` expects `eu-west-2`** for object storage when the region is
  the United Kingdom.
- **`ext-intl` is now a declared requirement.** Money formatting already used it;
  `composer install` now says so instead of failing later. The Docker image has
  always included it.
- **Type a GL number or a name to pick a line's account.** Every line "Account"
  picker (cheques, expenses, bills, deposits, journal entries, invoices and the
  rest of the sales and purchase forms, recurring documents and templates,
  reimbursements, inbox review, tax return adjustments, budgets, and the bank
  review categories and splits) is now one search box instead of a long
  dropdown. "24" lists 2400, 2410… first; "disb" or "bmo usd" finds the account
  by name, words in any order, ignoring case and punctuation. Arrow keys and
  Enter pick, Tab takes the highlighted match after you type, Escape backs out,
  and emptying the box clears the account.
- **Customer statements get their own page.** Statement… (on the Customers list,
  a customer's Open balance, or the AR statement report) now opens a Customer
  statement page that previews the statement like any report, then exports it to
  PDF or emails it exactly as shown; the old dialog is gone. Pick a Start and End
  date: an Open invoices statement lists the invoices dated in that range and
  carries anything older still owing as one **Balance forward** row, so Total Due
  still matches AR Aging (the default period, All, prints every open invoice as
  before). A **Columns** menu adds the invoice's **P.O. #**, Terms, Amount Paid
  and Days Past Due, or hides Memo, Due Date and Original Amount; Account activity
  can add P.O. # or hide Type and Memo. **Save as default columns** makes a choice
  the company default (Settings access required).
- **The browser tab title follows `APP_NAME`** instead of a hardcoded "Line
  Ledger". Deployments that want the spaced form should set
  `APP_NAME="Line Ledger"`.
- **The guest country-switcher banner now renders only on the project's own
  deployments** — the hosts in `APP_URL_CA` / `APP_URL_US` / `APP_URL_GB` —
  rather than on every installation. `APP_REGION` still picks which marketing site the legal links
  point at, but no longer forces the banner, so a self-host that set it to get the
  right legal documents is no longer offered a trip to someone else's app.
- **API: filing a tax return that doesn't reconcile is refused.** `POST
  /tax-returns/{id}/file` answers 422 when the return differs from the tax payable
  account, unless `accepted_difference_cents` names that exact difference.
- **Sales tax figures leave out payments to the agency.** The Sales Tax report,
  the sales tax MCP tool, and the tax set-aside insight used to count a remittance
  as an input tax credit. That covered a recorded tax payment, and a cheque or
  journal entry moving money between the payable account and a bank. A period
  that contains a remittance now reports a lower Paid figure and the correct,
  higher net. Credit-memo tax now lowers Collected instead of adding to
  Paid, and vendor-credit tax lowers Paid instead of adding to Collected. Net
  figures are unchanged by that split.
- **Dependencies refreshed** — Laravel 13.35, Livewire 4.4.7, Fortify 1.41,
  Passport 13.9, Flux 2.20.1, laravel/mcp 1.0, stripe-php 22 and symfony/yaml 8;
  the PHP ^8.5 and Laravel 13 requirements are unchanged. TCPDF stays on 6.x:
  TCPDF 7 drops the internals FPDI builds on, and the payroll slips and the
  management report package both print through FPDI.
- **MCP servers speak protocol revision 2026-07-28.** Connectors that open with
  `initialize` keep working: 2025-06-18 and 2025-11-25 are answered as asked,
  and a client asking for 2025-03-26 or 2024-11-05 is offered 2025-11-25. There
  is no `Mcp-Session-Id` any more; every request stands alone. An unexpected
  error inside a tool now comes back as a tool error rather than a JSON-RPC
  error, without the exception's message unless `APP_DEBUG` is on.
- **Stripe requests use API version `2026-09-30.endive`** (was
  `2026-06-24.dahlia`), the version stripe-php 22 pins. Webhook payloads follow
  the API version set on the webhook endpoint in Stripe, which this doesn't
  change.
- **A tax amount for each tax on a purchase line.** On cheques, expenses, bills,
  reimbursements and the inbox review screen, every tax code ticked on a line now
  gets its own amount field, labelled with the code and showing its calculated
  amount. With GST and PST on one line you can correct either or both; the single
  field used to override only the first tax. A line with no tax code shows no
  field.
- **A receipt's `unapplied_cents` nets out refunds.** The API's figure is now
  what the payment neither applied nor refunded, and a refund receipt reports 0
  instead of its negative amount. Receipts also return `refunded_cents`,
  `credit_memo_id`, `refunded_receipt_id` and `from_invoice_id`; cheques return
  `refunded_receipt_id` and `from_invoice_id`. Deposit lines accept a negative
  `amount_cents` (a card refund or a fee) and refuse only 0 — they used to refuse
  anything below 1, so the API couldn't net a fee out of a deposit.
- **A refunded payment keeps its refunded credit.** While a refund stands, the
  payment can't be voided or moved to another customer, and its refunded credit
  can't be applied to an invoice or auto-applied to a new one. Remove the refund
  first. A refund receipt opens on its own page and no longer offers Edit (the
  form always refused its negative amount); remove it and record it again.
- **Refund cheques from a credit memo fill in the payee's mailing address**, and
  every refund is paid from a bank or Undeposited Funds account in your home
  currency.

### Fixed

- **Delete a draft journal entry.** A manual journal entry saved as a draft had
  no way out: Void is only for posted entries, and the page offered nothing
  else. Its Actions menu now has **Delete draft**, which removes the entry and
  its lines (the deletion is recorded in the audit log). A posted entry still
  offers Void, and an entry created by another document is still managed from
  that document. `DELETE /api/v1/journal-entries/{id}` now goes through the same
  action, so it also refuses a source-linked draft (422) instead of deleting it
  out from under its document.
- **A paid invoice can't be edited below what its receipts applied.** Lowering
  the total of an invoice that receipts had already paid saved anyway, leaving
  more applied than the invoice was worth. Its balance cache stopped matching
  its payments, and the nightly integrity check reported an over-application.
  The edit is now refused with the amount applied. Reduce the amount applied on
  the receipt first, or issue a credit memo for the difference. A failed post
  from the invoice form also no longer leaves the edit half-saved.
- **A refunded credit memo can't be voided or edited below its refunds.**
  Voiding a credit memo that had a refund cheque or card refund against it, or
  editing its total below the amount refunded, left refunds with no credit
  behind them. Both are now refused until the refund is voided. The API answers
  either with 422.
- **BC organizations keep BC time through the winter.** British Columbia stops
  changing its clocks on November 1, 2026 and stays on UTC−7, but BC and Yukon
  organizations were set to US Pacific time, which still falls back to UTC−8.
  From November to March their "today" would have run an hour behind: between
  midnight and 1 am new entries defaulted to the day before, report stamps read
  an hour early, and payment reminders and scheduled report emails went out a
  day late. They now use British Columbia and Yukon time, which the
  Timezone picker offers as choices, and existing organizations left on US
  Pacific time move across automatically when you upgrade. The server's timezone
  data must know about the change: `php -r 'echo (new
  DateTime("2026-12-01", new DateTimeZone("America/Vancouver")))->format("P");'`
  should print `-07:00`.
- **Clearing a cheque line's account no longer breaks the form.** Choosing "—"
  on a line that had an account threw an error instead of emptying the line.
- **Pressing Post twice on a new journal entry no longer errors.** A
  double-click, or Enter pressed again before the page moved on, reached the
  server holding the entry the first click had just posted: it rewrote that
  posted entry's lines and then failed with "already posted" (a server error on
  journal entries). The repeat now changes nothing and opens the posted entry.
  New expenses and transfers get the same guard, and Save draft never rewrites
  a posted entry.
- **Two people posting at once no longer breaks a new journal entry.** The New
  journal entry page fills in the next JE number when it opens, but cheques,
  bills, invoices and every other posting share that sequence. If anyone posted
  before you clicked Post, the save failed with a server error. A suggested
  number is now only a preview: the entry takes the next free number as it
  saves. A number you type yourself is kept, and if it is already used you get a
  message under Entry # instead. The number sequence also never hands out a
  number that is already taken.
- **A saved draft tax return shows its figures.** Its page read 0.00 and "No
  snapshot lines yet" until the return was filed, and the list showed 0.00 too. A
  draft's page now works its figures out live from the ledger. Each save also
  stores them for the list (existing drafts pick them up on their next save).
- **Updating a tax return through the API no longer clears its excluded lines.**
  A `PATCH` without `excluded_journal_line_ids` used to wipe the lines unchecked in
  the web form. Omitting the key now leaves them as they are.
- **"Include in transfers" now saves.** The switch on a Chart of Accounts
  account was shown and read back, but saving never stored it, so a line of
  credit or other non-bank account could not be added to the transfer form.
- **A credit memo's form total now counts both taxes.** With two taxes on a line
  (GST and PST), the Total on the new / edit credit memo form added only the
  first, so a memo the credit memo page showed as 140.00 read 130.75 while being
  edited. Display only — the saved memo, its journal entry and refunds always used
  the right amount.
- **Cheque and expense lines list every account.** The line Account picker on the
  cheque and expense forms left out revenue accounts, so a customer refund or a
  reversed commission couldn't be coded there. It now lists every active account,
  as the journal entry form does. Picking a revenue account doesn't bring along a
  sales-only default tax code, which never applies to a purchase.
- **A tax amount without a tax code is ignored.** A cheque, expense or bill line
  could save a typed tax amount with no tax code. The amount went into the total,
  but with no tax agency to post it to, the journal entry put it in the expense
  account instead.
- **Cheque and expense pages show the first tax.** The totals on a cheque's or
  expense's page left out each line's first tax: a GST-only cheque showed no tax
  row, and a GST + PST one showed only PST. Display only — the saved amounts and
  the journal entry were right.
- **A draft refund cheque can't be edited past its credit.** Raising the amount
  of a credit memo's draft refund cheque in the cheque form saved, so posting it
  refunded more than the memo granted. Saving, posting and reposting a refund
  cheque now refuse an amount above the credit left.
- **Picking a tax code on a bank line no longer fails with a server error.** On
  the For Review feed and the statement import, choosing a row's tax code (and on
  the import, its category or Record as) could answer with a TypeError instead of
  saving. Once it had, every later action on the page failed the same way,
  including each keystroke in the Split dialog. The browser sometimes sends the
  whole set of rows rather than the one that changed; those updates are now
  handled, applying only the rows that actually changed.
  ([discussion #107](https://github.com/lineledger/lineledger/discussions/107))
- **Opening a search result no longer logs calculator errors** in the browser
  console. ([#83](https://github.com/lineledger/lineledger/pull/83))
- **Saving Settings → Invoices no longer blanks the CRA registration number.**
  That number is edited under Lists → Tax codes.
  ([#109](https://github.com/lineledger/lineledger/pull/109))

### Security

- **A customer-portal session no longer signs in on another organization's
  portal.** The portal's organization was bound after the customer guard had
  already loaded the signed-in contact, so a session from one organization's
  portal passed authentication on another's. The pages still showed only the
  portal's own organization's data, but the sign-in itself should have failed;
  it now does, on the customer and employee portals and on their Livewire
  updates. ([#116](https://github.com/lineledger/lineledger/pull/116))
- **source-map-js 1.2.2**
  ([GHSA-68fv-2mgg-jv7q](https://github.com/advisories/GHSA-68fv-2mgg-jv7q)) and
  **concurrently 10.0.6 / shell-quote 1.12.0**
  ([GHSA-pqg4-j6r4-53mv](https://github.com/advisories/GHSA-pqg4-j6r4-53mv)).
  Both are build- or development-time only and never reach the browser or the
  server. ([#88](https://github.com/lineledger/lineledger/pull/88),
  [#92](https://github.com/lineledger/lineledger/pull/92))

### Upgrade notes

- **Back up first: one migration can't be rolled back.**
  `move_bc_and_yukon_companies_off_us_pacific_time` moves British Columbia and
  Yukon organizations still on US Pacific time to `America/Vancouver` /
  `America/Whitehorse`, and its `down()` does nothing. To go back to 1.1.0,
  restore the pre-upgrade backup. Ten migrations run in all; the other nine add
  columns or a table, and the locale one sets every existing organization's
  document language to English.
- **No new backfills.** `php artisan app:upgrade --verify` runs the same steps as
  in 1.1.0; on Docker the image runs `app:upgrade` on boot.
- **Check the server's time zone data** knows BC stays on UTC−7:
  `php -r 'echo (new DateTime("2026-12-01", new DateTimeZone("America/Vancouver")))->format("P");'`
  should print `-07:00`. Update the system's tzdata (or PHP) if it prints `-08:00`.
- **Bare-metal installs need `ext-intl`**, which `composer install` now checks.
- **API clients:** `POST /tax-returns/{id}/file` answers 422 for a return that
  doesn't reconcile unless `accepted_difference_cents` names the difference;
  receipts' `unapplied_cents` nets out refunds; deposit lines accept negative
  amounts; and `DELETE /journal-entries/{id}` refuses a draft created by another
  document. MCP connectors speak protocol 2026-07-28 with no `Mcp-Session-Id`.
- **New settings are optional.** `APP_LOCALE` (default document language),
  `APP_REGION=GB` / `APP_URL_GB` / `MARKETING_URL_GB`, `BRAND_LOGO`,
  `BRAND_LOGO_DARK`, `BRAND_FOOTER_OWNER`, `BRAND_SHOW_PROJECT_LINKS` and
  `SUPPORT_ENABLED` all default to 1.1.0's behaviour.
- See `UPGRADING.md` for the full step-by-step.

- **league/commonmark 2.10.3**, which renders the Markdown in outgoing mail. It
  fixes a quadratic-time denial of service in the GitHub-flavoured table
  extension ([GHSA-3q6v-r5mr-hxv8](https://github.com/advisories/GHSA-3q6v-r5mr-hxv8))
  and a bypass of the raw-HTML tag filter
  ([GHSA-97jj-33gv-5xf9](https://github.com/advisories/GHSA-97jj-33gv-5xf9)).
- **laravel/mcp 1.0.1**, which registers MCP connectors over OAuth. It matches a
  loopback redirect URI on its parsed host instead of a `http://localhost:`
  prefix, which a crafted URI could use to get past `MCP_REDIRECT_DOMAINS`, and
  refuses redirect URIs that carry a username or password
  ([GHSA-mx2h-h55v-pm44](https://github.com/laravel/mcp/security/advisories/GHSA-mx2h-h55v-pm44)).

## [1.1.0] - 2026-09-18

**Highlights.** An **Opening balances** workspace lets an organization that was set
up without an import backfill its trial balance, opening receivables and payables,
and outstanding cheques and deposits after the fact, with the ledger following every
edit. **Edit locks** stop two people from silently overwriting each other's work on
the same record. **Cheques** now print on Intuit pre-printed stock at Intuit's own
positions and sizes, carry the payee's mailing address for a window envelope, and can
be made out to an *Other name* that is not a vendor, customer, or employee. **Customer
statements** can be produced from the customer list or the AR statement page and
viewed, downloaded, or emailed. Reporting gains a **Vendor Activity** report and a
**Sales by Rep** drill-down with an income-statement view and prior-period comparison.

### Added

- **Opening balances workspace** — an owner-only page (Opening balances in the
  sidebar) for organizations that need to backfill history after setup. Enter or
  CSV-import a draft trial balance as targets, record per-customer opening
  receivables and per-vendor opening payables as real opening documents, list
  outstanding cheques and deposits in transit as posted cheques and deposits at
  their original dates, and import inventory and fixed assets. Nothing locks: one
  opening journal entry is kept in step with the targets and reposted in place
  after every save, so the ledger lands exactly on the figures as at the opening
  date. The opening AR/AP document number can be typed (or supplied as an optional
  CSV column) so a migrated balance matches the books it came from.
- **Edit locks** — opening a record to edit takes a short lease on it. Other
  members see who is editing instead of the form, show-page actions (void, post,
  delete) and list row actions wait, and Owners and Admins can take over. The lease
  renews while the page is open, is released on leave, expires about two minutes
  after the page closes, and pauses after 15 minutes idle. A save is also refused
  when someone else opened or changed the record since the page loaded, so a
  lapsed lease can never silently overwrite newer work. The REST API answers
  `423 Locked` with a `Retry-After` header while a record is held, and
  `php artisan edit-locks:prune` runs daily. On by default — see Upgrade notes.
- **Cheques: payee picker and Other names** — "Pay to the order of" on cheques (and
  "Paid to" on expenses) is one searchable picker over vendors, customers,
  employees, and a new *Other name* role, with a badge per role. Quick-add an Other
  name inline, or open "Create … as a new vendor / customer / employee" in a new
  tab with the name prefilled. Other names live under Settings → Lists → Other
  names, with a duplicate-name warning, a Transactions link, and a one-way Convert
  to vendor, customer, or employee.
- **Cheques: printed mailing address** — an Address block under the payee, filled
  from the contact's billing address and snapshotted onto the cheque so a reprint
  years later shows the address it was actually mailed to. Editing the address
  asks whether to update the contact's record or change just this cheque. It
  prints under PAY TO THE ORDER OF, so a mailed cheque fits a window envelope.
- **Cheques: whose receivable or payable a line settles** — a cheque line coded to
  Accounts Receivable or Accounts Payable now names its customer or vendor,
  pre-filled from the payee. A refund made out to a third party lands on the right
  customer's account instead of the wrong one, or the "Unattributed" row of the
  aging reports, and cached AR/AP balances recompute on post, repost, and void.
- **Cheques: repeatable numbers and Duplicate** — a cheque number may repeat on a
  bank account ("EFT", "DD", "e-transfer"), with a non-blocking warning when it is
  already used there. A Duplicate action on the cheque list and cheque page copies
  the bank, payee, memo, and lines onto a fresh draft dated today with the bank's
  next number; voided cheques can be duplicated to re-issue them.
- **Cheques: printing on Intuit stock** — every field is re-measured against a
  reference Intuit voucher cheque and printed at Intuit's own positions and sizes.
  Stub columns clip at their width instead of overprinting the memo, the voucher
  names the account ("6000 · Advertising", not "6000"), and the "Powered by TCPDF"
  footer is gone. The date comb prints YYYYMMDD with a matching legend and the PAY
  line always carries five stars before the amount in words.
- **Customer statements** — from the customers list (click the Open balance, or the
  new Statement… row action) and from the AR statement report page: *Open invoices*
  as of a date, or *Account activity* over a period, in the customer-facing PDF
  style with an aging strip. View inline, download, or email with the PDF and a
  portal link attached. The printed statement now carries each invoice's memo, the
  AR statement page gains Edit customer / Edit vendor links, a new invoice setting
  hides zero-quantity lines on printed invoices, and the organization's legal name
  is editable (the *Show legal name* toggle previously had nothing to show).
- **Vendor Activity report** (Reports → Vendors & Payables) — every posted
  transaction with a vendor: bills, bill payments, vendor credits, cheques,
  expenses, and journal entries, one row per entry, with a Vendor picker, voids
  marked, and CSV / XLSX / PDF export. On the vendor list the Name now opens it and
  the Open balance opens the AP statement, so a vendor paid by cheques coded
  straight to an expense account no longer reads "No transactions in this range."
- **Sales by Rep drill-down** — clicking a rep opens the invoices and credit memos
  behind the total, grouped by revenue account, with an *Accounts only* view that
  reads like the income statement and accepts Compare (prior period / prior year).
  The internal AR statement gains a Rep column, staff-only and never on the
  customer's copy.
- **Combined cash flow: per-line activity** — an account mapped in a report group
  can be placed under operating, investing, or financing on the combined cash flow
  statement independently of its default bucket.
- **Ledger drill-through** — the account code and name on the Chart of Accounts
  link to that account's General Ledger, which now defaults to fiscal year to date
  instead of the current month. The undeposited-receipts picker on Make deposit
  shows each receipt's Payment type.
- **Undeposited receipts export** — the receipt picker on Make deposit exports PDF,
  CSV, or XLSX in its current sort with the tick state, so the download doubles as
  a deposit slip.
- **Contact list search** — the Customer and Vendor Contact Lists have a Search box
  over name, company, and email that Print, Email, and memorized reports keep.
- **Smarter bank statement import** — suggestions carry the payee and tax codes,
  not just the account, and rules match on the merchant part of the description so
  next month's line pre-fills. Suggestions are pre-fill only until confirmed. An
  outflow with a vendor records an Expense (tax-inclusive of the statement
  amount); an outflow against open bills records one Bill Payment across them,
  partials allowed; a per-row vendor picker, tax picker, "Pay bills…" allocation,
  and an "Always do this" rule button sit on the wizard and the For Review feed.
  The cash-flow forecast lands post-dated entries in their period, shows cleared
  balance, uncleared payments, and deposits in transit, and expects receivables by
  due date plus typical days late. A sidebar Insights link and a per-user "show
  daily insights" switch round it out.
- **Banking remembers your account** — the cheque form, bank register, statement
  import, reconcile, deposit, expense, and transfer screens share the last bank
  account used instead of snapping back to the lowest-numbered one.
- **Posted cheques can be edited** — the same journal entry is rebuilt in place
  under the audit trail, with the closed-period, filed-return, and
  completed-reconciliation guards enforced on both the old and new date. The API's
  `PATCH /api/v1/cheques/{id}` follows the same path.
- **Document memos in the bank register** — the bank leg of a deposit, cheque,
  expense, transfer, receipt, refund, sales receipt, bill payment, tax payment, or
  payroll remittance reads "Deposit: August 2026 Interac Deposits" instead of a
  bare "Deposit". `banking:backfill-line-memos` rewrites entries posted before
  this, and `app:upgrade` runs it for you.
- **Deposit receipt picker** — a new deposit opens with nothing ticked, the header
  checkbox selects or clears all, every column sorts, and the receipt number opens
  the receipt in a new tab.
- **Recurring schedules: last day / last business day** — month-based schedules
  (recurring journal entries, invoices, bills, and report emails) gain a *Runs on*
  choice: a day of the month, the last day, or the last business day. Quarterly
  and longer cadences anchor to the last month of each period.
- **API: invoice `balance_cents`, receipt `unapplied_cents`** — an invoice now
  reports what is still owed by the server's own arithmetic (total, less
  receipts applied, less anything reconciled away by a journal entry), and a
  receipt reports the part not yet applied to any invoice. Clients that
  computed `total_cents - amount_paid_cents` overstated the balance on a
  partly reconciled invoice; both fields are also documented in the OpenAPI
  spec and the v1 guide, alongside how to apply a receipt's credit later by
  re-saving it with its complete applications list.
- **API: negative invoice lines** — `POST`/`PATCH /api/v1/invoices` now accept a
  negative `unit_price_cents` on a line (a discount or credit against the
  invoice), matching what the web form already allowed. The invoice total must
  still be greater than zero; a net credit is refused with a validation error
  pointing to credit memos instead of the poster's generic "zero total" failure.
- **API: `sales_rep_id` on invoices and credit memos** — accepted on create and
  update (an employee contact in the key's organization) and returned on both
  resources. The Employees list shows a read-only *Contact ID (API)* so an
  integrator can read the value off the UI.
- **API: `/transfers` in the OpenAPI spec** — the transfers endpoints are now
  documented, and the schema fields are reconciled with what the API returns.
- **MCP: sales rep** — the sales report tool groups by rep, and the invoice list
  tool reports each invoice's rep and filters by it.
- **Escape goes back** — on any signed-in page, Escape does what the browser's
  Back button does. Open modals, dropdowns, and pickers close first, a form with
  unsaved changes asks "Leave this page?", and it never leaves the app. Per user,
  on by default, under Settings → Appearance.
- **Click anywhere in a date field** to open the browser's calendar (Chrome and
  Edge only opened it from the small icon at the edge).
- **The organization switcher opens the chosen organization in a new tab** and
  leaves the current one alone.
- **× and ÷ in the in-cell calculator** — dollar cells evaluate `+ - * /` with
  proper precedence (`100*1.13` no longer reads as `100 + 1.13`), and the
  calculator reaches the remaining dollar cells: recurring journal amounts, bank
  review splits, apply columns, budgets, unit prices, and tax overrides.
- **Version in the footer** — every page shows the running version, linking to
  its GitHub release.
- **`php artisan app:upgrade`** — one command for every deploy: runs pending
  migrations, then `banking:backfill-line-memos` and
  `banking:backfill-reconciliation-stamps`; `--verify` runs `integrity:check`
  afterwards without sending alert emails; `--dry-run` shows what would run;
  `--company=` narrows the backfills. The Docker image runs it on boot unless
  `MIGRATE_ON_BOOT=false`, and the Forge deploy script calls it in place of
  `migrate --force`.
- **Docker backup and restore** — `docker/backup.sh` writes a timestamped database
  dump (triggers included), a storage-volume archive, and a copy of `.env` into
  `./backups` (or `BACKUP_DIR`); `docker/restore.sh <db-dump.sql.gz>
  [storage.tar.gz]` puts them back. A `backup` compose profile runs a nightly dump
  sidecar into a host folder that `docker compose down -v` cannot delete
  (`BACKUP_DIR` default `./backups`, `BACKUP_KEEP_DAYS` default 14,
  `BACKUP_INTERVAL_SECONDS` default 86400). Release images are published for
  linux/amd64 and linux/arm64, tagged `1.1.0`, `1.1`, and `latest`; `main`/`edge`
  builds stay amd64-only.
- **AI assistant writes (MCP)** — a per-organization switch on the organization
  edit page. With it on, and the operator's `MCP_WRITE_ENABLED` set, a connected
  assistant can propose invoices, bills, expenses, and journal entries that a
  person confirms before anything is written. Off by default at both levels.
- **Docs** — five new in-app pages (Opening balances, Insights, Employee portal,
  Site administration, Self-hosting & upgrades), the docs navigation now mirrors
  the sidebar, every screenshot is recaptured, and the PDF manual is regenerated.

### Changed

- **Bank register is read-only** — ticking rows, Clear all / Unclear all, and the
  Statement balance / Difference tiles duplicated the reconciliation by hand and
  could drift from it. The register is now a chequebook view whose green tick
  reports what a reconciliation cleared; *Show cleared* stays. Re-saving the
  reconciliation details no longer reverses and re-posts service-charge and
  interest entries that were not touched.
- **Reconciliation offers every posted line except unsettled voids** — service
  charges and their reversals are reconcilable, as is a voided entry and its
  reversal (the pair nets to zero, as the bank shows). A voided cheque that was
  never cashed is different: both halves stay off the screen until one is settled,
  then both come back so nothing is stranded. Replacing a service-charge or
  interest entry mid-edit now clears the old line's cleared stamp;
  `banking:backfill-reconciliation-stamps` removes stale stamps left by earlier
  reconciliations, and `app:upgrade` runs it for you.
- **Posting: negative revenue legs post as debits** — an invoice line that nets
  negative on its account (a discount line on a contra-revenue account) now
  writes a **debit** to that account rather than a negative credit. Applies to
  both first-time posts and reposts, and to invoices entered through the web
  form or the API.
- **Picking an item keeps a priced line as it is** — choosing an item on an
  invoice line that already has a price no longer overwrites its description,
  unit price, or tax codes; those fill in only when blank. Lines entered by an
  external system can be tagged with a catalog item without rewriting what was
  billed.
- **Exports are stamped in the organization's timezone** — the "Generated" line on
  every PDF and XLSX export read raw UTC, so an afternoon export could carry
  tomorrow's date.
- **Management package periods and comparison** — presets are completed or
  to-date periods only (last / this month, quarter, fiscal year), so as-of
  reports never age everything into 90+ against a future date; the cover uses the
  document logo like every other PDF; a new *Compare to* option (prior period /
  prior year) is stamped onto every report in the package.
- **Cheque date comb prints YYYYMMDD by default** — configurable through
  `cheque.date_comb_format`, and the legend under the comb follows it.
- **Dependencies refreshed** — Laravel 13.32; the PHP ^8.5 and Laravel 13
  requirements are unchanged.

### Fixed

- **Line descriptions reach the ledger** — the expense, cheque, reimbursement, and
  inbox review forms dropped each line's Description on save (a re-saved
  reimbursement wiped the ones it already had), and the expense, cheque, bill,
  and vendor credit posters wrote every expense leg with an empty memo. The
  descriptions are saved and posted now; entries posted earlier are not
  rewritten.
- **A cheque line that settles a receivable or payable is never taxed** — the
  invoice or bill already recorded the tax, so taxing the settlement again moved
  the customer's or vendor's balance by too much, could claim an input tax credit
  on a refund, and printed the cheque for more than the refund. The tax cell now
  says "Included in the invoice" or "Included in the bill". A new report-only
  `integrity:check` names cheques posted the old way; open and save one to repost
  it correctly.
- **An edited document number now saves** — on all 11 document types with an
  editable number, a renumbered document toasted success and kept its old number.
  Each form also validates the number is unique within the organization, so a
  clash is a readable message instead of a database error.
- **Numbering never hands out a taken number** — the generator continued from the
  newest row rather than the highest number, so a back-dated, imported, or
  renumbered document could make the next number collide. It now continues from
  the highest number in the adopted format and skips any that exist.
- **A re-assigned payment recomputes the document it left** — moving a receipt or
  bill payment from one invoice or bill to another left the old one showing paid.
  `integrity:check` gains a paid-cache drift check that `--fix` repairs.
- **The scheduler skips soft-deleted organizations** — nightly recurring
  documents, depreciation, reminders, insights, and scheduled reports were queued
  for deleted organizations and failed every run.
- **Journal-entry templates** — the tax code column is gone from template lines
  (applying a template fills each line's tax from the account's default, as
  picking the account by hand does); a bare fraction such as `.05` is accepted in
  every amount field; a blank account, class, location, or fund select saves.
- **Sorting the deposit receipt picker ticked the wrong row.**
- **The API-keys panel is pinned to the organization it loaded with** — with
  another organization open in a second tab, creating, rotating, or revoking a
  key could hit the other organization's keys.
- **Restore remaps every reference into the new organization.** A restored
  opening balances workspace kept pointing at the source organization's journal
  entry and accounts, as did an employee payroll profile's fund and a filed tax
  return's line sources. A new test derives the foreign keys from the schema so a
  table registered for backup can no longer be left out of the restore map.
- **The Transactions report prints dates without a time.** Every row, and the CSV, Excel,
  and PDF exports, showed a line's date as `2026-05-01 00:00:00`.
- **Copying another organization's chart leaves out its deleted accounts.** The setup
  wizard's *Copy an existing organization* option read the source chart without the
  soft-delete filter, so an account merged away in the source came back, active, in the
  new organization.
- **A command run for one organization stays with that organization.** The
  per-company commands (`recurring:generate`, `reminders:send`,
  `depreciation:generate`, `insights:generate`, `reports:send-scheduled`, the time-off
  accrual, and the backfills) matched their `{company}` argument as an id *or* a
  slug, and MySQL coerces `149st-street-bakery` to `149`, so naming one organization
  could sweep a second one into the run. An all-digit argument is now an id and
  anything else a slug.

### Security

- **The Transactions report read other organizations' ledger lines.** Unfiltered,
  the report matched every organization's posted lines in the date range (and
  errored trying to render them); CSV, XLSX, and PDF exports and the group
  subtotals listed those lines outright; and an `?account=` or `?contact=` id
  hand-edited into the URL read another organization's ledger by that id. The
  report is now confined to the current organization's journal entries on every
  path. **Self-hosters running 1.0.0 with more than one organization should
  upgrade.**

### Upgrade notes

- **21 migrations run automatically.** One of them, `allow_duplicate_cheque_numbers`,
  drops a unique index and cannot be reversed once duplicate numbers exist. Back
  up before upgrading (`docker/backup.sh`, or your usual dump).
- **Run `php artisan app:upgrade --verify` once the deploy is up.** The Docker image
  runs `app:upgrade` on boot unless `MIGRATE_ON_BOOT=false`, and the Forge deploy
  script calls it in place of `migrate --force`, so the migrations and both banking
  backfills are already done. Neither passes `--verify`, so the integrity check has
  not run yet: run it by hand, and it finds nothing left to migrate or backfill and
  then runs the check. On Docker that is
  `docker compose exec app php artisan app:upgrade --verify`.
- **Edit locks are on by default.** Set `EDIT_LOCKS_ENABLED=false` to turn them
  off; the lease, heartbeat, idle, and prune windows are `EDIT_LOCKS_*` settings.
- **`config/cheque.php` was rewritten.** Every coordinate is now a text baseline
  measured against Intuit stock, so any layout you customised must be re-measured
  rather than carried over.
- **Expect findings from the first nightly `integrity:check`.** It now reports
  pre-existing invoice and bill paid-cache drift (`integrity:check --fix` repairs
  it) and any historical cheque whose AR/AP line was taxed (open and save each
  one to repost it).
- **API clients must handle `423 Locked`** on update, delete, and action
  endpoints while a person is editing the record, retrying after `Retry-After`.
- See `UPGRADING.md` for the full step-by-step.

## [1.0.0] - 2026-08-15

First public release of LineLedger — free, open-source double-entry accounting
built on Laravel 13, Livewire 4, and Flux UI. Multi-tenant by design, with the
general ledger as the single source of truth.

### Added

- **General ledger** — chart of accounts, manual and recurring journal entries,
  trial balance, and multi-company report groups.
- **Accounts receivable** — customers, estimates, sales orders, invoices, credit
  memos, customer receipts, statements with XLSX export, AR aging, and
  open-credit netting.
- **Accounts payable** — vendors, purchase orders, bills, bill payments, vendor
  credits, cheque printing, AP aging, and 1099 tracking (US).
- **Banking** — deposits, transfers, and bank reconciliation worksheets.
- **Inventory** — items with FIFO/average costing, stock adjustments, and
  received-stock on bill posting.
- **Fixed assets** — asset categories and depreciation.
- **Payroll (Canada)** — employees, pay schedules, and pay runs with CRA-formula
  CPP / EI / income tax (T4127) across all non-Quebec provinces, payroll cheques,
  employee reimbursements, and PD7A / T4 / T4A / ROE forms with CRA XML e-filing.
- **Multi-currency** — home-cents GL with foreign memo columns, daily exchange
  rate fetching, and realized + unrealized gain/loss.
- **Recurring documents** — scheduled recurring invoices and bills generated as
  drafts.
- **Customer payment portal** — magic-link portal at `/pay/{company}` with
  Stripe Connect card payments.
- **Budgeting** — account-level budgets built from scratch or from actuals, with
  budget-vs-actual, overview, and by-month reports.
- **Non-profit & fund accounting** — net-asset classes, ASNPO statement of
  operations and financial position, a fund dimension with interfund transfers,
  and deferred-revenue recognition.
- **Membership & fundraising** — membership levels with dues billing, donations
  and grants with deferral recognition, and CRA donation receipts (T3010).
- **Reporting** — income statement, balance sheet, cash flow statement, AR/AP
  aging, sales/purchases/inventory reports, custom report sections, QuickZoom
  drill-through, and memorized reports and favorites.
- **Tax & CRA filing** — sales-tax codes and tax returns, GIFI statements
  (Schedule 100/125), and entity-aware forms (T2125 with CCA, T5013) driven by an
  organization-type filing profile.
- **Classes & locations** — optional tracking dimensions on transaction lines for
  slicing reports without touching the chart of accounts.
- **Documents** — a folder-based document repository and transaction attachments,
  with auto-attach on reconcile.
- **QuickBooks migration** — an import wizard for QuickBooks data, including full
  general-ledger replay and opening balances.
- **Multi-tenancy & RBAC** — guided company onboarding, per-member section
  access (Owner / Admin / Accountant / Custom), and invitations.
- **Auth** — Laravel Fortify with passkeys (WebAuthn) and two-factor.
- **REST API v1** — versioned `/api/v1` endpoints with API-key abilities/scopes
  and full audit logging.
- **Business Q&A (MCP)** — a read-only Model Context Protocol server exposing
  reporting over per-company OAuth2 (Passport) connectors and API-key auth.
- **Audit log** — every accounting mutation is recorded, including which API key
  (if any) made the change.
- **Backup & restore** — export a company to a portable ZIP and restore it into a
  brand-new company.
- **Object storage** — attachments, organization logos, and backup ZIPs each get
  their own disk setting (`ATTACHMENT_DISK`, `LOGO_DISK`, `BACKUP_DISK`),
  defaulting to the local filesystem. Point them at S3, MinIO, Cloudflare R2, or
  Backblaze B2 when you outgrow a single server; every file records the disk it
  was written to, and `php artisan storage:check` proves a configuration end to
  end, including the public/private split.
- **PDFs** — invoices, statements, and cheques via DomPDF + TCPDF.
- **Public verification page** — `/verification` runs end-to-end accounting
  proofs (multi-year close, imported trial balance, journal import) on real
  seeded data, with downloadable source data and reports.
- **Customer email consent** — invoice emails and payment reminders are opt-in,
  per customer, via *Email invoices to this customer* and *Send payment
  reminders* switches on the customer's **Billing** tab. Sending by hand always
  works and leaves the preference untouched. The REST API accepts and returns
  `invoice_emails_enabled` and `reminder_emails_enabled` on the customer
  resource.
- **Separate Canadian and US sites.** `lineledger.ca` for Canada and
  `lineledger.com` for the US, with the app at `books.lineledger.ca` and
  `books.lineledger.com`. Guests see a one-time banner offering the other
  country's site, and the Terms, Privacy Policy, and other legal documents link
  to the right region.
- **Site admin portal** — platform dashboard, user and organization management
  (including disabling a user account, which revokes every session, OAuth token,
  and API key across all their organizations), organization soft-delete /
  restore / permanent purge, support tickets, and site-wide settings, all
  recorded in the security log.

### Notes for self-hosters

- `ATTACHMENT_DISK`, `LOGO_DISK`, and `BACKUP_DISK` default to local storage;
  set them only if you're moving to object storage, then run
  `php artisan storage:check`. See the README's **Object storage** section.

[Unreleased]: https://github.com/lineledger/lineledger/compare/v1.6.4...HEAD
[1.6.4]: https://github.com/lineledger/lineledger/compare/v1.6.3...v1.6.4
[1.6.3]: https://github.com/lineledger/lineledger/compare/v1.6.2...v1.6.3
[1.6.2]: https://github.com/lineledger/lineledger/compare/v1.6.1...v1.6.2
[1.6.1]: https://github.com/lineledger/lineledger/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/lineledger/lineledger/compare/v1.5.10...v1.6.0
[1.5.10]: https://github.com/lineledger/lineledger/compare/v1.5.9...v1.5.10
[1.5.9]: https://github.com/lineledger/lineledger/compare/v1.5.8...v1.5.9
[1.5.8]: https://github.com/lineledger/lineledger/compare/v1.5.7...v1.5.8
[1.5.7]: https://github.com/lineledger/lineledger/compare/v1.5.6...v1.5.7
[1.5.6]: https://github.com/lineledger/lineledger/compare/v1.5.5...v1.5.6
[1.5.5]: https://github.com/lineledger/lineledger/compare/v1.5.4...v1.5.5
[1.5.4]: https://github.com/lineledger/lineledger/compare/v1.5.3...v1.5.4
[1.5.3]: https://github.com/lineledger/lineledger/compare/v1.5.2...v1.5.3
[1.5.2]: https://github.com/lineledger/lineledger/compare/v1.5.1...v1.5.2
[1.5.1]: https://github.com/lineledger/lineledger/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/lineledger/lineledger/compare/v1.4.6...v1.5.0
[1.4.6]: https://github.com/lineledger/lineledger/compare/v1.4.5...v1.4.6
[1.4.5]: https://github.com/lineledger/lineledger/compare/v1.4.4...v1.4.5
[1.4.4]: https://github.com/lineledger/lineledger/compare/v1.4.3...v1.4.4
[1.4.3]: https://github.com/lineledger/lineledger/compare/v1.4.2...v1.4.3
[1.4.2]: https://github.com/lineledger/lineledger/compare/v1.4.1...v1.4.2
[1.4.1]: https://github.com/lineledger/lineledger/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/lineledger/lineledger/compare/v1.3.1...v1.4.0
[1.3.1]: https://github.com/lineledger/lineledger/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/lineledger/lineledger/compare/v1.2.2...v1.3.0
[1.2.2]: https://github.com/lineledger/lineledger/compare/v1.2.1...v1.2.2
[1.2.1]: https://github.com/lineledger/lineledger/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/lineledger/lineledger/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/lineledger/lineledger/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/lineledger/lineledger/releases/tag/v1.0.0
