# TODOS

## Deployment

### Point both marketing builds at one feature-requests database

**What:** Build the Astro site twice (`PUBLIC_REGION=ca` and `PUBLIC_REGION=us`) with
both deployments reading the same `DB_NAME`.

**Why:** The public feature-request board carries votes and IDs. Two regional databases
would let IDs collide and split votes across the two sites.

**Context:** One shared database keeps IDs unique and votes unified. This lives in the
`lineledger-site` repo, which already has CI covering both region builds. When the
UK marketing twin lands, add a `PUBLIC_REGION=gb` build against the same shared DB.

**Effort:** S
**Priority:** P1
**Depends on:** None

### Move uploads and backups to object storage on the hosted deployments

**What:** Create the two S3 buckets, then set `ATTACHMENT_DISK=s3`, `LOGO_DISK=s3_public`,
and `BACKUP_DISK=s3` on each hosted site.

**Why:** The capability shipped but isn't switched on. Every hosted deployment still
writes attachments, logos, and backups to the release directory's `storage/app`, so a
deploy that swaps the release directory loses them, and a second app server would never
see the first one's uploads. This is the failure mode the feature was built to prevent.

**Context:** Two buckets, because logos must be publicly readable and attachments and
backups must not: `AWS_BUCKET` (private) and `AWS_PUBLIC_BUCKET` + `AWS_PUBLIC_URL`
(public-read). Keep each region's bucket in the country it serves — `ca-central-1` for
the Canadian site. The three disk roles are independent, so you can move logos first and
leave backups local if you want to stage it. **Run `php artisan storage:check` after
switching** — it round-trips an object through each disk and then fetches it
unauthenticated to prove the public/private split is actually right. Existing files keep
resolving from their recorded per-row disk, so no backfill is needed; only new uploads
land on S3.

**Effort:** S
**Priority:** P1
**Depends on:** None

## Documentation

### Sync the marketing-site docs mirror to 1.2.0

**What:** Bring `~/Code/lineledger-site` up to date with the in-app docs (36 pages as of
1.2.0, including the new Languages and United Kingdom & VAT pages): the pages under
`src/content/docs`, the `public/images/docs` screenshots, the three tutorials, and the
`src/config/docs-nav.ts` grouping, now that the in-app docs nav mirrors the app sidebar.

**Why:** The site was last synced 2026-08-15 and already contradicts the app — pages, nav
order, and screenshots have all moved since.

**Context:** The in-app docs are the source of truth (`resources/views/pages/docs/`, screenshots
in `public/docs/screenshots/<page>/`). Mirror them page by page rather than rewriting; the site's
nav grouping should follow the app sidebar order the in-app nav now uses.

**Effort:** M
**Priority:** P1
**Depends on:** None

## Testing

### End-to-end test for the guest country-switcher banner

**What:** A browser test that loads a page on a `.ca` host as a guest, asserts the
banner offers the US and UK sibling sites, and follows a link to `APP_URL_US`
(or `APP_URL_GB`).

**Why:** The country-switcher is guest-facing and currently covered
only at the unit level (`Country::fromHost`). The rendering, the `ll_region` cookie, the
referrer short-circuit, and the cross-origin handoff are all untested end-to-end.

**Context:** Feature coverage already lives in `tests/Feature/BrandingTest.php` for
`resources/views/components/geo-banner.blade.php` and the `geoBanner` component in

**Why:** The banner is the only cross-region navigation and it is currently covered
only at the unit level (`Country::fromHost`). The rendering, the `ll_region` cookie, the
dismiss action, and the cross-host link are untested.

**Context:** Flagged during the pre-launch audit as the region split's untested path.
Needs the second deployment, or a host-header stub, to assert the
cross-origin link meaningfully. The banner and its Alpine block are
`resources/views/components/geo-banner.blade.php` and the `geoBanner` component in
`resources/js/app.js`.

**Effort:** M
**Priority:** P2
**Depends on:** A decision on keeping the country-switcher banner; no sibling
deployments are planned since books.lineledger.ca was shut down.

### Add the new in-app docs pages to the marketing site's docs-nav slug test

**What:** The marketing site's docs-nav test enforces slug pairing between its nav and its
content pages, so each new in-app docs page — `opening-balances`, `insights`,
`employee-portal`, `site-administration`, `self-hosting`, and in 1.2.0 `languages` and
`united-kingdom` — must be added there (nav entry +
content page) or that suite fails once the mirror is synced.

**Why:** Without the pairing, the site build passes while the new pages are silently
unreachable from its nav.

