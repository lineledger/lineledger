# LineLedger

Free, open-source double-entry accounting — a web application
built with [Laravel 13](https://laravel.com), [Livewire 4](https://livewire.laravel.com),
and [Flux UI](https://fluxui.dev) (Free) on [Tailwind CSS v4](https://tailwindcss.com).

Multi-tenant by design: every user belongs to one or more **organizations**, each
with its own chart of accounts, books, branding, and team. (The UI says
"organization"; the model, routes, and `{company}` route param are still named
`company` in code.) The general ledger is
the source of truth — every posting document (invoice, bill, receipt, cheque,
deposit) writes balanced journal entries, and the reports read straight back off
the GL.

**[Live demo](https://demo.lineledger.com)** (no signup) ·
**[Install](#install)** ·
**[Getting started guide (PDF)](https://github.com/lineledger/lineledger/releases/latest/download/lineledger-getting-started.pdf)** ·
**[Announcements](#announcements)** ·
**[Support](#support)**

<img src="public/docs/screenshots/dashboard/dashboard.png" width="720" alt="The LineLedger dashboard: a daily insight, upcoming deadlines, cash, receivable and payable totals, a cash flow chart and recent transactions">

## Run it yourself, or let us host it

**Self-hosting is free**, with every feature on. Pick a route under [Install](#install).

**LineLedger Books** is the paid, hosted version: the same software, run by us, so there
is no server to keep. It is in beta.

| Where | Who it is for | Details and pricing |
| --- | --- | --- |
| Canada | Canadian organizations | [lineledger.ca/pricing](https://lineledger.ca/pricing) |
| United States and international | Organizations in any country | [lineledger.com/pricing](https://lineledger.com/pricing) |
| United Kingdom | UK organizations | Coming soon to lineledger.co.uk, while we work through the UK regulatory requirements |

You can export a full backup from LineLedger Books at any time and restore it on your own
server.

## Status

LineLedger is at **1.6.3**, released December 28, 2026. **It fixes a critical security hole:
every install on an earlier version should upgrade now.** Livewire, a library LineLedger uses,
could let an attacker run code on the server
([GHSA-cj62-77f8-5j8p](https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p)).
[`UPGRADING.md`](UPGRADING.md) says what to do if you can't upgrade right away, or think
someone got in first.

[`CHANGELOG.md`](CHANGELOG.md) has every release. Running an existing install? Read
[`UPGRADING.md`](UPGRADING.md) before you pull: it covers the backup-first,
`php artisan app:upgrade` path for both Docker and Forge, and the same material is in
the in-app docs under **Self-hosting & upgrades** (`/docs/self-hosting`, once signed in).

**Payroll for 2027 is in 1.6.0. It is for Canada only, and it is experimental.** It
covers every province and territory, Quebec included. There is no payroll for the United
States, the United Kingdom or any other country. Check each pay run against the CRA's
Payroll Deductions Online Calculator (PDOC), or Revenu Québec's WebRAS for Quebec,
before you pay employees or send a remittance. LineLedger 1.5.10 and earlier refuse pay
dates after December 31, 2026.

The software is provided **as is, used at your own risk, and is not a substitute for
professional accounting or tax advice**. Please read the
[Disclaimer & no warranty](#disclaimer--no-warranty).

## Releases and roadmap

LineLedger is under active development. Our usual rhythm, though not a guarantee, is a
**minor release about every 4 weeks** and a **patch release at least every week**.

- **`main`** is the stable line. Patch releases are cut from it.
- **`next`** holds what is planned for the next minor release. To try it early, see
  [Release channels](#release-channels).

What is planned for the next minor release will be listed here once work on it starts.

## Announcements

**Highly recommended, especially if you host LineLedger yourself:** sign up at
**[lineledger.com/newsletter](https://lineledger.com/newsletter)** for new releases and
news by email, at least monthly. Choose Canada, the United States, the United Kingdom or
any mix of them.

To hear about every release, patches included, also choose **Watch → Custom → Releases**
at the top of this repository.

## Support

| Where | Use it for |
| --- | --- |
| [GitHub Issues](https://github.com/lineledger/lineledger/issues) | Bugs: something is broken or gives a wrong figure |
| [GitHub Discussions](https://github.com/lineledger/lineledger/discussions) | Ideas, feature requests, questions and general discussion |
| [hello@lineledger.com](mailto:hello@lineledger.com) | Anything private, and LineLedger Books accounts |

Support is best effort, with no guaranteed response time.

- **Issues and Discussions are public.** Never post real financial data, Social Insurance
  Numbers, passwords, your `.env` file or your `APP_KEY`.
- **Found a security problem?** Report it privately, as [`SECURITY.md`](SECURITY.md)
  describes.
- **Want to contribute code?** Start with an issue or a discussion before you open a pull
  request; see [`CONTRIBUTING.md`](CONTRIBUTING.md).

## Install

Pick the route that fits; each links to its full guide further down.

| You want | Use | You need |
| --- | --- | --- |
| The quickest start, nothing to configure | [DigitalOcean Droplet (one click)](#deploy-on-a-digitalocean-droplet-one-click) | A DigitalOcean account |
| Your own server or VM | [Self-hosting with Docker](#self-hosting-with-docker) | Docker and Docker Compose |
| Managed infrastructure, no server to patch | [DigitalOcean App Platform](#deploy-on-digitalocean-app-platform) | `doctl`, a DigitalOcean API token |
| A Laravel host you already use | [Laravel Forge](#deploy-laravel-forge--digitalocean) | PHP 8.5, MySQL 8 |
| To try LineLedger on your own computer, without a server (**alpha**) | [Desktop app](#desktop-app-alpha) | A Mac with Apple silicon, or Windows on a 64-bit Intel or AMD PC |
| To work on the code | [Develop with Docker](#develop-with-docker) or [Develop](#develop) | Docker, or PHP 8.5 + Node |

**Quickest start (DigitalOcean Droplet):**

1. Create a Droplet: choose **LineLedger** in the DigitalOcean Marketplace. Until
   the listing is live, create an **Ubuntu 24.04** Droplet with at least 2 GB of
   memory and paste this under **Advanced options → Add initialization scripts**:

   ```bash
   #!/bin/bash
   curl -fsSL https://raw.githubusercontent.com/lineledger/lineledger/v1.6.3/docker/digitalocean/droplet/install.sh | bash
   ```

2. A few minutes after it boots, open `http://<droplet-ip>` and register. The first
   account becomes the site admin and can sign in without email.
3. Turn on two-factor authentication (**Settings → Security**), which the site admin
   area requires, and set up email in **Admin → Email**. Then give it your own domain
   with HTTPS: point an `A` record at the Droplet and run
   `lineledger domain books.example.com` over SSH.

Whichever route you take, **back up `APP_KEY`**: it encrypts stored secrets, and a
database restored without it can't read them. Upgrading later? Read
[`UPGRADING.md`](UPGRADING.md) first.

## Desktop app (alpha)

A LineLedger that runs on your own computer, for one person, with no server: the same
software in an app window, with its books in a file on your disk.

> [!WARNING]
> **The desktop app is in alpha testing. Use it at your own risk.** Don't keep your only
> copy of real books in it. Things will change and break, and an update may not be able to
> carry your data forward. Like the rest of LineLedger it comes with
> [no warranty](#disclaimer--no-warranty).

**Where it stands**

- The Mac app needs Apple silicon. The Windows app is newer and has been tested less.
- The Windows app is signed by Local Foundry, Inc., which makes LineLedger, but Windows may
  still warn you while it is new. The Mac app isn't signed yet, so macOS blocks it the first
  time you open it. Neither can update itself.
- Reading Excel files and writing Word files don't work in it yet.
- Scheduled work, such as recurring invoices, runs only while the app is open.
- Email isn't set up, and sending it from the app hasn't been tested.
- The SQLite inside it has a known bug that can, rarely, damage a database. Back up often.

**Install it.** Version 1.6.3-alpha.1:
It fixes a critical security hole that is in every earlier version, so replace those.

| | Download | The first time you open it |
| --- | --- | --- |
| Mac (Apple silicon) | [LineLedger-1.6.3-alpha.1-arm64.dmg](https://downloads.lineledger.ca/LineLedger-1.6.3-alpha.1-arm64.dmg) | Drag it to Applications and open it. macOS blocks it: go to System Settings → Privacy & Security and choose **Open Anyway** |
| Windows (64-bit) | [LineLedger-1.6.3-alpha.1-setup.exe](https://downloads.lineledger.ca/LineLedger-1.6.3-alpha.1-setup.exe) | Run it. If Windows says it protected your PC, choose **More info**, check that the publisher is **Local Foundry, Inc.**, then **Run anyway** |

Check a download against the
[SHA-256 checksums](https://downloads.lineledger.ca/LineLedger-1.6.3-alpha.1-SHA256SUMS.txt)
before you get past a warning.

**Use it.** Register an email address and a password; the account exists only on this computer.
The app then shows a **recovery code**. Save it somewhere other than this computer: it is the only
way back in if you lose the password. You sign in again each time you open the app.

**Your books** are in `~/Library/Application Support/LineLedger` on a Mac and
`%APPDATA%\LineLedger` on Windows, apart from the app. To
back up everything, quit LineLedger and copy that whole folder. Keep its `app.key` file
with it: without that, encrypted details such as Social Insurance Numbers can't be read.
Settings → About shows the folder.

**Update it.** Quit LineLedger, download the new version and install it over the old one.
It asks before it replaces the old one, and your books stay where they are. The name under
the icon shows which version you have. Don't go back to an older version: it can't open
books a newer one has upgraded.
If the new version changes the database, it first saves a
copy of your books in the folder's `before-update`, and changes nothing if it can't.

**Build it yourself** with PHP 8.5, Composer and Node 22, on the system you build for:
`desktop/build/build.sh mac arm64`, or `desktop/build/build.sh win x64` in Git Bash. The
result is in `desktop/dist`.

Tell us what works and what doesn't in
[discussion #511](https://github.com/lineledger/lineledger/discussions/511). Never post
real financial data there.

## What's in here

- **English and French** — the staff app, customer and vendor documents, emails, and
  both portals. Each user picks their own language; an organization has a document
  language and a customer can have their own, which their documents, emails and portal
  follow. A new Québec organization starts in French. Most report PDFs are still
  English-only.
- **Canada, the United States and the United Kingdom** — each organization picks its
  country at setup and gets a starter chart, tax codes, tax agencies, currency, time
  zone and fiscal year to match: GST/HST/PST/QST and the CRA in Canada, a sales-tax
  placeholder to fill with your state's rates in the US, and VAT with HM Revenue & Customs (or Isle of Man Customs and Excise) in
  the UK, where documents print in pounds with day-first dates and the Companies House
  number.
- **General ledger** — chart of accounts (with drill-through to each account's
  ledger), manual journal entries and journal-entry templates, recurring journal
  entries, trial balance, and class/location dimensions tracked on every
  transaction line.
- **Opening balances** — an owner-only workspace at `/{company}/opening-balances`
  for an organization that starts without an import: a draft trial balance (CSV
  import or an editable grid) held as targets, per-customer opening AR and
  per-vendor opening AP as real opening documents you can name after the old
  books, outstanding cheques and deposits in transit posted at their original
  dates, plus inventory and fixed-asset imports. Nothing locks — one opening journal
  entry follows every save and lands the as-of ledger exactly on the targets.
- **Accounts receivable** — customers, estimates, sales orders, invoices, credit
  memos, customer receipts, AR aging, open-credit netting, and **customer
  statements**: open invoices as of a date, or account activity over a period,
  rendered in the invoice's customer-facing PDF style with an aging strip and a memo
  column — view, download, or email with the PDF attached and a portal link, from the
  customers list or the AR statement report, previewed on their own page with a date
  range and a choice of columns. A customer's overpayment can be refunded straight
  from the invoice, by card or cheque. Sales reps on invoices and credit memos (also
  via the API). **Subtotal, Discount and Payment** items add a running subtotal, a
  discount or a payment received as a line of its own.
- **Accounts payable** — vendors, purchase orders, bills, bill payments, vendor
  credits, AP aging, 1099 tracking (US), and a **Vendor Activity** report listing
  every posted transaction with a vendor — bills, payments, credits, cheques, expenses
  and journal entries — with the vendor list's name and balance drilling separately
  into activity and the AP statement.
- **Cheques** — cheque printing calibrated to Intuit pre-printed voucher stock
  (every field re-measured to a baseline in `config/cheque.php`, a YYYYMMDD date comb,
  and a printed payee mailing address block for window envelopes), a linked payee
  picker across vendors, customers, employees and Other names, duplicate-a-cheque,
  repeatable cheque numbers ("EFT", "DD"), per-line customer or vendor on a line that
  settles a receivable or payable (never taxed twice), and editing a posted cheque,
  which reposts the same journal entry in place.
- **Other names** — QuickBooks-style payees that are not a vendor, customer, or
  employee. Managed in **Settings → Lists → Other names**, with a one-way conversion
  to any of the three roles.
- **Banking** — a read-only bank register that shows each document's own memo,
  deposits (an undeposited-receipts picker with select-all, sortable columns and
  PDF/CSV/XLSX export), transfers, bank reconciliation worksheets, and bank-statement
  import (CSV, Excel, OFX/QFX/QBO, PDF) with rules, payee and tax-code suggestions,
  bill matching and a For Review queue. A cash-flow forecast reads off the same data.
- **Recurring documents** — recurring invoices, bills, and journal entries generated
  as **drafts** by the scheduler, on a fixed day of the month, the last day, or the
  last business day (the same anchors drive scheduled report emails).
- **Inventory** — items, FIFO/average costing, stock adjustments, received-stock
  on bill posting.
- **Fixed assets** — asset categories, depreciation, and a nightly job that drafts
  the period's depreciation entries.
- **Payroll** *(Canada, experimental)* — employees, pay schedules, and pay runs with CPP / EI /
  income-tax calculation (CRA T4127), full **Quebec** support (QPP / QPP2 / QPIP /
  EI-QC + federal abatement and Revenu Québec provincial tax), payroll cheques, pay
  statements by email, a PD7A remittance worksheet, and T4 / T4A / RL-1 / ROE filings with CRA- and Revenu
  Québec-ready XML. Payroll is experimental: check results against the CRA's Payroll
  Deductions Online Calculator (PDOC) before paying employees or filing, and an
  organization confirms it understands this when it turns payroll on. Rates need a
  yearly refresh — see [Operating & maintenance](#operating--maintenance).
- **Time tracking & time off** — time entries, time-off policies with automatic
  accrual, and employee time-off requests.
- **Employee self-serve portal** — magic-link portal at `/my-pay/{company}` where
  employees see pay stubs, download T4 / RL-1 slips, and submit time and time-off
  requests.
- **Employee reimbursements** — expense claims that post to the employee's payable.
- **Multi-currency** — home-cents GL with foreign memo columns, daily exchange
  rate fetching, realized + unrealized gain/loss. Two-decimal currencies only:
  zero- and three-decimal currencies (JPY, KRW, BHD, KWD, …) can't be used as a
  home or foreign currency yet, because every amount is stored in hundredths.
- **Budgeting** — account-level budgets with budget-vs-actual, overview, and
  by-month reports; build from prior-year actuals.
- **Non-profit & fund accounting** *(org-type gated)* — net-asset subtypes,
  ASNPO statements, restricted funds with interfund transfers, grant tracking with a
  grants-summary report, and donation receipts (T3010).
- **Customer payment portal** — magic-link portal at `/pay/{company}` with
  Stripe Connect card payments.
- **Reporting** — income statement, balance sheet, cash flow statement, AR/AP
  aging, sales/purchases/inventory reports, a sales-by-rep drill-down (per-rep
  breakdown by revenue account with prior-period comparison, and a Rep column on the
  internal AR statement), Vendor Activity, management report packages, combined
  multi-organization report groups (with a per-line cash-flow activity override),
  custom report sections, QuickZoom drill-through, memorized reports and favorites,
  and scheduled report emails. Exports are stamped in the organization's timezone.
- **Daily insights** — a per-organization "Did you know?" dashboard card computed
  nightly, with a browsable history and a profit-insights report.
- **Payment reminders** — per-customer opt-in dunning that emails overdue invoices
  every morning.
- **Tax** — sales-tax codes; sales-tax returns that take adjustments (a commission, a
  fee, a balance carried forward) and reconcile to the tax payable account before they
  file; a **VAT Return** *(UK)* that works out HMRC's nine boxes from the books (copy
  them into Making Tax Digital software to submit), under the normal rules or HMRC's
  **Flat Rate Scheme** with your own flat rate, where filing posts the scheme's effect
  to the ledger; the combined **GST/HST and QST return** (FPZ-500) *(Québec)*; and GIFI
  Schedule 100/125 statements *(Canada)*.
- **Documents** — a per-organization document repository (folders + private-by-default
  sharing) plus a unified transaction-attachment index.
- **Document inbox** — drop receipts and bills in by drag-and-drop or by forwarding
  them to a per-organization email address, with optional OCR extraction, then turn
  them into bills or expenses.
- **Multi-tenancy & RBAC** — guided organization onboarding, an Owner plus roles
  (15 predefined, or your own) that grant permissions per activity, invitations.
- **Edit locks** — one member edits a record at a time. Opening a record to edit
  takes a short lease; other members see who is editing instead of the form, show-page
  and list actions wait, and the Owner or anyone whose
  role allows it (Full Access does) can take over. The open page renews the
  lease by heartbeat, releases it on leave, lets it expire about two minutes after the
  tab closes, and pauses it after 15 minutes idle. A save is refused if the lease was
  lost or the record changed underneath, and the API answers `423` with `Retry-After`
  while a record is held. Tunable (or off) with `EDIT_LOCKS_*` — see
  [Optional subsystems](#optional-subsystems).
- **Site admin portal** — a platform-operator area at `/admin` (site admins only,
  2FA + password re-challenge): every user and organization, platform-wide account
  disable, organization soft-delete / restore / permanent purge, support-ticket
  triage, and site-wide maintenance-mode and registrations-open switches. The first
  user to register on a fresh install becomes the site admin.
- **Support tickets** — in-app tickets users raise and site admins answer.
- **Navigation & keyboard ergonomics** — per-user sidebar preferences (Settings →
  Sidebar, backed by the `nav_preferences` table); **Escape goes back** to the
  previous page (per-user switch in Settings → Appearance; open modals, dropdowns and
  pickers still close first); a click anywhere in a date field opens the calendar; an
  in-cell amount calculator that understands `+ − × ÷`; line-item columns you can drag
  wider; an account picker you type a GL number or name into; ⌘K search that opens an
  account's General Ledger; the organization switcher opens the chosen organization's
  Dashboard in a new tab; and the banking screens remember the last account you
  worked in.
- **Auth** — Laravel Fortify with passkeys (WebAuthn) and two-factor, with an
  optional organization-wide 2FA requirement (`require_two_factor`) that makes
  owners/admins enrol before they can use the app, an optional Cloudflare Turnstile
  challenge on the public auth forms, and a per-IP registration throttle. Removing a
  member or downgrading their role immediately tears down their sessions, organization API
  keys, and OAuth tokens (`AccessRevoker`).
- **Single sign-on** *(off by default)* — log in through your own identity provider
  (OpenID Connect), with an allowed-groups list and logout at either end. People without
  an invitation can ask to join an organization whose owner allows their email domain. See
  [Optional subsystems](#optional-subsystems).
- **REST API v1** — versioned `/api/v1` endpoints with API-key abilities/scopes
  and full audit logging (see [`docs/api-v1.md`](docs/api-v1.md)). 1.6.0 adds reports,
  sales receipts and their refunds, batches of up to 50 requests, safe retries with
  `Idempotency-Key`, `updated_since` for syncing, and a connect link that gives an app
  its key without copying one. The parts a WooCommerce plug-in needs are a **beta**.
- **Webhooks** — an organization registers addresses (Settings → Webhooks, or
  `/api/v1/webhook-endpoints`) and LineLedger POSTs a small signed event to them when a
  record the API serves is created, updated or deleted, whoever made the change. An
  endpoint is sent only what whoever set it up may read, and is paused when they lose
  their access or their API key is revoked. An API key sees and changes only the
  endpoints it registered; Settings shows them all. Failed deliveries are retried for
  about a day, and an endpoint that has failed 20 times in a row and for 24 hours is
  switched off with an email to whoever set it up and the owners. Only `https://`
  addresses on the public internet are called (see
  [`WEBHOOKS_ALLOW_PRIVATE_ADDRESSES`](#environment)), directly and never through an
  outbound proxy.
- **Business Q&A (MCP)** — a read-only [Model Context Protocol](https://modelcontextprotocol.io)
  server (24 reporting tools, 7 resources, 4 prompts) that answers plain-language
  finance questions from any MCP-capable AI assistant over an API key or one-click
  OAuth. Sales reps are exposed to the sales report and invoice listing.
- **Agentic MCP writes** *(off by default)* — a second MCP server that can draft
  invoices, bills, expenses, and journal entries through a **propose → confirm**
  handshake: the assistant stages a proposal, a human confirms it, and only then does
  it post. Requires **both** the operator switch `MCP_WRITE_ENABLED=true` and the
  per-organization **AI assistant writes (MCP)** switch on the organization's edit
  page, and every write goes through the same actions, permission checks, and audit
  log as the UI.
- **Data migration** — guided QuickBooks import: full-history general-ledger
  replay or an opening trial balance, with account mapping. Anything left over after
  setup goes through the opening-balances workspace above.
- **Audit log** — every accounting mutation is recorded, including which API key
  (if any) made the change.
- **Backup & restore** — export an organization to a portable ZIP and restore it into
  a brand-new organization.
- **PDFs** — invoices, statements, and cheques via DomPDF + TCPDF.
- **Public verification page** — `/verification` runs end-to-end accounting proofs
  (multi-year close, imported trial balance, QuickBooks journal import) on real
  seeded data, with downloadable source data and reports; see
  [Verification](#verification).

## Tech stack

| Layer | Choice |
| --- | --- |
| Runtime | PHP 8.5+ with `intl` |
| Framework | Laravel 13 (`laravel/framework` 13.49 as of 1.6.3) |
| UI | Livewire 4 + Flux UI Free + Tailwind CSS 4 (Vite) |
| Charts | Chart.js 4 (`chart.js`) for the dashboard and report chart panels (`resources/js/charts.js`) |
| Auth | Laravel Fortify + passkeys (WebAuthn, configured in `config/fortify.php`); OAuth2 via Laravel Passport (MCP); optional Cloudflare Turnstile on the auth forms (`config/turnstile.php`) |
| Database | MySQL 8 (local) / SQLite (CI) |
| Queue & cache | database driver by default (Redis-ready) |
| Object storage | `league/flysystem-aws-s3-v3` — S3 or any S3-compatible store (MinIO, R2, B2) for attachments, logos and backups; local disks by default. See [Object storage](#object-storage) |
| Payments | Stripe Connect — an organization's own customers pay its invoices by card, via `stripe/stripe-php` |
| AI / MCP | Laravel MCP server (`laravel/mcp`) — read-only Q&A tools + an opt-in write server |
| AI (in-app) | Optional and off by default, all behind `ANTHROPIC_API_KEY`: document-inbox OCR, AI daily insights, the bank-import PDF fallback, and the transaction-classification fallback. An organization can also turn all AI off for itself, MCP connections included. See [Optional subsystems](#optional-subsystems) |
| Mail | Any Laravel mailer; Resend bundled (`resend/resend-php`), `log` by default |
| PDFs | `barryvdh/laravel-dompdf` + `tecnickcom/tcpdf` + `setasign/fpdi` (slip templates) |
| PDF text extraction | poppler `pdftotext` when installed, else the bundled pure-PHP `smalot/pdfparser` (bank-statement import) |
| Spreadsheets | `openspout/openspout` (XLSX export) |
| Observability | Laravel Nightwatch (`laravel/nightwatch`), opt-in via `NIGHTWATCH_ENABLED` |
| Tests | Pest 4 / PHPUnit 12 (PHP) + Node's built-in test runner (`tests/js/`) |
| Static analysis | PHPStan / Larastan (baselined, runs in CI) |
| Tooling | Laravel Pint, Laravel Boost (MCP) |

## Develop

You need PHP 8.5 (with the `intl` extension), Node 22+ (the JS tests use Node's built-in runner), and MySQL 8.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed     # dev/QA only — seeds a demo site admin (test@example.com / password); refuses to run in production
php artisan storage:link       # serve uploaded logos / attachments
composer run dev               # server + queue worker + pail + vite, all in one
```

`composer run dev` runs four processes under one command via `concurrently`:
the PHP dev server, the queue worker (`queue:listen`), the log tailer (`pail`),
and Vite. The app is then at <http://localhost:8000>.

> `composer run setup` does the same first steps non-interactively (install, key
> generate, migrate, npm build) but **without `--seed`** — it's meant for a clean
> install, not the demo data. Use the block above if you want the seeded login.

> **Demo organizations.** `migrate --seed` creates only the site-admin login. The
> data set every in-app docs screenshot was captured against — **Demo Company Inc.**
> and **Demo Community Society** (a registered charity, for the non-profit flows) —
> comes from a standalone, idempotent seeder:
> `php artisan db:seed --class=DemoCompanySeeder`. Re-running it wipes and rebuilds
> both organizations, so screenshots can be regenerated at will. For the United
> Kingdom, `php artisan db:seed --class=UkDemoCompanySeeder` adds **Thames Valley
> Trading Ltd** (two VAT quarters, one filed) and **Laxey Craft Brewery Ltd** (Isle of
> Man) to the same login.

> **Heads-up:** the queue worker matters in dev too — backups, restores,
> recurring-document generation, document-inbox processing, and emails are queued
> jobs. Without a worker running they'll sit in the `jobs` table. (Bank-statement
> imports are not — they run inline in the request.)

| Command | Action |
| --- | --- |
| `composer run dev` | Server + queue + logs + Vite together (recommended) |
| `php artisan serve` | PHP dev server only |
| `npm run dev` | Vite dev server with hot reload |
| `npm run build` | Build front-end assets to `public/build/` |
| `composer run test` | Clear config → Pint check → `npm test` → full Pest suite (what CI runs) |
| `php artisan test --compact` | Run the PHP test suite |
| `npm test` | JS unit tests on Node's built-in runner (`tests/js/`: amount-expression parser, date picker, edit-lock, escape-back) |
| `vendor/bin/pint --dirty` | Auto-format changed PHP files |

## Develop with Docker

PHP, Composer, Node, MySQL, poppler, the queue worker, Vite, and Mailpit all
run in containers. Docker is the only host dependency.

```bash
cp .env.example .env          # optional — the app container copies it if missing
docker compose up --build     # first boot runs composer + npm + migrate
```

Then:

| URL | What |
| --- | --- |
| <http://localhost:8000> | App |
| <http://localhost:5173> | Vite HMR |
| <http://localhost:8025> | Mailpit (queued mail lands here, not `storage/logs`) |
| `127.0.0.1:3306` | MySQL (root, empty password — matches `phpunit.xml`) |

This is **not** the self-host stack. `docker/docker-compose.yml` is the GHCR
production image (no bind mount, `config:cache`). Use that only when you are
running LineLedger as a server; use the root `docker-compose.yml` when you are
changing the code.

Optional demo data (refuses to run in production):

```bash
docker compose exec app php artisan migrate --seed
docker compose exec app php artisan db:seed --class=DemoCompanySeeder
```

| Command | Action |
| --- | --- |
| `docker compose exec app sh docker/pest.sh` | Pest against MySQL `lineledger_test` |
| `docker compose exec app sh docker/pest.sh --sqlite` | CI-exact SQLite suite |
| `docker compose exec app vendor/bin/pint --dirty` | Format changed PHP |
| `docker compose exec app vendor/bin/phpstan analyse --memory-limit=1G` | Larastan |
| `docker compose exec app npm test` | JS unit tests |

On Linux, export `DEV_UID=$(id -u) DEV_GID=$(id -g)` so `vendor/` and
`node_modules/` are not root-owned. Docker Desktop for Mac/Windows is fine at
the default `1000:1000`.

If you switch between this loop and host-native `composer run dev`, rebuild
JS deps (`rm -rf node_modules && docker compose up`) — macOS binaries are not
valid inside the Linux container.

If host port 3306 is already taken, stop that mysqld or change the published
port in `docker-compose.yml`.

### Bank-statement PDF import (poppler)

The Docker development image already includes `pdftotext`. On a host-native
loop, importing a bank statement as **PDF** needs [poppler](https://poppler.freedesktop.org/)'s
`pdftotext` for text extraction:

- macOS: `brew install poppler`
- Debian/Ubuntu: `sudo apt-get install -y poppler-utils`

CSV, Excel and OFX/QFX/QBO imports need nothing extra. The importer reads a PDF in
two tiers: first `pdftotext` (a pure-PHP `smalot/pdfparser` fallback is bundled, but
it can't read secured/encrypted PDFs), then — when text extraction comes up empty
*and* the optional AI layer is on — it sends the PDF to the Anthropic API, whose
model reads secured and scanned PDFs natively. Enable the AI fallback with
`BANK_IMPORT_AI_ENABLED=true` and an `ANTHROPIC_API_KEY` (see the
[Environment](#environment) table); each organization then opts in with **Use AI to
read bank statements** on its edit page. With neither `pdftotext` nor AI available, PDF
import asks the user for a CSV/OFX export instead.

## Project structure

A standard Laravel layout; the accounting-specific logic lives in a few places:

- **`resources/views/pages/`** — the UI. Every page is a Livewire 4 **Volt
  single-file component** (`⚡name.blade.php`, 310+ of them) registered with
  `Route::livewire()`. Forms, lists, detail pages, and reports all live here.
  (`app/Livewire/` holds only support classes, not the pages: the
  `BindCurrentCompanyHook`, `Logout`, and the shared form concerns — the edit-lock
  contract every form page honours (`#[GuardsEditLock]`, `HoldsEditLock`,
  `ShowsEditLock`, `GuardsEditLockedForm`), `InteractsWithOpeningBalances`,
  `ManagesPayeeCombo`, `ManagesLineContacts`, and the statement-line concerns.)
- **`resources/js/`** — the front-end behaviour modules `app.js` imports:
  `escape-back.js`, `date-picker.js`, `edit-lock.js` (lease heartbeat + release),
  `amount-expression.js` (the in-cell calculator parser), `account-combo.js`,
  `resizable-columns.js`, `chart-money.js`, `charts.js`, and `passkeys.js`. All but the
  last two have a suite under `tests/js/`.
- **`app/Actions/`** — shared write paths invoked by both Livewire and the API
  (`SaveInvoice`, `SaveBill`, `FulfillSalesOrder`, …). The API controllers and
  the UI call the *same* action so behavior never diverges.
- **`app/Services/`** — the domain engines: `Posting/` (journal-entry posting),
  `Accounting/`, `OpeningBalances/` (the one-opening-entry synchronizer),
  `EditLocks/` (`EditLockManager`, compare-and-set leases), `Reporting/`,
  `Reconciliation/`, `Inventory/`, `Currency/`, `Tax/`, `Payroll/` (CRA deduction
  engine), `Migration/` (QuickBooks import), `Banking/`, `Inbox/`, `Insights/`,
  `Classification/`, `Recurring/`, `Reminders/`, `Printing/`, `Pdf/`, `Proof/`,
  `Backup/`, `Restore/`, `Stripe/`, `Security/`, `Sso/`, `Webhooks/`, `Audit/`, and more.
- **`app/Mcp/`** — both MCP servers: `BusinessQaServer` (read-only reporting tools)
  and `BusinessActionsServer` (the opt-in propose→confirm write tools).
- **`app/Models/`** — Eloquent models. The GL core is `JournalEntry` /
  `JournalLine` (posting state is denormalized onto lines for fast balance sums);
  documents (`Invoice`, `Bill`, `Cheque`, …) own their lines and post through the
  services.
- **`app/Enums/`** — typed domain vocabulary (`AccountType`, `InvoiceStatus`,
  `CompanyRole`, `Section`, `ApiAbility`, `Country`, …).
- **`routes/`** — `web.php` (tenant-scoped UI under `{company}`, plus a handful of
  deliberately unscoped routes such as the organization switcher and `/health/fx`),
  `api.php` (`/api/v1`), `ai.php` (MCP servers), `admin.php` (the site-admin portal,
  which is deliberately *not* tenant-scoped), `docs.php` (the in-app docs),
  `settings.php`, `console.php` (the scheduler).
- **`database/migrations/`** — schema (370+ migrations); `database/seeders/`
  has `DemoCompanySeeder`, which builds two sample organizations: a for-profit demo and
  **Demo Community Society**, a registered charity for the non-profit / fundraising docs,
  and `UkDemoCompanySeeder`, which builds a UK and an Isle of Man organization.
- **`lang/fr.json`** — the French catalog. English strings are the keys (`__()`), so
  there is no `en.json`; `tests/Feature/I18n/TranslationCatalogTest.php` flags missing
  and unused keys.
- **`tests/`** — Pest feature + unit tests, plus `tests/js/` for the JS modules. CI
  runs the PHP suite against SQLite.

## Environment

`.env.example` ships sensible local defaults (MySQL, database queue/cache,
`MAIL_MAILER=log`). The marketing/auth flows work out of the box; the keys below
unlock specific subsystems. Set the same keys in production via Forge → Site →
**Environment**.

| Key | Purpose | Local | Production |
| --- | --- | --- | --- |
| `APP_NAME` | App name shown in UI & emails | `LineLedger` | `LineLedger` |
| `APP_URL` | Absolute base URL (links, passkey RP ID, Stripe redirects). Every link in an email is built on it, and its host is the one the app answers on: outside local development, a request for any other host gets **400 Bad Request** unless it's in `TRUSTED_HOSTS` | `http://localhost:8000` | `https://books.lineledger.ca` |
| `TRUSTED_HOSTS` | Other host names this installation answers on, comma-separated (a second domain, App Platform's `.ondigitalocean.app` address once a custom domain is primary). Subdomains of `APP_URL` aren't included. The project's sibling sites in `APP_URL_CA` / `_US` / `_GB` are separate installations, so they don't belong here | empty | empty, or your extra host names |
| `TRUSTED_PROXIES` | The load balancers or reverse proxies whose `X-Forwarded-For` / `-Proto` / `-Port` headers count, as comma-separated IPs or CIDR ranges, or `*` where the app can only be reached through the platform's balancer. From anyone else those headers are ignored and the connecting peer is the client, so nobody can pick the IP the sign-in throttle and the security log see. `X-Forwarded-Host` is never honoured, so a proxy must pass the `Host` header through. **Behind a balancer, CDN or proxy, set it**, or every visitor looks like the proxy and HTTPS goes undetected | empty | empty when nginx serves the site itself; the balancer's address, [Cloudflare's ranges](https://www.cloudflare.com/ips/) behind its proxy, `*` on App Platform |
| `APP_KEY` | Encryption key. Don't change it on a running installation: what it encrypted stops being readable. Among other things, every webhook endpoint's signing secret can no longer be decrypted, so its deliveries fail ("The request could not be sent.") until someone rotates the secret under Settings → Webhooks and gives the receiver the new one; and for the next 24 hours an API retry that replays a stored create-or-rotate response for a webhook endpoint (`Idempotency-Key`) answers `500`, since that stored response is encrypted too | `php artisan key:generate` | generated once, kept secret |
| `APP_LOCALE` | Language (`en` / `fr`) of signed-out pages, and of documents when neither the customer nor the organization has one. Each user, organization and customer can choose their own in the app | `en` | `en` |
| `APP_REGION` | Country this deployment serves (`CA` / `US` / `GB`). Picks which marketing site the footer's legal links point at. Leave **unset in production** to derive it from the request host (`.ca` → CA, `.uk` → GB, anything else → US); set it explicitly on host-agnostic environments like local dev | `CA` (`.env.example` ships it blank) | unset (derived from host) |
| `APP_URL_CA` / `APP_URL_US` / `APP_URL_GB` | Sibling deployments, for an operator who runs one per country. The guest country-switcher banner offers a visitor the other ones, and **renders only on these hosts** — so an instance whose host isn't listed never shows it, whatever `APP_REGION` says. When Cloudflare's `CF-IPCountry` header names a sibling's country, the banner lists that sibling first and shows even to a visitor who came from the marketing site. On these hosts the signed-out pages also show the site's country under the logo, with links to the other countries' sites, because accounts don't carry over between them. An empty URL leaves that country out of both | empty | your sibling app hosts |
| `COMPANY_COUNTRIES` | The countries a new organization can be created in: `CA`, `US`, `GB`, comma-separated. Empty allows all three. For an operator running one site per country: the setup wizard and the organizations page offer only these countries, a restore refuses a backup of an organization from anywhere else, and both point to the sibling site in `APP_URL_CA` / `_US` / `_GB` that hosts the country. Organizations already on the installation are unaffected. An unsupported code is an error that names it | empty | empty, or the countries this site hosts |
| `MARKETING_URL_CA` / `MARKETING_URL_US` / `MARKETING_URL_GB` | Marketing sites hosting the legal documents linked from the footer, chosen by region. A region left empty links to the US site | `https://lineledger.ca` / `https://lineledger.com` / empty | your marketing sites |
| `BRAND_LOGO` / `BRAND_LOGO_DARK` | The mark on the sign-in, registration and onboarding screens, and in the sidebar until an organization uploads its own. Any path the browser can fetch: a file under `public/`, a `/storage/…` path (which survives a deploy), or an absolute URL. The dark variant is optional — unset, the one logo serves both themes. The name beside it is `APP_NAME` | `/logo/line-ledger-logo.png` / unset | your logo |
| `BRAND_FOOTER_OWNER` | Who operates this deployment — the name in the footer's copyright line | `Local Foundry Inc.` | your company |
| `BRAND_SHOW_PROJECT_LINKS` | The upstream links beside it (version → release notes, licence, source, legal). `false` keeps the copyright line and a plain version number. **Read `config/brand.php` first**: the source link is how this app offers its source to the people using it, which AGPL-3.0 §13 requires of a modified version run as a network service | `true` | `true` |
| `DB_CONNECTION` / `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | MySQL connection | `mysql` @ `127.0.0.1:3306`, db `lineledger` | the DB + user you create in Forge → **Database** |
| `QUEUE_CONNECTION` | Queue driver (backups, restores, recurring, mail) | `database` | `database` or `redis` |
| `DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER` | Seconds before a reserved job is handed to another worker (default 90). Must exceed the worker's `--timeout` **and** the longest job — exports/restores run up to 1800 s, the QuickBooks GL replay up to 3600 s. Both shipped workers run `--timeout=120`, so set it on either path — Docker: [Optional services](#optional-services); Forge: [step 6](#one-time-setup) of the deploy guide | default | `3700` |
| `SESSION_DRIVER` / `CACHE_STORE` | Session + cache backing | `database` | `database` or `redis` |
| `MAIL_MAILER` + `MAIL_*` | Outgoing mail (invitations, statements, portal links, **email verification** — a new account can't create its organization until it verifies, unless `REQUIRE_EMAIL_VERIFICATION=false`) | `log` (writes to log, sends nothing) | `smtp`/`resend`/`postmark` + verified sender |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | From identity on all mail | `hello@example.com` | an address on your verified sender domain |
| `MAIL_NO_REPLY_ADDRESS` | From address for mail sent in an organization's name (invoices, statements, reminders, report emails, portal links), which carry the organization's name and Reply-To. Empty sends them from `MAIL_FROM_ADDRESS`, which an SMTP login can always use. Set it only when your provider verifies the whole domain (Resend, SES); ignored while settings are saved at **/admin/mail** | empty | `no-reply@books.example.com` with Resend |
| `RESEND_API_KEY` | API key when `MAIL_MAILER=resend` (the one bundled API mailer) | — | your Resend key |
| `RESEND_PER_SECOND` | Most emails sent through Resend in one second, shared by every worker; sends wait for a slot. Resend allows 10 a second per account, so leave room for anything else on the same account. `0` turns the limit off | `5` | `5` |
| `SECURITY_ALERT_EMAIL` / `LEDGER_INTEGRITY_ALERT_EMAIL` / `OPS_ALERT_EMAIL` | The three ops alert addresses: `security:monitor` (hourly anomaly scan), `integrity:check` + `audit:verify` (nightly ledger proof), and `OPS_ALERT_EMAIL` for the plumbing alarms — `ops:monitor-failed-jobs` (hourly `failed_jobs` digest) and any scheduled task that crashes. Each falls back to `EXCHANGE_RATE_HEALTH_ALERT_EMAIL`, then to a project default — **set them, or the alerts go to the upstream project's inbox** | — | your ops address(es) |
| `OPS_FAILED_JOBS_WINDOW_MINUTES` | Look-back window for the hourly failed-jobs digest | `60` | `60` |
| `EXCHANGE_RATE_HEALTH_ALERT_EMAIL` / `EXCHANGE_RATE_HEALTH_MAX_AGE_HOURS` | Where `rates:health` alerts when FX rates go stale, and how old a rate may be before that counts (26 h covers a missed 06:00 fetch). The address is also the fallback for every alert row above | — | your ops address / `26` |
| `NIGHTWATCH_ENABLED` / `NIGHTWATCH_TOKEN` | Laravel Nightwatch application monitoring (errors, queries, queue). Off unless enabled | `false` | `true` + your token |
| `HEAVY_QUEUE` | A queue of its own for long jobs (backups, restores, QuickBooks ledger replays, bank statement imports), so they never hold up mail and scheduled work. Set it only once a second worker runs that queue (`php artisan queue:work --queue=heavy --timeout=3600`), or those jobs never start. Empty keeps them on the default queue | empty | `heavy` where unrelated organizations share the server |
| `WEBHOOKS_QUEUE` | A queue of its own for outbound webhooks. A receiver that never answers takes the whole `WEBHOOKS_TIMEOUT` (10 s), so a worker that takes this queue last (`php artisan queue:work --queue=default,webhooks`) lets mail, backups and scheduled work go first: they wait for at most the one webhook being sent. Set it only once the worker takes it, or webhooks are never sent (`webhooks:dispatch` then says so in the log). Empty sends them on the default queue, at most `WEBHOOKS_MAX_QUEUED` (3) per organization and `WEBHOOKS_MAX_QUEUED_SHARED` (6) for the whole server at a time. The Docker and App Platform setups set it and take it | empty | `webhooks`, with the worker in [step 6](#deploy-laravel-forge--digitalocean) |
| `RESTORES_PER_HOUR` / `BACKUPS_PER_DAY` | How many backups one person may upload to restore in an hour, and how many backups one organization may make in a day. One of each runs at a time | `10` / `20` | defaults |
| `RESTORE_MAX_UNPACKED_MB` / `RESTORE_MAX_ENTRIES` | How large a backup may be once unpacked (or 20 times the uploaded file, whichever is more), and how many files it may hold | `2048` / `200000` | defaults |
| `ATTACHMENT_DISK` / `LOGO_DISK` / `BACKUP_DISK` | Which disk holds each kind of uploaded file. See [Object storage](#object-storage) | `local` / `public` / `local` | `s3` / `s3_public` / `s3` (so uploads and backups survive deploys) |
| `ATTACHMENT_QUOTA_MB` | The most attachment storage each organization may use, in MB: receipts, bills, statements, documents and other uploaded files. An upload that won't fit is refused with the organization's usage, which the Documents page also shows. Backups and logos don't count. `0` is no limit | `0` | `0`, or the limit you offer |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_DEFAULT_REGION` | S3 credentials + region (only when a disk above is set to S3) | region `ca-central-1` | your IAM key; keep the region in the country you serve |
| `AWS_BUCKET` / `AWS_PUBLIC_BUCKET` / `AWS_PUBLIC_URL` | Private bucket (attachments + backups) and public-read bucket (logos) with its base URL | — | your two buckets |
| `AWS_URL` | Optional base URL override for the **private** disk (CDN or custom domain) | — | — |
| `LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK` | Scratch space for in-progress uploads. Deliberately stays **local** even when the disks above are on S3 | `local` | `local` |
| `AWS_ENDPOINT` / `AWS_USE_PATH_STYLE_ENDPOINT` | Point at an S3-compatible store instead of AWS (MinIO, Cloudflare R2, Backblaze B2) | — | endpoint URL + `true` |
| `PASSKEYS_USER_HANDLE_SECRET` | Secret used to derive passkey user handles. Falls back to `APP_KEY` only when the line is **absent** — a present-but-empty value is used as-is, so leave it commented out rather than blank | any random string | a stable, secret random string (**don't rotate** — invalidates existing passkeys) |
| `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY` | Cloudflare Turnstile bot challenge on register, login and forgot-password. **Off until both keys are set**; `TURNSTILE_ENABLED=false` is a hard kill switch. Registration fails closed when Cloudflare is unreachable; login and password reset fail open. `PUBLIC_TURNSTILE_SITE_KEY` is accepted as an alias for the site key. See `config/turnstile.php` | — | a key pair minted per hostname in the Cloudflare dashboard |
| `TWO_FACTOR_REQUIRED_FOR` | Features that need two-factor authentication, comma-separated: `customer_email` (every email to a customer or employee), `ai` (receipt OCR, AI categorization, AI bank import, AI daily insights), `invitations`, `api` (creating API keys, connecting an assistant over MCP) and `stripe_connect`. A listed feature runs only once the organization's owner, and whoever is using it, has two-factor authentication on. Until then the person is told to turn it on under Settings → Security, AI falls back to the built-in path, and scheduled customer email waits | empty (none) | empty, or e.g. `customer_email,api,stripe_connect` on a server shared by unrelated customers |
| `WEBHOOKS_ENABLED` | Outbound webhooks for the whole installation. `false` turns them off: no request of any kind goes out (retries, test events and deliveries already on the queue included), no event is recorded, Settings → Webhooks and its menu entry are gone, and `/api/v1/webhook-endpoints` answers `404`. Endpoints and their settings are kept. On Docker, `docker compose up -d` puts it into effect. Elsewhere rebuild the config cache (`php artisan config:cache`), reload PHP-FPM if its OPcache doesn't recheck files, and **restart the queue worker** (`php artisan queue:restart`): a worker reads its settings when it starts, and goes on sending until then | `true` | `true`; `false` to stop webhooks, see [Optional subsystems](#optional-subsystems) |
| `WEBHOOKS_ALLOW_PRIVATE_ADDRESSES` / `WEBHOOKS_ALLOW_HTTP` | Where a webhook may be sent. An organization's webhook endpoints are addresses its members type, so by default LineLedger calls only `https://` addresses on the public internet: anything that is or resolves to a loopback, private (`10/8`, `172.16/12`, `192.168/16`, `fc00::/7`), carrier-grade NAT (`100.64/10`), link-local, multicast or reserved address, to a cloud metadata service, or to one of this server's own addresses, is refused when it is saved and again each time it is called; the connection is held to the address that was checked, and redirects are never followed. `WEBHOOKS_ALLOW_PRIVATE_ADDRESSES=true` lets loopback, private, carrier-grade NAT and the server's own addresses through, for a self-hosted install whose receivers are on its own private network. It never opens link-local, multicast or reserved addresses, nor the metadata services, wherever their addresses sit: `169.254.169.254` and `169.254.170.2`, Alibaba's `100.100.100.200`, Azure's `168.63.129.16`, Oracle's `192.0.0.192`, and the IPv6 ones `fd00:ec2::254` and `fd00:ec2::23` (AWS), `fd20:ce::254` (Google), `fd00:c1::a9fe:a9fe` (Oracle) and `fd00:42::42` (Scaleway). Webhooks are sent directly: `HTTPS_PROXY` and `ALL_PROXY` are ignored, because a proxy would look the name up itself, past these checks, so the server must be able to reach receivers without one. `WEBHOOKS_ALLOW_HTTP=true` also accepts `http://`, for local development. This installation's own host (`APP_URL`, `TRUSTED_HOSTS`) is never accepted | unset (`false`); both `true` to try a receiver on `localhost` | unset on a server reachable from the internet; `WEBHOOKS_ALLOW_PRIVATE_ADDRESSES=true` only on a private network you trust |
| `RESTORE_USER_MATCHING` | Who the users in a restored backup are matched to by email. `instance`: the person restoring and the people who already share an organization with them, by verified address, so their work stays theirs and they become members of the copy. Everyone else's work is attributed to the person restoring, whether or not they have an account here. A restore from the command line (`backup:import`) or by a site admin matches any verified user on the server. `restorer`: only the person restoring, however the restore is started. It is set for the whole server: an organization can't change it. A change takes effect at the next deploy; on Docker, `docker compose up -d`; elsewhere after `php artisan config:cache` and `php artisan queue:restart`, since restores run on the queue | `instance` | `instance`; `restorer` if nobody should join a copy without an invitation |
| `REQUIRE_EMAIL_VERIFICATION` | Whether a new account must confirm its email address before it can create or join an organization. `false` lets everyone straight in: registration sends no verification email, and changing an address doesn't lock anyone out. Use it while a self-hosted server has no working mail; the [Docker](#self-hosting-with-docker) template, the Droplet and App Platform ship with it. An address still only counts as verified once its owner follows a link sent to it, or a site admin marks it, and what trusts an address keeps asking for that: an invitation needs its emailed link, a restore matches only verified accounts, and only members' verified addresses are exempt from the `customer_email` two-factor hold. A password reset on an account whose address was never verified signs out its other sessions and revokes its OAuth tokens and passkeys, since someone else may have registered it first; while this is `false` the reset also marks the address verified | `true` | `true` when strangers can reach the sign-up page; `false` on a private server until mail works |
| `REGISTER_RATE_LIMIT` / `REGISTER_RATE_DECAY` | Per-IP throttle on account creation (attempts / decay minutes). Fortify ships `POST /register` unthrottled; this is enforced in `CreateNewUser` and skipped for the very first user so a fresh install can always be bootstrapped | `5` / `10` | `5` / `10` |
| `STRIPE_KEY` / `STRIPE_SECRET` | Stripe API keys (publishable + secret) for Connect | test keys from <https://dashboard.stripe.com/test/apikeys> | live keys |
| `STRIPE_CLIENT_ID` | Stripe **Connect** client ID (per-organization payouts for the portal) | test Connect client ID | live Connect client ID |
| `STRIPE_WEBHOOK_SECRET` | Signing secret for the **Connect** webhook (`/stripe/webhook`) | from `stripe listen` | from the live webhook endpoint |
| `EXCHANGE_RATE_DRIVER` | Multi-currency rate source. `null`, `none` or an empty value turns fetching off: people type rates by hand, rates already fetched stay in use, and `rates:health` and `/health/fx` report healthy | `frankfurter` (free, no key) | `frankfurter` |
| `FRANKFURTER_BASE_URL` | Override the Frankfurter API base | default | default |
| `BANK_IMPORT_AI_ENABLED` + `ANTHROPIC_API_KEY` | Optional AI fallback for bank-statement PDFs that `pdftotext` can't read (secured/scanned). Each organization also has to turn on **Use AI to read bank statements** on its edit page. See [Bank-statement PDF import](#bank-statement-pdf-import-poppler) | `false` | `false` unless you want it |

> Anything left unset just disables its feature — e.g. with no Stripe keys the
> customer portal still works but card payment is unavailable; with
> `MAIL_MAILER=log` mail is written to `storage/logs` instead of sent.
>
> The Business Q&A MCP server's OAuth path also needs Passport signing keys —
> generate them once with `php artisan passport:keys` (see [Deploy](#deploy-laravel-forge--digitalocean)).
> The Docker image does this for you on first boot.
>
> **Mail drivers need their transport package.** `smtp`, `sendmail`, and `log`
> work out of the box. **Resend** also ships ready to use — `resend/resend-php`
> is a bundled dependency; just set `MAIL_MAILER=resend` and `RESEND_API_KEY`.
> The other API mailers must be installed *before* you select them:
> `composer require symfony/postmark-mailer` for Postmark, `aws/aws-sdk-php` for
> SES, or `symfony/mailgun-mailer` for Mailgun. Selecting a mailer whose package
> isn't installed fails the send with `Class "…" not found` (e.g. the queued
> notification throws `Class "Resend" not found`).

### Optional subsystems

These are **off or on safe defaults** out of the box. Each has its own config file if
you need the full set of knobs; the keys below are the ones that turn the feature on.

| Subsystem | Turn it on with | Config |
| --- | --- | --- |
| **Document inbox — email forwarding** | `INBOUND_EMAIL_ENABLED=true` (while it is off the webhook answers 404), `INBOUND_DOMAIN`, `INBOUND_EMAIL_SIGNING_SECRET` (the provider webhook is verified by HMAC, not CSRF) | `config/inbox.php` |
| **Document inbox — OCR** | `INBOX_OCR_ENABLED=true` + `ANTHROPIC_API_KEY`; tune with `INBOX_OCR_MODEL` / `_EFFORT` / `_DRIVER` / `_TIMEOUT` / `INBOX_MAX_KILOBYTES` | `config/inbox.php` |
| **Agentic MCP writes** | `MCP_WRITE_ENABLED=true` **and** the per-organization **AI assistant writes (MCP)** switch on the organization edit page. `MCP_REDIRECT_DOMAINS` allow-lists OAuth redirect hosts | `config/mcp.php` |
| **AI daily insights** | `INSIGHTS_AI_ENABLED=true` + `ANTHROPIC_API_KEY`; `INSIGHTS_AI_MODEL` / `_EFFORT` / `_MAX_CANDIDATES` / `_TIMEOUT` | `config/insights.php` |
| **Bank-import AI fallback** | `BANK_IMPORT_AI_ENABLED=true` + `ANTHROPIC_API_KEY` **and** the per-organization **Use AI to read bank statements** switch on the organization edit page; `BANK_IMPORT_PDF_EXTRACTOR`, `BANK_IMPORT_AI_MODEL` / `_EFFORT` / `_DRIVER` / `_TIMEOUT` / `_SAMPLE_ROWS`, `BANK_IMPORT_MAX_KILOBYTES`, `BANK_IMPORT_DATE_TOLERANCE_DAYS` | `config/banking.php` |
| **Transaction classification** | The history-based suggester is on by default; tune history depth with `CLASSIFICATION_HISTORY_DAYS`, `CLASSIFICATION_MAX_HISTORY_ROWS`, `CLASSIFICATION_DESCRIPTION_HISTORY_LIMIT`. The AI fallback (`CLASSIFICATION_AI_MAX_DESCRIPTIONS` batches it) has no switch of its own — it rides the inbox OCR gate above, so nothing leaves the server unless OCR is on | `config/classification.php` |
| **Per-organization AI switch** | On by default, with no key to set: each organization has **Allow AI features** on its edit page. Turned off, every AI row above does nothing for that organization whatever its own switches say, and both MCP servers (the read-only Business Q&A one and agentic writes) answer it with 403. Its opt-ins, API keys and OAuth connections are kept for when it is turned back on, and the REST API is unaffected | `companies.settings` (`ai.enabled`) |
| **Connect link** (an app gets its API key without anyone copying it) | On by default; `CONNECT_LINK_ENABLED=false` turns it off for the whole installation once the configuration is reloaded: `/connect/authorize` shows a page that says so, a consent page already open can't be approved, and `POST /api/v1/connect/token` answers 404, also for a code handed out earlier. **Keys that apps already received keep working.** They are ordinary API keys, marked **Connected app**, and an organization revokes them under Settings → Security → API keys; the note under this table revokes all of them at once | `config/api.php` |
| **REST API batches** (`POST /api/v1/batch`) | On by default. `API_BATCH_MAX_OPERATIONS` (50) is the most operations one batch may carry, and `API_BATCH_MAX_REQUEST_KB` (512) the most kilobytes of JSON it may be sent as: a larger batch is refused whole with a 422 before anything runs. `API_BATCH_OPERATIONS_PER_MINUTE` (600) is how many batch operations one API key may run a minute, on top of its 60 requests a minute. A batch that needs more than is left is refused whole with a 429. `API_BATCH_TIME_BUDGET_SECONDS` (20) is how long a batch may run before it stops starting operations and answers `503 operation-not-run` for the rest, so that it replies in full before anything cuts it off: keep it well below PHP's `max_execution_time` and any proxy's read timeout, since an operation that has started is always finished. `API_BATCH_RESPONSE_BUDGET_MB` (16) is how many megabytes of answers a batch may collect before it stops the same way, and the largest answer one operation may have in it: a read over that is answered `422 response-too-large`, a write keeps its status and shows only the id. A batch needs about four times this much memory to build its reply, so keep it below a sixth of PHP's `memory_limit`. The defaults fit a `memory_limit` of 256M: the worst case measured, the densest 512 KB of JSON with the largest reply, peaked at 215 MB, so raise either size together with `memory_limit` (an operation that needs more than that on its own needs it in a batch too). None of the five is in `.env.example`; add the one you change | `config/api.php` |
| **Outbound webhooks** | On by default, and idle until an organization adds an endpoint under Settings → Webhooks or `/api/v1/webhook-endpoints`. `WEBHOOKS_ENABLED=false` turns them off for the installation: nothing is sent or recorded, the page and the API answer 404, `webhooks:dispatch` does nothing and says so, and `webhooks:prune` still cleans the log. Restart the queue worker after changing it, either way. Endpoints are kept, and work again once it is back on. What happened while it was off is **not** sent later; a delivery that was already waiting still goes if its retry schedule (about a day from the change it reports) isn't over, and is dropped otherwise. A receiver that keeps a periodic `updated_since` sync, as the API guide tells it to, picks up everything it missed. Deliveries are queued jobs, so they need the queue worker (on a queue of their own with [`WEBHOOKS_QUEUE`](#environment)), and `webhooks:dispatch` on the scheduler for retries. At most `WEBHOOKS_MAX_QUEUED` (3) of one organization's are on the queue at once and the rest follow as those finish, so one organization's backlog never holds up another's, nor other queued work for longer than that many timeouts. While they share the default queue (`WEBHOOKS_QUEUE` empty), at most `WEBHOOKS_MAX_QUEUED_SHARED` (6) of all organizations together are on it, so other work waits for no more than 60 s of them on a single worker; each place that comes free goes to the organization with the fewest there, and the rest wait their turn in the database. That limit doesn't apply to a queue of their own. After `WEBHOOKS_HOLD_AFTER_UNANSWERED` (3) attempts in a row with no answer at all, an endpoint is left alone for 1, then 5, then 15 minutes at a time and tried with one delivery after each, while its others wait without using up an attempt. An endpoint is switched off once it has failed `WEBHOOKS_DISABLE_AFTER_FAILURES` times in a row (20) **and** has been failing for `WEBHOOKS_DISABLE_AFTER_HOURS` (24); both must hold, so a burst of events during a short outage doesn't disable it. Also tunable: `WEBHOOKS_MAX_ENDPOINTS` (endpoints per organization, 10), `WEBHOOKS_RETENTION_DAYS` (how long the delivery log is kept, 30), `WEBHOOKS_MANUAL_SENDS_PER_MINUTE` (test events and re-sends per organization, 6), `WEBHOOKS_TIMEOUT` / `WEBHOOKS_CONNECT_TIMEOUT` (seconds, 10 / 5, the name lookup included; a lookup itself ends when the system's resolver gives up, which `RES_OPTIONS="timeout:2 attempts:2"` in the environment shortens on Linux), and the two address switches in the [Environment](#environment) table. Delivery is retried but not guaranteed: an event waits in memory until the request that caused it ends, so a process killed in between loses it, and receivers are told to keep a periodic `updated_since` sync. Endpoints and their log are left out of organization backups, so a restored copy never calls the original's receivers. `.env.example` has `WEBHOOKS_ENABLED`, `WEBHOOKS_QUEUE`, `WEBHOOKS_MAX_QUEUED_SHARED` and the two address switches; add the others you change | `config/webhooks.php` |
| **Edit locks** (one member edits a record at a time) | On by default; `EDIT_LOCKS_ENABLED=false` switches it off. Tune with `EDIT_LOCKS_TTL_SECONDS` (lease length, 120 — keep it above 60, since hidden tabs renew about once a minute), `EDIT_LOCKS_HEARTBEAT_SECONDS` (30), `EDIT_LOCKS_IDLE_MINUTES` (15) and `EDIT_LOCKS_PRUNE_AFTER_DAYS` (7). None of these are in `.env.example`; add the ones you change | `config/edit_locks.php` |
| **Deleted-organization grace period** | On by default: an organization its owner deletes is hidden at once and permanently erased by `companies:purge-deleted` after `COMPANY_PURGE_AFTER_DAYS` (30). A site admin can restore it until then. Not in `.env.example`; add it if you change it | `config/companies.php` |
| **Single sign-on** (OpenID Connect) | `SSO_ENABLED=true`, then **Site Admin → Single sign-on**; `SSO_ONLY=true` turns passwords off. See [Single sign-on](#single-sign-on-openid-connect) | `config/sso.php` |
| **Update check** (Settings → About) | On by default; `UPDATE_CHECK_ENABLED=false` stops the app asking GitHub for the newest releases. The request carries nothing about the install. `LINELEDGER_CHANNEL` (`stable` or `next`) picks the channel the install is compared with; unset, a release candidate counts as next and a final release as stable | `config/version.php` |
| **In-app support tickets** | On by default; `SUPPORT_ENABLED=false` drops the Support entry from both account menus and 404s `/support`. Tickets already raised are kept and stay readable in the admin portal | `config/support.php` |
| **Bot challenge on auth forms** | `TURNSTILE_SITE_KEY` + `TURNSTILE_SECRET_KEY` (see the [Environment](#environment) table); `TURNSTILE_ENABLED=false` kills it regardless of keys | `config/turnstile.php` |
| **Content-Security-Policy** | Always emitted by `SecurityHeaders`; `CSP_MODE` picks `report-only` (default — observe, don't block), `enforce`, or `off` (the escape hatch for a self-host with customized assets). `CSP_REPORTING` / `CSP_REPORT_SAMPLE` control the `POST /csp-report` violation log in `storage/logs/csp.log` | `config/security.php` |
| **Cheque print alignment** | No env vars. `config/cheque.php` holds the Intuit voucher-stock grid — every field's `[x, y]` baseline, font sizes, the `Ymd` date comb, the payee address block and the voucher columns — plus `offset_x` / `offset_y` to nudge the whole page for a printer. It is a config file, so a change needs `php artisan config:cache` (or a redeploy) to take | `config/cheque.php` |
| **Security-alert thresholds** | `SECURITY_ALERT_WINDOW_MINUTES`, `SECURITY_ALERT_FAILED_LOGIN_THRESHOLD` (counted per IP and, separately, per email address tried), `SECURITY_ALERT_API_KEY_REVOCATION_THRESHOLD` (defaults 60 / 10 / 5) | `config/services.php` |

> **Revoking every connected app's key.** `CONNECT_LINK_ENABLED=false` stops new
> connections and leaves existing keys alone. To revoke the keys of all connected apps on
> the installation as well, in every organization, run this on the server (with Docker, put
> `docker compose exec app` in front):
>
> ```bash
> php artisan tinker --execute='App\Models\CompanyApiKey::query()->whereNotNull("connected_app_host")->whereNull("revoked_at")->get()->each->revoke();'
> ```
>
> Those apps get a `401` from then on, and any webhook endpoints they registered are paused.
> It can't be undone, and it isn't written to the organizations' security logs. A connected
> app's key that somebody has since rotated counts as made by hand and isn't included.

> **AI model and effort.** The AI features default to Claude Sonnet 5.5 (`claude-sonnet-5-5`)
> at effort `low`. A `*_MODEL` override must be a model that supports structured outputs. The
> `*_EFFORT` knobs take `low`, `medium`, `high`, `xhigh` or `max`; set one empty to leave the
> field out, which a model without effort support (such as Claude Haiku 4.5) needs.

> **Filing T4 / T4A slips needs each organization's payroll account.** The CRA XML is
> filed under the payroll (RP) account, payroll contact and dental benefits code (T4
> box 45) set in **Settings → Payroll**, and the download is refused until they are
> set. The CRA's 2027 T619 has no transmitter number, so `CRA_TRANSMITTER_NUMBER` and
> `CRA_TRANSMITTER_TYPE` are no longer read; `CRA_TRANSMITTER_LANGUAGE` (`E` or `F`)
> only overrides the organization's language.
>
> **Filing RL-1 slips needs your transmitter identity.** The RL-1 XML carries Revenu
> Québec preparer numbers. The defaults are **placeholders** (`NP000000`) that RQ will
> reject — set `RQ_TRANSMITTER_NUMBER`, `RQ_PREPARER_NUMBER`,
> `RQ_AUTHORIZATION_NUMBER`, `RQ_RL1_SLIP_TYPE` before you file. See
> `config/payroll.php`.

### Single sign-on (OpenID Connect)

A self-hosted install can let people log in through your own identity provider:
Microsoft Entra ID, Keycloak, Authentik, or any other that speaks OpenID Connect and
publishes a discovery document. It is **off by default**, and there is one provider per
install.

1. Set `SSO_ENABLED=true` in `.env` and reload the configuration (recreate the
   containers on Docker, redeploy on Forge).
2. Open **Site Admin → Single sign-on** and copy the **Redirect address**
   (`<APP_URL>/auth/sso/callback`), the **Post-logout redirect address** (`<APP_URL>/login`)
   and the **Back-channel logout address** (`<APP_URL>/auth/sso/backchannel-logout`).
3. Register LineLedger with your provider as a confidential web application, with those
   addresses, using the notes below.
4. Enter the provider's name, issuer address, client ID and client secret, **Save**, and
   **Test connection**.
5. Connect your own account under **Settings → Security**. This also proves the client ID
   and secret.

| Provider | Issuer address | Set on the provider |
| --- | --- | --- |
| **Microsoft Entra ID** | `https://login.microsoftonline.com/<tenant ID>/v2.0`. The shared `common` and `organizations` addresses are refused | App registrations → New registration, *this organizational directory only*, platform **Web**. Add the post-logout redirect address as a second redirect URI. Create a client secret under Certificates & secrets and copy its **Value**. Under Token configuration → Add optional claim → **ID**, add `email` and `auth_time`. Entra has no back-channel logout |
| **Keycloak** | `https://<host>/realms/<realm>` | An OpenID Connect client with **Client authentication** on and **Standard flow** enabled. Put the post-logout redirect address under **Valid post logout redirect URIs** and the back-channel one under **Backchannel logout URL**; see *Logging out* for **Backchannel logout session required**. The secret is on its Credentials tab |
| **Authentik** | `https://<host>/application/o/<application slug>/`, with the default *different issuer for each provider* mode | An OAuth2/OpenID provider, client type **Confidential**. Choose a **Signing Key**: without one Authentik signs with the client secret, which LineLedger refuses |

**Who gets in as whom.** Once an account is connected, the provider's own ID for the person
decides, whatever their email address becomes. The first time:

- **An account with the same email address** is connected automatically if the provider says
  the address is verified, the account's own address is verified, and it isn't a site
  admin's. Otherwise the person logs in the usual way and connects it under
  **Settings → Security**. Entra ID never says an address is verified, and Authentik says it
  isn't unless you change its email scope. **Trust email addresses** accepts them anyway.
  Turn it on only where nobody but your administrators can set an address: anyone who can
  could log in as someone else.
- **Nobody with that address** gets a new account with no password, and sees no
  organization's books until they are invited or a request to join is approved. This ignores the *New registrations*
  switch. Turn off **Create accounts** to refuse them instead.

**Joining an organization.** Someone new with no invitation would otherwise be asked to set up
an organization of their own. An owner can let colleagues ask to join theirs instead, under
**Settings → Users and roles → Who may ask to join**, by allowing the domain of the owner's own
verified address. People who log in through the provider with a verified address at exactly that
domain then see the organization's name and can ask; if several match, they choose. A domain
where anyone can get an address, such as `gmail.com` or an internet provider's, can't be
allowed, and one allowed earlier no longer counts. Asking gives no access: someone who may
invite people approves the request and picks the roles. Turn off **Anyone may set up
organizations** on the single sign-on page to let only site admins set up or restore one.
Without a match, people are then told to ask for an invitation.

**If an address is later given to a new person, change the address on the old account** under
**Site Admin → Users** before they log in. Don't disconnect it: an unconnected account is
connected to whoever logs in with its address, so the new person would get the old one's
account. **Disconnect single sign-on** is for when the wrong person was connected, or the same
person was set up again at the provider. It also signs them out everywhere and removes their
passkeys and connected apps.

Changing the issuer address or client ID undoes every connection. People are connected again
by their address or under **Settings → Security**, site admins only the second way.

**Two-factor** in LineLedger still applies after the provider's own, and the site admin
portal still requires it.

**Logging out.** Someone who logged in through the provider and logs out of LineLedger is sent
to the provider to log out there too, then back to the login page; otherwise its button would
log them straight back in. That needs the post-logout redirect address registered with the
provider. Logging out at the provider, or an administrator ending the session there, logs them
out of LineLedger on their next click, if the provider sends a back-channel logout to the
address above. Its server has to be able to reach LineLedger for that. Logins by password or
passkey aren't affected either way.

In Keycloak, **Backchannel logout session required** decides how far that reaches. On (its
default), a logout there ends only the matching LineLedger login, but when an administrator
signs someone out of every session, Keycloak tells LineLedger about just one of them. Off,
any logout there ends all of that person's LineLedger logins, on every device. Turn it off
unless people mind being logged out everywhere at once.

**Only some people.** Under **Allowed groups or roles**, list the groups or roles (one per line,
exactly as the provider sends them) whose people may log in; anyone else is turned away before
an account is created or connected. **Groups claim** says where to find them: `groups` (in
Keycloak, add a *Group Membership* mapper to the client, with *Full group path* off to send
plain names), `realm_access.roles` for Keycloak's realm roles (turn on **Add to userinfo** on
the *realm roles* mapper of the *roles* client scope: Keycloak leaves them out otherwise), or
`roles` for Microsoft Entra ID's app roles. Someone in no group gets no claim at all, and is
refused. Entra's `groups` claim sends group
IDs rather than names, and leaves them out for someone in more than 200 groups, who is then
refused. Leave the list empty to let in everyone the provider signs in. The check is made at
each login, not during one already open, and a LineLedger password still works unless
`SSO_ONLY` is set.

**Where LineLedger asks for a password** (closing the books, deleting an account, some
settings), a person without one confirms with the provider instead. That needs the provider
to say when they last entered their credentials, in an `auth_time` claim. Keycloak does;
Entra ID needs the optional claim above. With a provider that never sends it, people can log
in but not confirm, so they need a LineLedger password or a passkey for those places.

**Single sign-on only.** `SSO_ONLY=true` refuses password and passkey logins, sign-up and
password resets, and ignores earlier "remember me" cookies. It has no effect until a provider
is set up. Connect people **before** you turn it on, every site admin included, because
afterwards they can't log in with a password to connect themselves; the single sign-on page
shows how many accounts aren't connected yet. If the provider goes down, or somebody is
stuck, set it back to `false`. Removing someone at the provider stops their next login, not a session that is
already open, unless the provider sends a back-channel logout: use **Disable account** for
that, which also revokes their API keys.

A provider on `http://` is accepted only while `APP_URL` is `http://` too. When something
goes wrong, the person sees a short message and the reason is in `storage/logs` and under
**Site Admin → Security** (`sso_failed`).

## Scheduled jobs

Twenty tasks run on the scheduler (`routes/console.php`). They need either a
cron entry calling `schedule:run` every minute (Forge does this for you) or a
long-running `schedule:work` process (the Docker `scheduler` container):

| Command | Cadence | Does |
| --- | --- | --- |
| `payroll:accrue-time-off` | daily 01:00 | Accrue time-off balances per each organization's policies |
| `recurring:generate` | daily 02:00 | Generate due recurring invoices/bills/journal entries as **drafts** |
| `depreciation:generate` | daily 02:30 | Draft the period's depreciation entries for due fixed assets |
| `integrity:check` | daily 04:00 | Checks per organization — audit hash chain, double-entry balance, account, customer and vendor balance caches, invoice/bill paid caches, tax on control-account cheque lines, foreign-currency units a void left behind, documents and journal entries left without each other, and credit memo refunds booked in the wrong currency; email ops on failure. Invoices and bills closed against credit that is gone, and stock on hand that isn't worth what its inventory account holds, are only a warning: they don't fail the check or send an email |
| `insights:generate` | daily 05:00 | Compute each organization's daily "Did you know?" dashboard insight (one queued job per organization; idempotent per day) |
| `rates:fetch` | daily 06:00 | Pull the day's FX rates (multi-currency) |
| `reports:send-scheduled` | daily 07:00 | Email memorized reports on their schedules |
| `reminders:send` | daily 07:30 | Email payment reminders for overdue invoices (opted-in customers only) |
| `rates:health` | daily 08:30 | Alert if FX rates are stale (the fetch missed or failed) |
| `deadlines:notify` | hourly | Roll each organization's deadline due dates forward and email due-soon and overdue reminders and digests; each organization runs once a day, from 07:00 in its own timezone |
| `security:monitor` | hourly | Scan the security log for anomalies (failed-login spikes, lockouts, mass API-key revocation, privilege escalation); email ops on any finding |
| `ops:monitor-failed-jobs` | hourly | Digest of queued jobs that landed in `failed_jobs` during the window; logs, emails `OPS_ALERT_EMAIL`, and exits non-zero. The only thing that surfaces a silently failed backup, restore, or mail send |
| `backups:prune-expired` | daily | Delete expired organization backup files, and the uploads that failed or abandoned restores left behind (`RESTORE_UPLOAD_RETENTION_DAYS`). A file the storage refuses to delete is reported and tried again the next day |
| `edit-locks:prune` | daily | Delete released edit-lock rows nobody has held or changed for `EDIT_LOCKS_PRUNE_AFTER_DAYS` (default 7) |
| `idempotency:prune` | daily | Delete expired REST API `Idempotency-Key` claims and the responses stored for retries (kept 24 hours) |
| `webhooks:dispatch` | every minute | Queue the webhook deliveries whose next attempt is due: retries of failed deliveries (after 1, 5 and 15 minutes, 1, 2 and 4 hours, then 8 hours twice), any delivery whose first job never ran, and those waiting for room (at most `WEBHOOKS_MAX_QUEUED` per organization are queued at once, and on a shared queue `WEBHOOKS_MAX_QUEUED_SHARED` for all of them). Retries wait in the database for this command instead of being re-queued with a delay, so they work on every queue driver |
| `webhooks:prune` | daily | Delete webhook deliveries older than `WEBHOOKS_RETENTION_DAYS` (default 30) from the delivery log |
| `sso:prune-sessions` | daily | Forget single sign-on logins whose session has expired (kept an hour past `SESSION_LIFETIME`) |
| `connect:prune` | daily | Delete expired connect codes: the one-time codes an app swaps for an API key after someone approves it on the connect screen (each lasts 10 minutes) |
| `companies:purge-deleted` | daily 03:00 | Permanently erase organizations an owner deleted more than `COMPANY_PURGE_AFTER_DAYS` (default 30) days ago — every row, attachment, backup and logo. Files the storage refuses to delete are named in the output, the log and the security log's entry for the purge; delete those by hand. Organizations a site admin marked as deleted are held, never purged automatically |

The per-organization jobs — `recurring:generate`, `depreciation:generate`,
`insights:generate`, `reports:send-scheduled`, `reminders:send`, `deadlines:notify` — all take an optional
`{company?}` (id or slug) plus `--sync`, so you can run one organization in-process
when you're debugging. `payroll:accrue-time-off` takes `{company?}` and `--date=`.
Since 1.1.0 they skip soft-deleted organizations instead of queuing work that fails.
They, and inbound email, also skip an organization that is read-only (see
`App\Contracts\CompanyAccess`; a self-hosted install never has one), logging it rather
than failing, so the rest of the run goes on.

Every task carries `->onFailure(SchedulerFailureAlert::for(...))`, so a command that
throws or exits non-zero emails `OPS_ALERT_EMAIL` rather than failing silently. Most
tasks are `withoutOverlapping()` and `onOneServer()` — which needs a cache store
shared across servers (Redis, or the `database` store on one shared DB) if you ever run
`schedule:run` on more than one box.

### On-demand operator commands

Not scheduled — run these by hand when you need them:

| Command | Does |
| --- | --- |
| `app:upgrade [--dry-run] [--verify] [--company=]` | **The upgrade command.** Runs pending migrations, then the post-upgrade data steps a release needs (`banking:backfill-line-memos`, `banking:backfill-reconciliation-stamps`, `backup:repair-encrypted-columns`, `currency:backfill-reversal-memos`, `access:sync-roles`, `deletions:purge-soft-deleted`, `accounts:mark-system-roles` and `contacts:recompute-balances`), and with `--verify` finishes with `integrity:check` (without alert emails). `--dry-run` reports what would run; `--company=` scopes the post-migration steps to one organization. The Docker entrypoint runs it on every boot unless `MIGRATE_ON_BOOT=false`, and the Forge deploy script calls it in place of `migrate --force`. See [`UPGRADING.md`](UPGRADING.md). |
| `audit:verify {company?} [--full] [--no-alert]` | Verify the accounting audit-log **hash chain**; checks one organization, or all when omitted. A normal run resumes from the last saved checkpoint — pass `--full` to re-verify from genesis when you suspect tampering; `--no-alert` reports without logging or emailing. (Also runs nightly as part of `integrity:check`.) |
| `integrity:check {company?} [--fix] [--no-alert]` | The nightly reconciliation check, on demand: hash chain, double-entry balance, account, customer and vendor balance caches, invoice/bill paid caches, tax on control-account cheque lines, voids that leave foreign-currency units behind, documents and journal entries left without each other, and credit memo refunds booked in the wrong currency. It also warns, without failing or emailing, about invoices and bills Close settled balance closed against credit that is gone. A difference between the stock on hand and its inventory account is a warning too: older versions could leave one. Count the stock and adjust the quantity if it is wrong, then correct the account with a journal entry for what is left. Voiding or changing a sale from before 1.6.0 later takes back exactly what it posted, so run the check again after that: part of the journal entry may have to be reversed. `--fix` recomputes drifted balance **and** document paid caches in place, marks a voided invoice or bill that shows as open void again, and opens the ones closed against credit that is gone, the newest first (look at them before you run it) (the cheque-tax check is report-only: open the cheque and save it; so is the void check: run `currency:backfill-reversal-memos`; and the refund check: void the refund and record it again); `--no-alert` reports without emailing. |
| `ops:monitor-failed-jobs [--window=] [--no-alert]` | Run the hourly failed-jobs digest by hand over a custom look-back window (minutes). |
| `backup:export [<id or slug>…] [--all] [--output=<dir> [--keep=<n>]] [--verify] [--sync]` | Back up organizations to ZIP bundles. Without `--output`: an in-app backup on the configured backup disk (listed under Settings → Backup & Export for 7 days), queued unless `--sync`. With `--output`: straight into `<dir>/<slug>/<slug>-<UTC time>Z.zip` plus a `.sha256`, for a nightly cron; `--keep` prunes each organization's oldest. `--verify` runs `backup:verify` on each new backup. `--company=<id>` still works. See [Organization backups](#organization-backups). |
| `backup:import <file> --owner=<id or email> [--sync] [--verify] [--dry-run]` | Restore a backup ZIP into a **new** organization owned by the given user (also `backup:restore`; `--user` still works). `--verify` restores synchronously, then compares every restored row with the backup. A backup made by an older version also gets the corrections of the `app:upgrade` data steps it predates, for the new organization only, and the output names any that failed. `--dry-run` inspects the bundle without writing. |
| `backup:verify <zip>… [--quick] [--json]` | Prove a backup restores, completely: checks the ZIP (files, hashes, references, books, audit chain), then restores it in a database transaction that is always rolled back and compares every row. `--quick` skips the trial restore. Non-zero exit on any failure. |
| `storage:check [--skip-probes]` | Audit the storage configuration and **prove** it: round-trips a throwaway object through every configured disk, then fetches it over plain HTTP with no credentials to confirm logos are public and attachments/backups are not. See [Object storage](#object-storage). |
| `security:monitor [--window=] [--no-alert]` | Run the hourly anomaly scan by hand over a custom look-back window. |
| `user:verify <email>` | Mark an account's email address verified, for when the verification link can't arrive (mail not set up or not delivering). Logged in the security log as a console action. Site admins can do the same from `/admin` → Users. See [If the verification email never arrives](#if-the-verification-email-never-arrives). |
| `rates:fetch [--date=]` / `rates:health [--no-alert]` | Fetch FX rates for a specific date, or check freshness without emailing. `GET /health/fx` is the unauthenticated HTTP counterpart for an uptime monitor. |
| `edit-locks:prune` | Delete released edit-lock rows untouched for `EDIT_LOCKS_PRUNE_AFTER_DAYS` (the daily job, on demand). |
| `idempotency:prune` | Delete expired API `Idempotency-Key` claims (the daily job, on demand). |
| `webhooks:dispatch [--limit=]` / `webhooks:prune` | Queue the webhook deliveries that are due now (the every-minute job, on demand; at most `--limit`, default 500), or delete deliveries past `WEBHOOKS_RETENTION_DAYS` (the daily job, on demand). |
| `sso:prune-sessions` | Forget single sign-on logins whose session has expired (the daily job, on demand). |
| `connect:prune` | Delete expired connect codes (the daily job, on demand). |
| `companies:purge-deleted [--dry-run]` | Run the daily purge of owner-deleted organizations whose grace period has ended; `--dry-run` lists the ones that are due without erasing anything. |
| `proof:generate {test?} [--per-year=]` | Rebuild the public `/verification` proofs — all three scenarios, or `test-1` / `test-2` / `test-3`. See [Verification](#verification). |
| `banking:backfill-line-memos {company?} [--dry-run]` | Append each posted document's own memo to its bank journal line, so the bank register reads "Deposit: August rent" instead of a bare "Deposit"; wording only, amounts untouched. Idempotent. `app:upgrade` runs it. |
| `banking:backfill-reconciliation-stamps {company?} [--dry-run]` | Un-clear the service-charge and interest lines a completed reconciliation replaced or left unticked, so the register's cleared balance matches the reconciliation; reconciliations whose ticked lines no longer line up (e.g. after a restore) are skipped and listed. `app:upgrade` runs it. |
| `backup:repair-encrypted-columns {company?} [--dry-run]` | Encrypt, with this server's key, the employee SINs that a restore made before restores encrypted them stored unencrypted, so they read back exactly as they were stored. Values that are already encrypted are never touched; SINs that none of this server's keys decrypt (a database restored under another `APP_KEY`) are counted and reported per organization, not changed, and have to be entered again. Covers every encrypted column a backup carries, which today is only the SIN. Idempotent. `app:upgrade` runs it. |
| `currency:backfill-reversal-memos {company?} [--dry-run]` | Copy each original line's foreign-currency amount and rate onto the void and Reverse reversal lines written without it, so a voided foreign document leaves no foreign units for revaluation to find, then re-open the invoices and bills Close settled balance had closed against a since-voided credit. Home amounts untouched; reversals edited since are skipped and listed. Idempotent. `app:upgrade` runs it. |
| `access:sync-roles {company?} [--dry-run]` | Give every organization its predefined roles, and convert members and invitations that hold no role yet. Nobody's access changes. Idempotent. `app:upgrade` runs it. |
| `deletions:purge-soft-deleted {company?} [--dry-run]` | Finish deletes that releases before 1.5 only hid: delete hidden drafts and unused list records for good, with a record of each, and bring list records still in use back as inactive. A hidden draft that something still links to, or that holds a journal entry or a Stripe payment, is listed and left alone. Idempotent. `app:upgrade` runs it. |
| `accounts:mark-system-roles {company?} [--dry-run]` | Mark the accounts payroll and employee reimbursements post to, so they are found whatever their number and name, and add any that an organization with Payroll or Employees on is missing. Existing numbers, names and amounts are untouched. Where the reimbursements account can't be told for certain nothing is changed, and the output says to rename it back to "Employee Reimbursements Payable" under Accounts. Where pay runs were posted to an unrelated account that has one of payroll's numbers, it is listed and left in use. Idempotent. `app:upgrade` runs it. |
| `contacts:recompute-balances {company?} [--dry-run]` | Bring the customer and vendor balances shown in lists, the contact reports and the MCP tools back to the general ledger, where a manual journal entry, an expense or a change of customer or vendor left them behind before 1.6.0. The ledger itself is untouched. Idempotent. `app:upgrade` runs it. |
| `payroll:verify-slip-templates {year?}` | Verify the official T4 / T4A / RL-1 PDF templates still import, map, and render. Run it alongside the two `payroll:verify-*` commands after a year-end update. |

Two older one-off data backfills also ship for upgrading data from before 1.0.0 and
are **not** run by `app:upgrade` in 1.6.0 — run once if/when relevant:
`migration:backfill-contact-links` (backfill `contact_id` onto AR/AP journal lines
so GL-driven statements match aging) and `payroll:backfill-accounts` (create the
system payroll GL accounts on existing Canadian organizations; 1.5.9 ran it, and
`accounts:mark-system-roles` now does the same for organizations with Payroll on).

## Operating & maintenance

The [scheduler](#scheduled-jobs) covers the recurring *automated* work. The tasks
below are the *manual* ones an operator owns on a calendar. Most are rare — but
the payroll one is mandatory every year before the first January pay run.

| Cadence | Task | What to do |
| --- | --- | --- |
| **Every upgrade** | Back up, then `app:upgrade` | Take a backup first (`docker/backup.sh`, or your own DB dump + `storage/` copy), deploy the new release, and let `php artisan app:upgrade` run (the Docker entrypoint and the Forge deploy script both call it). Finish with `php artisan app:upgrade --verify`. Release-specific notes live in [`UPGRADING.md`](UPGRADING.md). |
| **Annually, by Jan 1** | Refresh payroll tax constants | Append the new effective-date tables to `FederalConstants.php` + `ProvincialConstants.php` from CRA's new T4127 (details below). Payroll is **blocked** for any date/province not loaded. |
| **Mid-year, if CRA issues a Jul 1 T4127** | Add the mid-year payroll table | Same as above, keyed `YYYY-07-01`. |
| **Each filing season** | Verify CRA / RQ e-file schemas | Before filing T4 / T4A / RL-1 / ROE, confirm the generated XML still matches CRA's (and, for RL-1, Revenu Québec's) current schema for the year — the generators are shipped marked "validate against the current schema before submission." PD7A is a remittance worksheet, not an e-file, and has no XML to check. |
| **When a jurisdiction changes a rate** | Update sales-tax codes | Edit the affected organization's codes in **Settings → Lists → Tax codes**, and update `app/Support/Defaults/CanadianDefaults.php` so *new* organizations seed the new rate. |
| **Every deploy** | Regenerate verification proofs | Run `php artisan proof:generate` so `/verification` reflects the current code. Neither the Forge deploy script below nor the Docker entrypoint runs it — add it to your deploy script, or `docker compose exec app php artisan proof:generate` after an upgrade. |
| **After a restore** | Prove the books | `php artisan app:upgrade --verify` (or `integrity:check` directly, `--fix` to heal drifted caches) and `audit:verify --full`, so a restored dump is known-good before anyone posts to it. |
| **Periodically** | Dependency & security updates | `composer update` / `npm update`, run the suite, redeploy; keep PHP and MySQL patched. The `security` CI workflow runs `composer audit` + `npm audit`, secret scanning and SAST weekly and on every PR, so advisories surface without you polling. |
| **Periodically** | Confirm backups + worker health | Check organization backups complete and land on `BACKUP_DISK` (`php artisan storage:check` proves the disks), and that the queue worker + `schedule:run` are alive. The queue runs backups, restores, recurring-document generation, depreciation drafting, daily insights, scheduled report emails, payment reminders, deadline emails, document-inbox processing (incl. OCR), the QuickBooks full-history replay, webhook deliveries, and all outgoing mail; the scheduler drives the [twenty tasks](#scheduled-jobs). `ops:monitor-failed-jobs` emails `OPS_ALERT_EMAIL` within the hour when anything lands in `failed_jobs`, so the manual check is mostly confirming that alert path works. |

### Payroll tax rates (the important one)

Canadian payroll math is driven by two data files, each keyed by the table's
**effective date**:

- `app/Support/Payroll/Constants/FederalConstants.php` — CPP / CPP2 / EI rates and
  maximums, plus the federal income-tax brackets and basic personal amount.
- `app/Support/Payroll/Constants/ProvincialConstants.php` — per-province brackets,
  basic personal amount, surtax, and health premium. **Quebec** runs a parallel
  system: its block carries a nested `quebec` bag (QPP / QPP2 / EI-QC / QPIP +
  federal abatement) and its provincial tax comes from Revenu Québec's TP-1015.G.

CRA publishes a new **T4127 "Payroll Deductions Formulas"** every January (and
occasionally a July revision); Quebec's pieces come from the T4127 plus Revenu
Québec. As shipped, the **2025**, **2026** and **2027** tables are loaded (the January
and July editions of 2025 and 2026, and the January 2027 edition — five
effective-date periods in all), so each new year (once the next edition is published)
you must:

1. Get the new T4127 edition from CRA, and Revenu Québec's TP-1015.G-V, TP-1015.F-V
   and TP-1015.TI-V for Quebec.
2. **Append** one entry keyed by its effective date (e.g. `'2028-01-01' => [...]`)
   to the federal file and to every province you support. Do **not** edit prior
   years — old pay runs must still recompute identically. From 2027, each bracket
   also carries the published constant (`[up_to_cents, rate, k_cents]`, from T4127
   Table 8.1 and Revenu Québec's rate table), so withholding matches CRA's and Revenu
   Québec's formulas to the cent.
3. Run the verification commands (below) and spot-check a pay run against CRA's
   [Payroll Deductions Online Calculator](https://www.canada.ca/en/revenue-agency/services/e-services/digital-services-businesses/payroll-deductions-online-calculator.html).

Three artisan commands guard the payroll data — run them whenever you load a new
table (and ideally in CI / on deploy):

```bash
php artisan payroll:verify-constants       # re-derives CPP/CPP2/EI + QPP/QPP2/EI-QC/QPIP
                                           # maxima from rate × ceiling; must match published maxima;
                                           # each published bracket constant within $1 of the derived one
php artisan payroll:verify-calculations    # runs the engine against its CRA PDOC reference
                                           # matrix; must match to the cent (exits non-zero on any miss)
php artisan payroll:verify-slip-templates  # official T4 / T4A / RL-1 PDF templates still import,
                                           # map, and render for the year
```

`payroll:verify-constants` catches data-entry slips across every loaded period;
`payroll:verify-calculations` is the payroll analog of `proof:generate` — cases with
no reference value yet are flagged "awaiting" (run them through CRA PDOC and fill
them into `PayrollVerificationDataset`).

`PayrollConstantsRepository` **refuses** to compute for a date or province with no
loaded table — the pay-run UI blocks payroll rather than withhold wrong amounts —
so a missing update fails loudly instead of quietly producing bad numbers. A table
covers pay dates until the next one and never past December 31 of its own year, so
from January 1 every pay run is refused until that year's tables are appended.

## Testing

```bash
php artisan test --compact                 # the PHP suite
php artisan test --compact --filter=Invoice # one feature/filter
npm test                                   # the JS suite (tests/js/, Node's built-in runner)
composer run test                          # config:clear + Pint check + npm test + full suite (CI parity)
```

CI runs against **SQLite**, local dev against **MySQL** — date columns must store
date-only strings (cast `date:Y-m-d` + `->toDateString()`) or SQLite comparisons
break where MySQL silently coerces. Every change should come with a test. Note that
`composer run test` fails on a failing JS test too, so `npm install` first.

Four workflows run in CI: `tests` (the PHP suite on SQLite plus `npm test`), `linter`
(**Pint** and **PHPStan / Larastan**), `security` (weekly and per PR: `composer audit`,
`npm audit`, full-history secret scanning, Semgrep SAST, dependency review), and
`docker` (the image build). PHPStan is baselined (`phpstan-baseline.neon`), so the gate
fails only on *new* findings; run it locally with
`vendor/bin/phpstan analyse --memory-limit=1G`.

## Verification

Beyond the unit/feature suite, a public, unauthenticated page at **`/verification`**
proves the accounting engine is correct on real data. Three end-to-end scenarios
are built deterministically through the *real* posting pipeline, validated, and
published with downloadable evidence:

- **Test 1 — 3-Year Closing Trial Balance.** ~500 posted transactions per fiscal
  year (2023–2025); at each Dec 31 the trial balance balances, ties to the balance
  sheet and income statement, and the immutable audit chain verifies.
- **Test 2 — Imported Trial Balance.** A new organization brought live with an imported
  opening trial balance; the resulting reports tie back to every imported figure.
- **Test 3 — QuickBooks Journal Import.** A mocked QuickBooks Desktop *Journal*
  export for 2023–2025 replayed through the full-history importer; every account
  ties back to the source totals and all transactions post.

Each test publishes a `manifest.json` (totals, pass/fail, SHA-256 hashes) and a ZIP
of the source transactions plus generated reports — trial balance, balance sheet,
income statement, AR/AP aging, open invoices/bills, and general ledger as PDF and
CSV — so anyone can re-derive the numbers.

```bash
php artisan proof:generate                       # build, validate, write artifacts to storage/app/proof
php artisan proof:generate test-2                # one scenario; --per-year= sizes Test 1 (default 500)
php artisan test --compact tests/Feature/Proof   # the same scenarios, run as the CI gate
```

`proof:generate` builds each scenario inside a database transaction that is always
rolled back (artifacts are flushed to storage first), so it leaves no organization
behind. The one `ScenarioBuilder` backs both the command and the Pest tests, so the
published page and the test suite can never drift. Run it on deploy to keep the
page current — nothing runs it for you (see [Operating & maintenance](#operating--maintenance)).

## Self-hosting with Docker

The easiest way to run LineLedger yourself. One prebuilt image
(`ghcr.io/lineledger/lineledger`) runs the web app, the queue worker, and the
scheduler as three containers alongside MySQL 8.4 (see [MySQL version](#mysql-version)
before you change it) — Docker and Docker Compose are the only requirements. Release tags are built for **linux/amd64 and linux/arm64**;
the `edge` build from `main` is amd64-only.

### Quick start

No clone needed — fetch the compose bundle for the release, configure, and start:

```bash
mkdir lineledger && cd lineledger
base=https://raw.githubusercontent.com/lineledger/lineledger/v1.6.3/docker
curl -fsSLO "$base/docker-compose.yml"
curl -fsSL  "$base/.env.example" -o .env
curl -fsSLO "$base/backup.sh"
curl -fsSLO "$base/restore.sh"
chmod +x backup.sh restore.sh

# Edit .env: set DB_PASSWORD, DB_ROOT_PASSWORD, APP_URL (the address you will browse
# to, e.g. http://192.168.1.50:8080), and your mail settings, and add
# DB_QUEUE_RETRY_AFTER=3700 (the worker runs --timeout=120; see Optional services).
# Then generate the encryption key and paste it into .env as APP_KEY=... before the
# first `up`: the app container won't start without it.
docker compose run --rm --no-deps app php artisan key:generate --show

docker compose up -d
```

Fetch from the tag you are deploying (`v1.6.3` above), not `main` — the compose
file, entrypoint and scripts on `main` may already describe the next release.

**Set up mail before anyone else registers.** Invitations, password resets and alerts
all go by email, and while `MAIL_HOST` is blank mail is only written to the log. The
`.env` template sets `REQUIRE_EMAIL_VERIFICATION=false`, so nobody has to confirm their
address in the meantime; set it to `true` once mail works if strangers can reach the
sign-up page (see [Environment](#environment)). Turn on two-factor authentication (the `/admin`
area requires it) and enter an SMTP server in `/admin` → Email, or point `MAIL_*` at a
real mailer. For a trial run, start Mailpit
(`docker compose --profile mail up -d`, then `MAIL_HOST=mailpit`, `MAIL_PORT=1025`;
its inbox is at `127.0.0.1:8025`, loopback only, because it shows password-reset
links with no login). If someone's link never arrives, see
[If the verification email never arrives](#if-the-verification-email-never-arrives).

Open <http://localhost:8080> and register. **The first registered user becomes the
site admin** (the cross-tenant `/admin` portal, behind 2FA + a password re-check)
and creates the first organization; registration stays open to anyone who can
reach the host until you close it in `/admin` → Feature toggles. On boot the app
container runs `php artisan app:upgrade` (migrations plus the release's post-upgrade
steps), `storage:link`, and generates the Passport OAuth keys; the queue and
scheduler containers wait until the app is healthy before starting.

To build the image locally instead of pulling from GHCR:
`git clone`, `cd lineledger/docker`, then `docker compose build && docker compose up -d`.

**Back up your `.env`** — `APP_KEY` encrypts sessions and secrets, and
`PASSKEYS_USER_HANDLE_SECRET` anchors every registered passkey. Losing either
is unrecoverable. The `.env` template documents both, plus the three alert-email
addresses (`SECURITY_ALERT_EMAIL`, `LEDGER_INTEGRITY_ALERT_EMAIL`, `OPS_ALERT_EMAIL`)
you should point at your own inbox. `backup.sh` copies `.env` alongside
every backup for exactly this reason.

### If the app container won't start

`docker compose up -d` reports every boot failure the same way, as
`dependency failed to start: container lineledger-app-1 is unhealthy`, and the queue
and scheduler then never start. That message is Compose's, not the reason. The app
container's entrypoint stopped and Docker is restarting it, often before the health
check has run even once. The reason is in the container's log:

```bash
docker compose logs app
```

- **`ERROR: APP_KEY is not set.`** The key was never pasted into `.env`. This fails
  about two seconds after MySQL turns healthy. Run
  `docker compose run --rm --no-deps app php artisan key:generate --show`, add the
  output to `.env` as `APP_KEY=base64:…`, back the `.env` up, then
  `docker compose up -d` again.
- **`Database not reachable yet: … Access denied`**, then `database never became ready`
  two minutes later. `DB_PASSWORD` changed after the first boot. MySQL sets its
  passwords only when it creates the `dbdata` volume, so put the original back. On a
  fresh install with nothing in it yet, `docker compose down -v` deletes the volumes,
  data included, and the next `up` starts over from the current `.env`.
- **A migration or `app:upgrade` error.** Open an issue with the log attached.

Once it is up, if a browser on another machine gets **400 Bad Request**, it is using a
host that `APP_URL` doesn't name. The template's `http://localhost:8080` serves only
`localhost`. Set `APP_URL` to the address people use, such as
`http://192.168.1.50:8080`, or list extra hosts in `TRUSTED_HOSTS`, then run
`docker compose up -d`.

### If the verification email never arrives

This only happens while `REQUIRE_EMAIL_VERIFICATION` is on. The Docker `.env`
template turns it off, so on a new install nobody waits for a link. An `.env` without
the line keeps it on, which is how every install set up before the setting existed
behaves. With it on, a new account can't create its organization until it confirms
its email address, so when the link doesn't come, that person is stuck on "verify
your email". Only the first account (the site admin) skips this, and only while no
mail server is set. If the link was sent before mail worked, or mail isn't delivering,
let the account in from the server, then reload the page:

```bash
docker compose exec app php artisan user:verify person@example.com
```

The security log records it. A site admin can do the same for other accounts from
`/admin` → Users → Mark email verified.

That gets the person in but doesn't fix mail, and invitations, password resets and
alerts need it too. A site admin can send a test from `/admin` → Email, which shows
the mailer's error. It is usually a wrong `MAIL_HOST`, user name or password, or a
network that blocks outgoing mail ports such as 587.

**A forgotten password** has the same problem, because the reset link comes by
email. Without working mail, set a new password from the server. Type it inside
tinker so it stays out of your shell history:

```bash
docker compose exec app php artisan tinker
> $u = App\Models\User::where('email', 'person@example.com')->first(); $u->password = 'the new password'; $u->save();
```

The app hashes it when it saves. This skips the password-strength rules, so choose a
strong one, and the account's two-factor authentication still applies.

### If the verification link gives a 403

The email arrives, but its link opens a **403** page saying the signature is invalid.
Behind a reverse proxy, this almost always means LineLedger doesn't trust the proxy. It
then sees plain HTTP, while the link was signed for the `https://` address in `APP_URL`.
File uploads fail for the same reason. Set `TRUSTED_PROXIES`, and have the proxy send
`X-Forwarded-Proto` and the original `Host`:
[HTTPS / reverse proxy](#https--reverse-proxy) has a complete example. The same link
works once that is fixed, unless it is more than an hour old; then request a new one.

### Upgrading

Release notes and anything a specific version needs are in
[`UPGRADING.md`](UPGRADING.md); the routine is always the same:

```bash
./backup.sh                                # 1. DB dump + storage volume + .env into ./backups
# 2. in .env, pin the release:  LINELEDGER_VERSION=1.6.3
docker compose pull && docker compose up -d   # 3. new image; app:upgrade runs on boot
docker compose exec app php artisan app:upgrade --verify   # 4. confirm, and prove the books
```

The app container's entrypoint runs `php artisan app:upgrade` on every boot —
pending migrations, then the post-upgrade data steps the releases ship (since 1.1.0,
the two `banking:backfill-*` commands; 1.2.0 through 1.3.1 add none; 1.4.0 adds
`backup:repair-encrypted-columns` and `currency:backfill-reversal-memos`; 1.4.1 through 1.4.6 add none; 1.5.0 adds `access:sync-roles` and `deletions:purge-soft-deleted`; 1.5.1 adds none; 1.5.2 adds none; 1.5.3 adds none; 1.5.4 adds none; 1.5.5 adds none; 1.5.6 adds none; 1.5.7 adds none; 1.5.8 adds none; 1.5.9 adds `payroll:backfill-accounts`, which 1.6.0 replaces with `accounts:mark-system-roles`; 1.5.10 adds none; 1.6.0 also adds `contacts:recompute-balances`; 1.6.1 through 1.6.3 add none) — and the workers wait for it to become
healthy. Set `MIGRATE_ON_BOOT=false` in `.env` if you would rather the container
boot on the old schema and run `docker compose exec app php artisan app:upgrade`
yourself once the backup is confirmed. Step 4 is idempotent: with nothing left to
migrate it just runs `integrity:check` and exits non-zero if the ledger doesn't
reconcile, which is the moment to reach for `restore.sh`.

Image tags: `1.6.3` (exact release), `1.6` (moves with patch releases on the 1.6
line — the pin most self-hosters want), `latest` (newest final release, never
`main`), `next` (newest release of any kind, release candidates included; see
[Release channels](#release-channels)), and `edge` (`main`, amd64-only, if you want
to live dangerously). Release tags are multi-arch, so a Raspberry Pi or Graviton host
pulls the arm64 image with the same tag. Scale workers with
`docker compose up -d --scale queue=2`; don't scale the `app` service — it's the one
that runs `app:upgrade`.

### Release channels

LineLedger ships on two channels. **Stable** gets final releases (`1.6.3`), and
is what every install follows unless you choose otherwise. **Next** gets release
candidates as well (`1.7.0-rc.1`, then `-rc.2` …): the next minor release, tested
on both databases but not yet run by many installs. Each final release reaches
both channels, so a next install moves onto `1.7.0` when it ships.

| | Stable (default) | Next |
| --- | --- | --- |
| Docker (`LINELEDGER_VERSION`) | an exact release, `1.6`, or `latest` | `next`, or an exact candidate such as `1.7.0-rc.1` |
| DigitalOcean Droplet | `lineledger channel stable` | `lineledger channel next`, then `lineledger upgrade` |
| DigitalOcean App Platform | `./deploy.sh` (image tag `latest`) | `./deploy.sh --tag next`, or the image tag in the app's settings |
| Forge / bare metal | check out a `vX.Y.Z` tag, or deploy `main` | check out a `vX.Y.Z-rc.N` tag, or deploy the `next` branch |

Release candidates never reach stable: `latest` and `1.7` don't move for them,
and GitHub marks them pre-releases, so `lineledger upgrade` and the Droplet
installer skip them on stable. Run next only on an install you can restore. Back
up before each candidate, and read its section in [`UPGRADING.md`](UPGRADING.md):
it says what to do coming from the stable release before it, and whether you can
go back without restoring a backup. Leaving next is `lineledger channel stable`
(or a stable pin): the install stays where it is until stable catches up, and
`lineledger upgrade` never moves it backwards unless you name the release.

### MySQL version

The stack runs **MySQL 8.4**, the long-term-support line LineLedger is developed and
tested on, and `docker compose pull` brings its patch releases. Stay on it unless you
have a reason to move. **MySQL 9.7**, the newer long-term-support line, also works:
set `MYSQL_VERSION=9.7` in `.env` and both the `mysql` and `backup` containers use
it. Releases up to 1.5.3 ignore the setting and always run 8.4.

**Moving to 9.7 is one-way.** MySQL 9.7 upgrades the database files the first time it
starts, and MySQL 8.4 refuses to start on them afterwards ("Cannot downgrade … Downgrade
is only permitted between patch releases"). The only way back to 8.4 is restoring the
backup from step 1, which loses everything entered since. So once you have moved, never
set `MYSQL_VERSION` back to 8.4, and don't roll LineLedger back to 1.5.3 or earlier,
whose compose files run 8.4. On a Droplet, `lineledger upgrade` refuses such a release
rather than break the database.

```bash
./backup.sh                                # 1. your only way back to 8.4: copy it off the server
docker compose exec mysql sh -c \
  'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SELECT user, host, plugin FROM mysql.user"'   # 2.
# 3. in .env:  MYSQL_VERSION=9.7
docker compose pull mysql && docker compose up -d   # 4. 9.7 upgrades the files as it starts
docker compose logs mysql                  #    wait for "ready for connections"
docker compose exec app php artisan app:upgrade --verify   # 5. prove the books
```

- **Step 2 is the password check.** MySQL 9 removed the `mysql_native_password`
  sign-in method, so an account that still uses it can't connect after the move. Every
  account the stack creates (`lineledger`, `root` and MySQL's own) uses
  `caching_sha2_password`. If a row says `mysql_native_password`, it is an account
  you added (a reporting tool, a backup user): switch it before step 3 with
  `ALTER USER 'name'@'host' IDENTIFIED WITH caching_sha2_password BY 'its password';`.
  MySQL 8.4 already turns that method off unless it was turned back on, so such an
  account most likely can't sign in today either.
- **Write `9.7`, not `lts` or `latest`.** Those tags move to the next major version on
  an ordinary `docker compose pull`: the same one-way step, taken without a backup.
- **Already changed the `image:` line in `docker-compose.yml` by hand?** Put the same
  version in `.env` as `MYSQL_VERSION` before you fetch a new compose file or run
  `lineledger upgrade`. The new file reads the setting and would otherwise start 8.4,
  which can't open your data. On a Droplet already running a release after 1.5.3,
  `lineledger upgrade` copies a hand-edited version into `.env` for you; the upgrade
  from 1.5.3 itself runs 1.5.3's command, which doesn't, so set it yourself first.
- **On a Droplet**, run the steps from `/opt/lineledger` (`lineledger backup` is step 1).
  **On Forge or your own server**, upgrading MySQL is the server's job, and the same
  two rules apply: check for `mysql_native_password` accounts first, and expect no way
  back to 8.4 except a restore.

### Backups

Two named volumes hold all your data, and **`docker compose down -v` deletes both**:

- **`dbdata`** — the MySQL data directory.
- **`storage`** — attachments, logos (on the default `public` disk), in-app backup
  archives, proof artifacts, the installed slip templates, and the Passport OAuth
  keys.

Plus `.env`, which holds `APP_KEY` — a dump restored under a different key is
unreadable.

`backup.sh` captures all three in one run — a `mysqldump` with triggers (executed
*inside* the mysql container, so no password ever touches the host shell), a tarball
of the `storage` volume, and a copy of `.env` — as timestamped files in `./backups`
(or `BACKUP_DIR`), and prints the matching restore command:

```bash
./backup.sh                                  # or: BACKUP_DIR=/mnt/backups ./backup.sh
./restore.sh backups/lineledger-db-<ts>.sql.gz backups/lineledger-storage-<ts>.tar.gz
```

`restore.sh` stops the app containers, drops and reloads the database as root (the
audit-log immutability triggers carry a root definer, so the app user can't recreate
them), replaces the storage volume when given the tarball, brings the stack back up
and runs `app:upgrade --verify`. Copy the saved `lineledger-env-<ts>` back over `.env`
first if `.env` has changed since the backup.

For unattended nightly database dumps enable the `backup` profile:

```bash
docker compose --profile backup up -d
```

A sidecar writes `lineledger-db-<ts>.sql.gz` into `BACKUP_DIR` (default `./backups`
— a **host** directory, so `down -v` can't take it) every `BACKUP_INTERVAL_SECONDS`
(default 86400) and prunes dumps older than `BACKUP_KEEP_DAYS` (default 14). It dumps
the database only; run `backup.sh` for the storage volume, and copy `./backups`
off-host either way.

If you'd rather dump by hand, read the password inside the container — Compose
never exports `.env` into your shell, so a bare `-p"$DB_ROOT_PASSWORD"` on the host
expands to nothing:

```bash
docker compose exec -T mysql sh -c \
    'mysqldump --single-transaction --triggers --routines --events \
        -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' > lineledger.sql
```

`--triggers` matters: the audit-log immutability triggers must survive a restore, and
restoring them needs a privileged (root) MySQL user.

The in-app backup feature (Settings → **Backup & Export**) writes per-organization
archives to `storage/app/private/backups` inside the `storage` volume — copy those
off-host too.

#### Organization backups

The database dump above restores the whole instance. To keep each organization
as its own portable ZIP, one you can restore into a new organization here or on
another LineLedger install, run `backup:export` nightly:

```bash
# crontab -e on the host (a Forge server: add it as a Scheduled Job)
0 2 * * * cd /path/to/lineledger && php artisan backup:export --all --output=/var/backups/lineledger --keep=14 --verify

# Docker: run it inside the app container, from the directory holding docker-compose.yml.
# The output lands in the storage volume; copy it off-host with the rest.
0 2 * * * cd /path/to/compose-dir && docker compose exec -T app php artisan backup:export --all --output=/app/storage/app/private/nightly --keep=14 --verify
```

Each organization gets `<output>/<slug>/<slug>-<UTC time>Z.zip` and a
`<same>.zip.sha256` beside it, so `sha256sum -c` confirms a copy. Both files are
written atomically and are readable by their owner only. `--keep=14` deletes
all but each organization's 14 newest backups, and only after a backup that
succeeded (and verified, with `--verify`).

**Protect that directory.** A backup holds the organization's whole ledger, and
its employees' SINs in plain text.

**`--verify`** proves each new backup restores completely. It first checks the
ZIP itself:

- every table file is present, with its recorded hash and row count;
- every attachment file is inside;
- every reference resolves;
- the books balance;
- the audit chain is intact.

Then it restores the backup into a new organization **inside a database
transaction that is always rolled back**. It compares every restored row with
the backup, column by column, and checks the copy's account totals, ledger
integrity and files. Nothing is left behind: no organization, user or file.
The transaction holds its locks until it ends, so run verification off-peak
(2 a.m. above). To check a backup later, or one copied off-host:

```bash
php artisan backup:verify /var/backups/lineledger/acme/acme-20261120-020000Z.zip   # --quick: the ZIP only, no database writes
```

Every command exits non-zero when a backup or its verification fails, so cron
mail (or your scheduler's failure alert) tells you. To restore, into a **new**
organization owned by you, with every row then compared with the backup:

```bash
php artisan backup:restore /var/backups/lineledger/acme/acme-20261120-020000Z.zip --owner=you@example.com --verify
```

If the original organization is on the same install, the copy starts with its
recurring documents, recurring journal entries, automatic payment reminders and
scheduled report emails paused, so customers don't hear from both. Turn each one
on from its own page when the copy takes over. On an install without the original
they stay as they were and run from the copy at once. The command and the restore
page say which of the two happened. The original counts as present when the new
owner is a member of it, or when the backup was made by 1.6 or later on this same
install (under the same `APP_KEY`, or one in `APP_PREVIOUS_KEYS`).

A restore onto another install matches people by email. Only an account whose
address is verified counts, so a stranger can't register a colleague's address
and join the copy. A restore in the app also matches only people who already
share an organization with whoever restores; one from the command line or by a
site admin matches any verified account (see `RESTORE_USER_MATCHING` under
[Environment](#environment)). Everyone else's work is attributed to whoever
restores, and their personal settings are left out.

### HTTPS / reverse proxy

Three ways to serve it, from most to least common:

1. **Behind your reverse proxy** (Traefik, nginx, Caddy, …): terminate TLS at
   the proxy and set `TRUSTED_PROXIES` in `.env` to the address it connects
   from. A proxy on the same Docker host arrives from a Docker network, which
   `172.16.0.0/12` covers; publish the app on loopback only
   (`HTTP_PORT=127.0.0.1:8080`) so nothing else reaches that port. The proxy
   must send `X-Forwarded-Proto` and pass the original `Host` header through
   (nginx: `proxy_set_header Host $host;`, Apache: `ProxyPreserveHost On`);
   `X-Forwarded-Host` is ignored. Without the proxy trusted, the app can't tell
   the request was HTTPS: signed links (email verification, file uploads) fail
   and every visitor shows up with the proxy's IP.
2. **Direct exposure with automatic HTTPS**: set `SERVER_NAME=books.example.com`
   in `.env` and uncomment the 80/443 ports on the `app` service — FrankenPHP's
   built-in Caddy obtains and renews certificates automatically (persisted in
   the `caddy_data` volume).
3. **Plain HTTP on a LAN**: the default. Fine for a homelab; passkeys require
   HTTPS (or localhost).

In every case `APP_URL` must match the URL users actually visit, scheme
included. The app answers only on its host (any other gets 400 Bad Request),
so list any other names it's reached by in `TRUSTED_HOSTS`. Leave
`TRUSTED_PROXIES` empty in cases 2 and 3: with the app reached directly, a
forwarding header from a client is just client input.

#### Example: a proxy on the same server

`books.example.com` is served by Apache or nginx on the Docker host, which holds the
certificate and forwards to LineLedger on port 8080. In `.env`:

```env
APP_URL=https://books.example.com
HTTP_PORT=127.0.0.1:8080
TRUSTED_PROXIES=172.16.0.0/12
```

`TRUSTED_PROXIES` is the address the *container* sees the proxy connect from. With
the proxy on the Docker host, that is the Docker network's gateway, not the server's
public IP and not your visitors' addresses. To see your network's range:

```bash
docker network inspect lineledger_default --format '{{(index .IPAM.Config 0).Subnet}}'
```

`172.16.0.0/12` covers anything from `172.16.x.x` to `172.31.x.x`. If yours is outside
that, such as `192.168.16.0/20`, set `TRUSTED_PROXIES` to the range the command prints.

**Apache**, inside the `<VirtualHost>` for port 443. It needs the `proxy`, `proxy_http`
and `headers` modules. A control panel such as DirectAdmin has its own page for custom
virtual host configuration; put it there, so the panel doesn't overwrite it.

```apache
ProxyPreserveHost On
RequestHeader set X-Forwarded-Proto "https"
ProxyPass / http://127.0.0.1:8080/
ProxyPassReverse / http://127.0.0.1:8080/
```

Apache adds `X-Forwarded-For` itself. If your certificate renews through a file Apache
serves from `/.well-known/acme-challenge/`, put
`ProxyPass /.well-known/acme-challenge/ !` above the `ProxyPass /` line, so that request
isn't sent to LineLedger.

**nginx**, inside the `server` block that listens on 443:

```nginx
client_max_body_size 120m;

location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto https;
}
```

Without `client_max_body_size`, nginx refuses uploads over 1 MB.

Reload the proxy, then run `docker compose up -d`. `docker compose restart` is not
enough: it keeps the old `.env` values.

### Optional services

Compose profiles bundle common extras:

```bash
docker compose --profile backup up -d  # nightly DB dumps into BACKUP_DIR (see Backups)
docker compose --profile mail up -d    # Mailpit (MAIL_HOST=mailpit, MAIL_PORT=1025; UI at 127.0.0.1:8025)
docker compose --profile redis up -d   # Redis (set CACHE_STORE/QUEUE_CONNECTION/SESSION_DRIVER=redis, REDIS_HOST=redis)
docker compose --profile minio up -d   # MinIO S3 — needs MINIO_ROOT_USER + MINIO_ROOT_PASSWORD (see below)
```

MinIO deliberately has no default credentials: with `MINIO_ROOT_USER` /
`MINIO_ROOT_PASSWORD` unset the container exits immediately. Set both in `.env`, then
point the app at it with `AWS_ENDPOINT=http://minio:9000`,
`AWS_USE_PATH_STYLE_ENDPOINT=true` and the storage roles from the root
`.env.example`. Its API and console bind to `127.0.0.1:9000` / `:9001` — reach them
through your reverse proxy or an SSH tunnel.

**Queue `retry_after`.** The compose bundle's worker runs `queue:work --timeout=120`,
but the queue's `retry_after` defaults to 90 seconds, and Laravel requires the
worker's `--timeout` to stay several seconds *below* it — the same mismatch
[step 6](#one-time-setup) of the Forge guide explains. Worse, a backup export or
restore (up to 1800 s) or the QuickBooks GL replay (up to 3600 s) is handed back to
the queue at 90 s while the worker is still running it. Add `DB_QUEUE_RETRY_AFTER=3700`
to `.env` (the template does not include it) and `docker compose up -d` to restart the
worker; if you moved the queue to the `redis` profile, set `REDIS_QUEUE_RETRY_AFTER=3700`
instead.

### Health & verification

The app exposes `/up` for health checks (the container healthcheck uses it).
After first boot, and after every upgrade:

```bash
docker compose exec app php artisan storage:check          # every disk role round-trips
docker compose exec app php artisan app:upgrade --verify   # nothing pending, then integrity:check
docker compose exec app php artisan proof:generate         # optional: refresh /verification
```

## Deploy on a DigitalOcean Droplet (one click)

The simplest way to run LineLedger for one business: a single Droplet running
the [Docker stack](#self-hosting-with-docker), MySQL included, set up for you.
There is nothing to configure before the first visit.

1. **Create the Droplet.** From the DigitalOcean Marketplace, choose
   **LineLedger** → **Create LineLedger Droplet**. Until the Marketplace listing
   is live, create an **Ubuntu 24.04** Droplet and, under **Advanced options →
   Add initialization scripts**, paste:

   ```bash
   #!/bin/bash
   curl -fsSL https://raw.githubusercontent.com/lineledger/lineledger/v1.6.3/docker/digitalocean/droplet/install.sh | bash
   ```

   Pick a size with at least 2 GB of memory, and turn on **Backups** while
   you are there.
2. **Open `http://<droplet-ip>`** a few minutes after it boots and register.
   The first account becomes the site admin and can sign in straight away;
   email isn't needed yet.
3. **Set up email** in **Admin → Email**: any SMTP service (Postmark, Mailgun,
   Amazon SES, your email host). The site admin area needs two-factor
   authentication, so turn it on first in **Settings → Security**. Until then, invitations, password resets and
   reminders aren't sent, so keep registration closed (**Admin → Feature
   toggles**) until it works. Nobody has to confirm their email address on a
   Droplet; once mail works you can require it with
   `lineledger config REQUIRE_EMAIL_VERIFICATION true`.
4. **Use your own domain** for HTTPS: point an `A` record at the Droplet's IP,
   then over SSH run `lineledger domain books.example.com`. The certificate
   is issued and renewed automatically. Until you do this, traffic isn't
   encrypted, and passkeys (which need HTTPS) aren't available. LineLedger
   answers only on that address (the IP until then); to reach it by another
   name as well, run `lineledger config TRUSTED_HOSTS other.example.com`.

Everything lives in `/opt/lineledger` (the compose bundle, its `.env` holding
`APP_KEY`, and `backups/`). Over SSH:

| Command | What it does |
| --- | --- |
| `lineledger status` | Version, address, and the containers |
| `lineledger domain books.example.com` | Serve LineLedger on your domain with HTTPS |
| `lineledger upgrade [1.2.3]` | Back up, then move to the newest release on the channel (or a given one) |
| `lineledger channel [stable\|next]` | Show or pick the [release channel](#release-channels); `next` adds release candidates |
| `lineledger backup` | Database, files and `.env` into `/opt/lineledger/backups` |
| `lineledger logs [service]` | Follow the logs (default: `app`) |
| `lineledger config KEY VALUE` | Set an `.env` value (e.g. `APP_REGION US`) and restart |
| `lineledger artisan ...` | Run `php artisan` inside the app |

**Backups.** DigitalOcean's Droplet backups copy the whole disk. Also copy
`lineledger backup`'s output off the Droplet now and then: a backup on the
same machine is not a backup of the machine. **Alerts** for security, ledger
integrity and failed jobs go to the site admins' addresses once email works.
Security updates for Ubuntu install automatically.

## Deploy on DigitalOcean App Platform

For a managed setup instead of a server you look after: no OS to patch, and
the database and files live in DigitalOcean's managed services. One script sets
up everything inside your DigitalOcean account: a managed MySQL
cluster, two Spaces buckets, and the app itself (web, queue worker, scheduler,
and a migrate job that runs before each release goes live). It generates
`APP_KEY` and the other secrets for you and stores them encrypted in the app.
The only questions are your mail settings. You need [`doctl`](https://docs.digitalocean.com/reference/doctl/how-to/install/),
`jq`, `openssl` and `curl`.

```bash
brew install doctl jq        # or your platform's package manager
doctl auth init              # paste a DigitalOcean API token with write access

base=https://raw.githubusercontent.com/lineledger/lineledger/v1.6.3/docker/digitalocean
curl -fsSLO "$base/deploy.sh"
curl -fsSLO "$base/app.yaml"
chmod +x deploy.sh
./deploy.sh                  # most of the wait is the database starting up
```

It prints the app's URL and its `APP_KEY` when it finishes. Keep the key somewhere
safe: App Platform holds a copy, but restoring a database dump anywhere else needs
it. Register at the URL — **the first account becomes the site admin** — then
close registration in `/admin` → Feature toggles if the install is just for you.
New accounts don't have to confirm their email address (`REQUIRE_EMAIL_VERIFICATION`
is `false`); set it to `true` under the app's Settings → App-Level Environment Variables to
require it.

`./deploy.sh --help` lists the options: `--region` (default `tor1`; the app,
database and buckets all go there), `--spaces-region` if Spaces isn't offered in
that region, `--country` (`CA`/`US`/`GB`, for `APP_REGION`), `--name`, and
`--tag` to pin an image release (`--tag next` follows the
[next channel](#release-channels)). Mail settings can come from the environment
(`MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`,
`ALERT_EMAIL`) with `--yes` for a run with no prompts.

**What it creates.** A single-node `db-s-1vcpu-1gb` MySQL cluster; a private
bucket (attachments, backups, uploads waiting for the queue) and a public-read
bucket (logos) with an access key that reaches only those two; and three 1 GB
containers. Resize any of them in the control panel. App Platform has no
persistent disk, so nothing is kept in `storage/`: files live in Spaces, logs go
to the platform (`doctl apps logs <app-id> web`), and the OAuth signing keys are
env vars rather than files. Add your own domain under the app's Settings →
Domains; `APP_URL` follows it on the next deploy, and from then on the
`.ondigitalocean.app` address answers 400 Bad Request unless you add it to
`TRUSTED_HOSTS`. The spec sets `TRUSTED_PROXIES=*`: App Platform's load
balancer is the only way to reach the containers, and it is what tells the
app the visitor's IP and that the request was HTTPS.

**Upgrading.** Back up first (each organization's Settings → Backup & Export,
or a database backup in the control panel), then run `./deploy.sh` again. With the app already
there it only starts a new deployment: App Platform pulls the image tag again,
runs `php artisan app:upgrade` as the pre-deploy job, and switches traffic only
if that succeeds. Check the release's notes in [`UPGRADING.md`](UPGRADING.md) for
anything else; a release that changes `app.yaml` says so there.

**If a deploy fails**, the deploy logs name the step:
`doctl apps logs <app-id> migrate --type deploy` for the migrate job, and
`doctl apps logs <app-id> web --type run` for the web container. Fix the cause
and run `./deploy.sh` again; it redeploys and keeps your secrets.

## Deploy (Laravel Forge / DigitalOcean)

A standard Laravel deploy: PHP-FPM + Nginx, a **queue worker daemon**, the
**scheduler cron**, and (recommended) **S3** for files so backups and uploads
survive deploys — see [Object storage](#object-storage) below.

### One-time setup

**1. Create the server (Forge → Servers → Create Server).**
DigitalOcean, any size, **PHP 8.5** (Composer pins `^8.5` and requires `ext-intl`), **MySQL 8**, Redis optional.

> **System packages.** For **PDF** bank-statement import, install poppler on the
> server: `sudo apt-get install -y poppler-utils` (provides `pdftotext`). It is a
> should-have, not a must-have: without it the importer falls back to the bundled
> pure-PHP `smalot/pdfparser`, which reads ordinary statement PDFs but not
> encrypted ones; an encrypted or scanned PDF then goes to the AI layer when enabled
> (`BANK_IMPORT_AI_ENABLED=true` + `ANTHROPIC_API_KEY`, and the organization's own
> switch), and otherwise the user is
> asked for a CSV/OFX export. CSV, Excel and OFX/QFX/QBO imports need no extra
> packages. (The Docker image ships `poppler-utils`.)

**2. Create the site (Forge → Server → Sites → New Site).**
Root domain `books.lineledger.ca`, project type **General PHP / Laravel**, web
directory `/public`. Connect this repo (`main` branch, or a release branch if you
prefer to upgrade by tag — see [Subsequent deploys](#subsequent-deploys)).

**3. Provision the database (Forge → Server → Database).**
Create a database and user; copy the generated password into `DB_PASSWORD`.

**4. Fill in the environment (Forge → Site → Environment).**
Paste `.env.example`, then set every production value from the
[Environment](#environment) table — at minimum `APP_KEY` (generate one),
`APP_URL`, the `DB_*` block, a real `MAIL_*` mailer (email verification is
enforced unless you add `REQUIRE_EMAIL_VERIFICATION=false`, so mail must send before
the first user can create an organization),
`PASSKEYS_USER_HANDLE_SECRET`, the three alert addresses, and `DB_QUEUE_RETRY_AFTER`
(step 6). Add the `STRIPE_*` keys for portal card payments and the `TURNSTILE_*`
keys if the signup form is public. Set `APP_ENV=production` and `APP_DEBUG=false`.
Leave `TRUSTED_PROXIES` empty while the site's own nginx faces the internet. If
the domain is proxied by Cloudflare or sits behind a load balancer, set it to
[Cloudflare's IP ranges](https://www.cloudflare.com/ips/) or the balancer's
address, or every visitor shows up with the proxy's IP. A site that answers on
more than one domain lists the others in `TRUSTED_HOSTS`.

**5. Set the deploy script (Forge → Site → Deployment → Deploy Script).**

```bash
cd $FORGE_SITE_PATH
git pull origin $FORGE_SITE_BRANCH
$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci && npm run build
$FORGE_PHP artisan app:upgrade
$FORGE_PHP artisan storage:link
$FORGE_PHP artisan config:cache
$FORGE_PHP artisan route:cache
$FORGE_PHP artisan view:cache
$FORGE_PHP artisan queue:restart
```

`npm run build` is mandatory — Forge won't build assets for you. `app:upgrade`
replaces `migrate --force`: it runs the pending migrations and then whatever
post-upgrade data steps the release ships, so an upgrade never leaves the schema
ahead of the data. `queue:restart` gracefully cycles the worker daemon (step 6) so
it picks up new code.

**6. Create the queue worker daemon (Forge → Site → Queue, or Server → Daemons).**

```
php artisan queue:work --queue=default,webhooks --tries=3 --timeout=120 --sleep=3
```

Then set `WEBHOOKS_QUEUE=webhooks` in the environment, in that order: the worker takes
that queue only when the default one is empty, so a webhook whose receiver never
answers doesn't hold up mail or backups. Without the setting, webhooks go on the
default queue and the same command still sends them. On an existing server, change the
command first and the environment second, or webhooks wait on a queue nothing reads.

Run it as the `forge` user from the site directory. **Set `DB_QUEUE_RETRY_AFTER`
(or `REDIS_QUEUE_RETRY_AFTER`) in the environment first** — the queue's
`retry_after` defaults to 90 seconds, and Laravel requires the worker's `--timeout`
to stay several seconds *below* it. With the default, `--timeout=120` is backwards,
and worse, a backup export or restore (up to 1800 s) or a QuickBooks GL replay (up to
3600 s) is handed to a second worker at 90 s while the first is still running it.
`DB_QUEUE_RETRY_AFTER=3700` clears the longest job; alternatively drop `--timeout`
below 90 and accept that the long jobs' own timeouts are then the only limit.

This worker processes backups, restores, recurring-document generation, depreciation
drafting, daily insights, scheduled report emails, payment reminders, document-inbox
processing (incl. OCR), the QuickBooks full-history replay, webhook deliveries, and all
outgoing mail. (Bank-statement imports run inline in the request, not on the queue.)

**7. Enable the scheduler (Forge → Site → Scheduler, or Server → Scheduled Jobs).**
Add `php artisan schedule:run` to run **every minute**. This drives the
[scheduled jobs](#scheduled-jobs), including the hourly `ops:monitor-failed-jobs`
digest that tells you when the worker in step 6 dropped something.

**8. Configure Stripe (one webhook).**
In the Stripe dashboard create a webhook endpoint at
`https://books.lineledger.ca/stripe/webhook` (Connect; secret →
`STRIPE_WEBHOOK_SECRET`). Connect onboarding uses `STRIPE_CLIENT_ID`.

**9. Generate Passport keys (one-time, for MCP OAuth).**
The Business Q&A MCP server's one-click OAuth path needs Passport signing keys:

```bash
cd $FORGE_SITE_PATH && php artisan passport:keys
```

Run it **once** — it writes `storage/oauth-*.key`. Don't re-run it on every deploy;
regenerating the keys invalidates existing OAuth tokens. (Skip this if you only use
the API-key MCP connection. The Docker entrypoint does this step for you.)

**10. Issue SSL (Forge → Site → SSL → Let's Encrypt)** for `books.lineledger.ca`.

**11. Click Deploy Now.** Visit the site, register (the first user becomes the site
admin), create an organization, and confirm the queue daemon and scheduler are green
in Forge.

**12. Verify the deploy.** From the site directory:

```bash
php artisan storage:check          # exits non-zero if any disk role is misconfigured
php artisan app:upgrade --verify   # nothing pending, and the ledger reconciles
```

Both exit non-zero on a problem, so once your storage is settled you can append
them to the deploy script as a gate.

### Object storage

By default every uploaded file lives on the server's local filesystem under
`storage/app`. That is fine for a single server whose `storage/` directory is
persistent and backed up. It is **not** fine if deploys swap the release
directory, or if you ever run more than one app server — uploads written by one
release or one box are invisible to the next.

Three env vars decide where each kind of file goes. They're independent, so you
can move some and not others:

| Var | Holds | Local default | S3 value |
| --- | --- | --- | --- |
| `ATTACHMENT_DISK` | Receipts, bills, statements, documents | `local` | `s3` |
| `LOGO_DISK` | Organization logos (browser-visible) | `public` | `s3_public` |
| `BACKUP_DISK` | Organization backup ZIPs, plus uploaded restore bundles and QuickBooks ledgers waiting for the queue worker | `local` | `s3` |

**Two buckets, both in the region you serve** (`ca-central-1` for Canada,
`eu-west-2` for the United Kingdom — the default if `AWS_DEFAULT_REGION` is unset
is `us-east-1` on most AWS accounts; set it explicitly per twin):

1. **Private** (`AWS_BUCKET`) — attachments and backups. Leave **Block Public
   Access fully on**. Nothing here is ever served directly; the app streams
   attachments through an authorization-checked route and hands out 5-minute
   presigned links for backup downloads.
2. **Public-read** (`AWS_PUBLIC_BUCKET`) — logos only, because browsers load them
   by URL from the customer portal and the app chrome. Set `AWS_PUBLIC_URL` to
   the bucket's public base URL (or your CDN in front of it).

Grant the public bucket's read access with a **bucket policy, not an ACL** —
buckets created since April 2023 default to *Bucket owner enforced*, where
writing an object with a public ACL fails outright:

```json
{
  "Version": "2012-10-17",
  "Statement": [{
    "Effect": "Allow",
    "Principal": "*",
    "Action": "s3:GetObject",
    "Resource": "arn:aws:s3:::YOUR-PUBLIC-BUCKET/*"
  }]
}
```

The app's IAM user needs nothing beyond:

```json
{
  "Version": "2012-10-17",
  "Statement": [{
    "Effect": "Allow",
    "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"],
    "Resource": [
      "arn:aws:s3:::YOUR-PRIVATE-BUCKET/*",
      "arn:aws:s3:::YOUR-PUBLIC-BUCKET/*"
    ]
  }, {
    "Effect": "Allow",
    "Action": "s3:ListBucket",
    "Resource": [
      "arn:aws:s3:::YOUR-PRIVATE-BUCKET",
      "arn:aws:s3:::YOUR-PUBLIC-BUCKET"
    ]
  }]
}
```

**Verify it with `php artisan storage:check`.** It reports which disk each role
resolved to, writes/reads/deletes a throwaway object on each one (the only way
to tell a correct IAM policy from one that merely looks correct), and then
fetches that object over plain HTTP with no credentials — confirming the logo
bucket really serves and the private bucket really doesn't. It also checks that
backup downloads can be presigned, that Livewire still stages uploads locally,
that the region matches `APP_REGION`, and that no stored file points at a disk
you've since removed. Exit code is non-zero on any problem, so it works as a
post-deploy gate (step 12). Run it after any change to the vars above;
`--skip-probes` reports the configuration and runs only the supporting checks,
skipping both the round-trip writes and the credential-less HTTP fetch, for a server
whose egress can't reach the bucket.

Notes:

- **Switching is forward-only.** The disk is recorded per file, so anything
  uploaded before the switch keeps being served from where it already is —
  nothing breaks, but the old files are not moved for you. Keep `storage/app`
  around, or copy its contents into the bucket yourself.
- **`storage:link` is still required** either way — it is what serves the `public`
  disk, which is where logos live until `LOGO_DISK` moves them. (Proof artifacts do
  *not* use the symlink: they are written to `storage/app/proof` and streamed by a
  controller.)
- **Uploads still stage locally.** Livewire writes the in-progress upload to
  `storage/app` before the app moves it to its permanent home, and backup ZIPs
  are assembled on local disk before being uploaded. Keep some free space.
  The exception is an upload a queued job reads (a restore bundle, a QuickBooks
  ledger import): it waits on the backups disk, so a queue worker on another
  machine can still reach it.
- **S3-compatible stores work**: set `AWS_ENDPOINT` and
  `AWS_USE_PATH_STYLE_ENDPOINT=true` for MinIO, Cloudflare R2, or Backblaze B2.

### Subsequent deploys

Push to `main` → **Deploy Now** (or enable **Quick Deploy**). The deploy script
runs `app:upgrade` (migrations plus the release's post-upgrade data steps), rebuilds
assets and caches, and restarts the worker.

**Upgrading an existing install to a new release** is the same script with two
things around it — take a backup before you click, and read
[`UPGRADING.md`](UPGRADING.md) for anything the release needs beyond what
`app:upgrade` does on its own. To upgrade by tag rather than by whatever is on
`main`, swap the `git pull` line for
`git fetch --tags origin && git checkout v1.6.3` (or point the Forge site at a
release branch), so a deploy always lands on a version you chose. After the deploy,
`php artisan app:upgrade --verify` proves the ledger still reconciles, and
`proof:generate` refreshes `/verification` if you publish it.

### Troubleshooting

- **Backups/restores never finish, document-inbox items stay unprocessed, a QuickBooks
  replay never starts, or no mail goes out** — the queue worker isn't running. Check
  Forge → **Daemons** and that `jobs` / `failed_jobs` aren't backing up.
  `ops:monitor-failed-jobs` should already have emailed `OPS_ALERT_EMAIL`; if it
  didn't, the scheduler (next bullet) is down too.
- **A backup or restore runs twice, or a long import fails at 90 s** —
  `retry_after` is shorter than the job. Set `DB_QUEUE_RETRY_AFTER=3700` (step 6)
  and restart the worker.
- **`failed_jobs` is full of `…ForCompany` jobs dated before the upgrade** — 1.0.0's
  nightly schedulers queued recurring, depreciation, reminder, insight and
  scheduled-report jobs for soft-deleted organizations, which then failed (and paged
  ops hourly). 1.1.0 skips those organizations. The old rows are noise:
  `php artisan queue:prune-failed --hours=24` (or `queue:flush` for all of them).
- **Recurring documents didn't generate** — the scheduler cron isn't firing.
  Verify `schedule:run` is set to every minute; check `php artisan schedule:list`.
- **"Someone is editing this record", or the API returns `423`** — that is an edit
  lock working as designed: the other member has the record open. A lease renews
  every 30 s while their tab is open, expires about two minutes after it closes, and
  stops renewing after 15 minutes idle, so a lock never outlives its editor by much;
  the Owner, or anyone whose role allows it (Full Access does), can also **take over** from the record's page, which bumps the
  editor out. API clients should wait `Retry-After` seconds and retry unchanged (see
  [`docs/api-v1.md`](docs/api-v1.md)). A lock that appears stuck for longer than the
  lease means heartbeats are failing to land — check that the browser can reach the
  app (a proxy stripping the Livewire request, a stale cached config after changing
  `EDIT_LOCKS_*`). `EDIT_LOCKS_ENABLED=false` switches the subsystem off entirely
  (then `config:cache`); `edit-locks:prune` only deletes rows that are already
  released, it never breaks a live lock.
- **Uploaded logos / attachments vanish after deploy** — you're on the `local`
  disk and `storage/app` isn't on a shared/persistent path. Either make it one,
  or move uploads to object storage — see [Object storage](#object-storage).
- **Passkeys stop working after a config change** — `PASSKEYS_USER_HANDLE_SECRET`
  changed. It must stay stable; rotating it invalidates every registered passkey.
  Rotating `APP_KEY` does the same if the passkey secret was never set (it falls
  back to `APP_KEY`), as does adding the line blank.
- **Env change didn't take effect** — run `php artisan config:clear` (or redeploy);
  cached config is read at boot, not per request. This applies to config-file
  edits too — a cheque-alignment tweak in `config/cheque.php` prints nothing new
  until `config:cache` is re-run.
- **Stripe payments fail silently** — the webhook secret is wrong or the endpoint
  URL doesn't match `APP_URL`; check Stripe → **Developers → Webhooks → Logs**.
- **Every page is "400 Bad Request"** — the address in the browser isn't
  `APP_URL`'s host. Correct `APP_URL`, or add the other name to `TRUSTED_HOSTS`,
  then `php artisan config:cache`. Behind a proxy, also check that it passes the
  original `Host` header through rather than its own upstream name.
- **Every visitor has the same IP in Admin → Security, HSTS is missing, or email
  verification links and file uploads fail behind a proxy** — the app doesn't
  trust the proxy, so it sees the proxy's address and plain HTTP. Set
  `TRUSTED_PROXIES` to the proxy's address (Cloudflare's ranges for a
  Cloudflare-proxied domain). For Docker, see the example under
  [HTTPS / reverse proxy](#https--reverse-proxy).
- **MCP OAuth connect fails with a 500 on the authorize or token step** and the log
  shows `Key path ".../storage/oauth-private.key" does not exist or is not
  readable` — Passport keys weren't generated. Run `php artisan passport:keys` once
  on the server (step 9). The API-key connection is unaffected.

## Disclaimer & no warranty

**This software is provided "as is", without warranty of any kind, and is used
entirely at your own risk.** To the maximum extent permitted by law, Local
Foundry Inc., the authors, and contributors are **not liable** for any claim, damages,
data loss, or other liability arising from the software or its use. This is the
plain-English summary of the warranty disclaimer and limitation of liability in
the [AGPLv3](LICENSE) (sections 15–17), which are the governing legal terms.

**Not professional advice.** LineLedger is record-keeping software — **not a
substitute for professional accounting, bookkeeping, tax, payroll, audit, or
legal advice**, and using it creates no professional relationship. You alone are
responsible for the accuracy, completeness, and legality of the data you enter
and of the records, reports, financial statements, returns, and forms you
generate, and for determining and meeting your own tax, payroll, and filing
obligations. **Review the software's outputs and consult a qualified accountant,
tax advisor, or lawyer before relying on them or making a filing.**

**Tax & payroll calculations are not guaranteed.** Built-in tax rates, payroll
formulas, and rules may be incomplete, out of date, or wrong, and the software
**does not file anything on your behalf**. Canadian payroll constants in
particular **must be refreshed yearly**, and the CRA / Revenu Québec e-file
schemas ship marked "verify before production" — see
[Operating & maintenance](#operating--maintenance). Verify every calculation
against the relevant authority (e.g. CRA's PDOC) before relying on it.

**AI features.** Optional AI features (e.g. the Business Q&A integration and the
AI bank-statement import fallback) produce **informational output that may be
inaccurate** and must be independently verified by a qualified person before you
rely on it for any financial, tax, or filing decision.

**This covers the source code, not a hosted service.** This repository and the
AGPLv3 govern the *software*. If you self-host, you operate it yourself — there
is **no service, support, SLA, uptime, or backup guarantee** from Local Foundry
Inc.; any help given through the [support channels](#support) is best effort. The separate [Terms of Service](https://lineledger.ca/terms) apply only to
the hosted service operated by Local Foundry Inc., not to your own deployment.

## Trademarks & legal notice

Copyright © 2026 Local Foundry Inc. All rights reserved.

**"Line Ledger"**, **"LineLedger"**, the LineLedger logo, the LineLedger
wordmark, and any associated product names, slogans, taglines, and visual
identifiers are trademarks, service marks, trade dress, and/or registered
trademarks of **Local Foundry Inc.** in Canada and other jurisdictions
(collectively, the **"LineLedger Marks"**). All rights in the LineLedger Marks
are reserved.

The source code in this repository is licensed under the
[GNU Affero General Public License v3.0](https://www.gnu.org/licenses/agpl-3.0.html)
(AGPLv3). **The AGPLv3 grants you rights in the source code only. It does
not grant you any right, title, license, or interest, express or implied, in
or to the LineLedger Marks**, whether by implication, estoppel, exhaustion,
or otherwise. Nothing in the AGPLv3, this repository, or its documentation
constitutes a trademark license.

Without the prior written permission of Local Foundry Inc., you may **not**:

- use the LineLedger Marks, or any confusingly similar mark, in the name,
  branding, domain name, social media handle, package name, or marketing of
  any product, service, fork, derivative work, or distribution;
- represent or imply that any fork, derivative work, hosted instance, or
  third-party service is endorsed, sponsored, certified, affiliated with, or
  produced by Local Foundry Inc.; or
- reproduce, modify, or display the LineLedger logo other than as required
  for unmodified redistribution of this repository as permitted by the
  AGPLv3.

If you fork or self-host this project, you must remove or replace the
LineLedger Marks with your own branding. No fork is needed to do it: set
`APP_NAME`, `BRAND_LOGO` (and optionally `BRAND_LOGO_DARK`) and
`BRAND_FOOTER_OWNER` in your environment, and replace the favicons in `public/`.
See [Environment](#environment) and `config/brand.php`. Permitted nominative references
(e.g., "compatible with LineLedger", "imported from LineLedger") must be
truthful, non-misleading, and must not suggest endorsement or affiliation.

Third-party names, logos, and marks referenced in this repository are the
property of their respective owners and are used for identification purposes
only.

For trademark licensing inquiries, contact **hello@lineledger.com**.

## License

[GNU AGPLv3](LICENSE). In plain English: you're welcome to read this code, run it
yourself, modify it, and share modifications — but if you run a modified version
as a network service for others, you must release your source under the same
license. See the [trademark notice](#trademarks--legal-notice) above for what the
AGPLv3 does **not** grant.

### Why AGPL?

The AGPL's network clause keeps LineLedger genuinely open: anyone who runs a
modified version as a hosted service has to share their changes back, rather than
taking the code closed and selling it as a proprietary product. It protects the
project (and its users) from one-way commercial forks while leaving you free to
self-host and modify for your own use.

Because all copyright is held by Local Foundry Inc., the AGPL binds downstream
users but not the copyright holder — which is why contributions are handled the
way [`CONTRIBUTING.md`](CONTRIBUTING.md) describes.