**Effort:** S
**Priority:** P2
**Depends on:** Sync the marketing-site docs mirror to 1.2.0

## API v2

Breaking changes to `/api/v1`, held back so v1 stays additive. None of these is
implemented. Each lands in a new `/api/v2`, with v1 kept running beside it.

### PATCH as JSON Merge Patch, with lines addressed by id

**What:** `PATCH` takes an RFC 7396 merge patch on the header, and a document's lines
are addressed by `id`: add, update and remove instead of replacing the whole set.
`PUT` stays a full replacement.

**Why:** Today `PATCH` and `PUT` are the same full update. An integration must read the
record, change it and send it all back, and `lines` replaces every line, so a client
that only changes a memo still rewrites the lines.

**Context:** The Save actions delete a document's lines and rebuild them, so a line's
id changes on every update today; v2 needs them to update lines in place. A posted
document reposts in place (`repost()`), so per-line edits still rebuild one journal
entry. Also needs a line `id` in every line schema.

**Effort:** L
**Priority:** P2
**Depends on:** None

### DELETE never voids

**What:** Remove the `Deprecation` path: `DELETE` of a posted document deletes it (as
`?permanent=true` does now) or refuses it, and only `POST …/void` voids.

**Why:** One verb meaning two things depending on a document's status is the v1
behaviour integrators most often misread. The `Deprecation` and `Link` headers have
pointed at `POST …/void` since 1.5.0.

**Context:** `?permanent=true` and the void actions already exist; v2 makes the
permanent delete the default and drops the query flag.

**Effort:** S
**Priority:** P2
**Depends on:** None

### If-Match required on writes

**What:** `PATCH`, `PUT`, `DELETE` and actions without `If-Match` answer
`428 Precondition Required`.

**Why:** In v1 a missing `If-Match` keeps last-write-wins, so two clients can still
overwrite each other unless both opt in.

**Context:** `CheckIfMatch` and `Preconditions` already run on every conditional route;
v2 adds a `precondition-required` problem type and refuses an absent header.

**Effort:** S
**Priority:** P2
**Depends on:** None

### problem+json as the default error type

**What:** Errors are sent as `application/problem+json` unless the client asks for
`application/json`.

**Why:** v1 sends problem bodies as `application/json` unless `Accept` names
`problem+json`, to avoid surprising older clients.

**Context:** `ProblemResponse::make()` picks the content type in one place, and the
legacy `message` field can go too.

**Effort:** S
**Priority:** P3
**Depends on:** None

### Search with the HTTP QUERY method

**What:** A `QUERY` request with a JSON body for list searches (filters, sort, cursor),
once OpenAPI 3.2 tooling and clients support it.

**Why:** List filters are query-string only, which limits complex filters (several
statuses, nested conditions) and the length of the URL.

**Context:** The spec is already OpenAPI 3.2.1, which can describe `query` operations.
Check the validator, Redoc and common client generators first.

**Effort:** M
**Priority:** P3
**Depends on:** Tooling support for QUERY

### Signed webhooks

**What:** Webhooks signed per the Standard Webhooks spec (`webhook-id`,
`webhook-timestamp`, `webhook-signature`), with events such as `invoice.posted`,
`invoice.voided`, `receipt.posted` and `document.deleted`, retries with backoff and an
endpoint to replay deliveries.

**Why:** Integrations poll `updated_since` and `/deletions` today. Webhooks would let
them react to changes without polling.

**Context:** The events map onto the posters (`JournalPoster::post()` and `void()`) and
`TransactionDeleter`. Deliveries go through the queue. Endpoints and secrets would be
managed per organization in Settings → Security, next to API keys.

**Effort:** L
**Priority:** P2
**Depends on:** None

### Money field naming

**What:** Either rename `*_cents` to `*_minor`, or keep `*_cents` and document the minor
units of currencies that don't have two decimals.

**Why:** `*_cents` reads wrongly for a currency with no or three decimal places
(JPY, KWD) on a foreign-currency document.

**Context:** Home currencies are held to two decimals (`forceLegacyHomeCurrency`
exists only for older data), so the question concerns the foreign-currency memo
columns and document currencies.

**Effort:** M
**Priority:** P3
**Depends on:** None

## Completed

## Known limitations in 1.2.0

Documented in the in-app docs (Languages, United Kingdom & VAT) and the CHANGELOG; listed
here so they are picked up deliberately rather than rediscovered.

### Report PDFs are English-only

**What:** 33 of the 39 templates in `resources/views/pdf/reports/` (cash flow, general
ledger, trial balance, sales tax, T4, PD7A, the Revenu Québec remittance, …) hard-code
English, as do `pdf/reconciliations/show.blade.php` and `pdf/donations/receipt.blade.php`.
The on-screen reports are translated; their PDF exports are not.

**Why:** A French-speaking organization prints mixed-language reports.

**Context:** Wrap the strings in `__()` and add `lang/fr.json` entries; `ReportCopy` already
registers report names. Date formats should go through `Locales::formatDate()`.

**Effort:** M · **Priority:** P2 · **Depends on:** None

### Amounts are not localized in French

**What:** Most amounts on screen and on printed documents go through `number_format()` and
keep the `1,234.56` / `$` prefix style in French; only the ~24 views that call
`Money::format()` print the `fr_CA` form (`1 234,56 $`). A French tax line also mixes styles
("TPS (5 %) 5.00%").

**Context:** Route display amounts through `Money::format()` (or a Blade helper around it),
starting with the customer-facing PDFs in `resources/views/pdf/`.

**Effort:** M · **Priority:** P3 · **Depends on:** None

### Vendors have no document language

**What:** The customer form has a Language field; the vendor form doesn't, so purchase
orders, cheques and other vendor documents always use the organization's language.

**Effort:** S · **Priority:** P3 · **Depends on:** None

### UK payroll, Making Tax Digital and Gift Aid

**What:** Payroll is Canada-only (`JurisdictionProfile`), the VAT Return is worked out but
not submitted to HMRC (copy the boxes into MTD software), and Charity is not offered
outside Canada, so there are no Gift Aid receipts.

**Effort:** L each · **Priority:** P3 · **Depends on:** Demand from UK users

### ICU locale is pinned to Canada

**What:** `Locales::icu()` maps `en` → `en_CA` and `fr` → `fr_CA` for every organization, so
a UK organization's number formatting follows Canadian conventions where the two differ.
Currency symbols and day-first document dates are already per-country.

**Effort:** S · **Priority:** P3 · **Depends on:** None

## Known issues found during the 1.2.0 docs capture

### Filed and completed timestamps print in UTC

**What:** A filed tax return's "Filed 2026-10-18 05:48:26 by …" stamp and a completed bank
reconciliation's Completed time show the raw UTC timestamp, not the organization's timezone
(a BC club saw 05:59 for a reconciliation finished at 22:59 the evening before).

**Effort:** S · **Priority:** P2 · **Depends on:** None

### Narrow inputs clip their values on line-item forms

**What:** The per-tax amount field on cheque and expense lines shows "26.0(" for 26.00; the
Service date on estimate and sales-order lines shows only "yyyy-mm"; and on purchase orders
and vendor credits the wider Account column squeezes Class and Location to two letters.
Dragging a column wider works around it.

**Effort:** S · **Priority:** P3 · **Depends on:** None

### UK demo invoices print no terms

**What:** `UkDemoCompanySeeder` creates invoices without payment terms, so TERMS prints "—" even
when the due date is 30 days out. Seed the UK payment terms on its invoices.

**Effort:** S · **Priority:** P3 · **Depends on:** None

## Known issues found during the 1.1.0 docs audit

### Template-based import steps can't read a Windows-1252 CSV

**What:** The Items, Open invoices (template layout), Open bills, Inventory on hand, Fixed
assets and Trial balance steps read the file byte for byte through `CsvParser`, which does no
encoding conversion and does not strip a UTF-8 byte-order mark. Excel's plain "CSV" on
Windows is Windows-1252, so accented names (Café, Montréal) arrive as invalid UTF-8; Excel's
"CSV UTF-8" adds a BOM that hides the first column.

**Why:** The QuickBooks-export readers (chart of accounts, contacts, open invoices in the QB
layout) already convert Windows-1252; the template steps should behave the same. The docs
currently tell users to export from Google Sheets or LibreOffice instead.

**Effort:** S · **Priority:** P2 · **Depends on:** None

### A copied 2210 account gets the new organization's provincial agency

**What:** When the setup wizard copies another organization's chart, `seedProvincialSalesTax()`
attaches the NEW organization's provincial agency and tax code to any non-system tax-payable
account coded 2210, whatever tax it was for (e.g. a BC "PST Payable" copied into a Manitoba
organization gets Manitoba RST).

**Why:** The account name and the agency then disagree. Either rename the account to match or
skip the provincial seeding when the copied account's tax does not match the new province.

**Effort:** S · **Priority:** P3 · **Depends on:** None
