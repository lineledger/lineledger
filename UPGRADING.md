# Upgrading LineLedger

The operator's guide to moving a self-hosted LineLedger from one release to the next.
`README.md` covers installing and running it, `CHANGELOG.md` says what changed in each
release, and this file says what you have to *do* about it. One section per release,
newest first.

## How upgrades work

- **Read two things before you start:** the release's entry in `CHANGELOG.md`, and its
  section in this file. The section lists every step that is not automatic.
- **Back up first, every time.** A release can carry a migration that cannot be undone,
  and restoring a backup is the only supported way back. How to take one is under each
  release's *Before you start*.
- **One release at a time.** Go 1.0.0 → 1.1.0 → 1.2.0 → 1.3.0 → 1.4.0 → 1.5.0 → 1.6.0,
  running each
  release's steps in turn. Skipping a release skips its backfills and its behaviour notes.
- **Channels.** Stable gets final releases. The next channel also gets release
  candidates (`1.7.0-rc.1`, `-rc.2` …), which have a section here like any release.
  On next, take each candidate in turn and back up before each one; a candidate's
  section says what to do coming from the stable release before it, and whether you
  can go back without a restore. `README.md` → Release channels says how to join or
  leave each.
- **Docker tags.** The image is `ghcr.io/lineledger/lineledger`. `1.6.4` is one exact
  release; `1.6` follows the newest 1.6.x patch; `latest` follows the newest final
  release; `next` follows the newest release of any kind, release candidates
  included; `edge` follows `main` between releases. Release tags are built for
  linux/amd64 and linux/arm64; `edge` and other `main` builds are amd64 only. Pin
  `LINELEDGER_VERSION` in `.env` to the exact release, so an upgrade happens when you
  change that line and not whenever a `docker compose pull` happens to run.
- **`php artisan app:upgrade` is the post-deploy step, everywhere.** It runs the pending
  migrations, then every backfill the release needs (since 1.1.0:
  `banking:backfill-line-memos` and `banking:backfill-reconciliation-stamps`; 1.2.0 through
  1.3.1 add none; 1.4.0 adds `backup:repair-encrypted-columns` and
  `currency:backfill-reversal-memos`; 1.4.1 through 1.4.6 add none; 1.5.0 adds
  `access:sync-roles` and `deletions:purge-soft-deleted`; 1.5.1 through 1.5.8 add none; 1.5.9
  adds `payroll:backfill-accounts`; 1.5.10 adds none; 1.6.0 replaces that one with
  `accounts:mark-system-roles`, which covers it, and adds `contacts:recompute-balances`; 1.6.1
  through 1.6.4 add none).
  Each backfill is idempotent, so a second run changes nothing. Read what
  `accounts:mark-system-roles` prints: it names any account that pay runs were posted to
  only because it had one of payroll's numbers. `--dry-run` runs the same steps without
  writing anything; `--verify` ends with an `integrity:check` that reports but never
  emails; `--company=<id-or-slug>` limits the backfills to one organization.
  **If an upgrade to 1.6.0 or later is interrupted** (a deploy timeout, a full disk,
  a restart), fix what stopped it and run `php artisan app:upgrade` again: it goes on from
  where it stopped.
  The Docker entrypoint runs it on every boot of the `app` container unless
  `MIGRATE_ON_BOOT=false`; the Forge deploy script calls it where `migrate --force`
  used to be. Run it by hand with `--verify` after every upgrade.
- **Never rotate `APP_KEY` or `PASSKEYS_USER_HANDLE_SECRET`** as part of an upgrade.
  `APP_KEY` decrypts every stored secret and session; `PASSKEYS_USER_HANDLE_SECRET`
  anchors every registered passkey. Both stay exactly as they were, and both are in
  every backup you take.
- **MySQL stays on 8.4 unless you move it.** Docker installs run MySQL 8.4, the line
  LineLedger is tested on. `MYSQL_VERSION=9.7` in `.env` moves to 9.7 (releases up to
  1.5.3 ignore it), and the move is one-way: MySQL 8.4 won't start on files 9.7 has
  upgraded. Back up first, check that no account signs in with
  `mysql_native_password` (MySQL 9 removed it), and once on 9.7 never set 8.4 again
  or roll back to 1.5.3 or earlier. If you moved by editing `docker-compose.yml`, set
  `MYSQL_VERSION` to match before your next upgrade. `README.md` → MySQL version has
  the steps.

## 1.6.3 → 1.6.4

Released 2027-01-01. Bank transactions can have a class and your own description, be saved as
drafts, and be categorized to equity accounts. The API lists classes, locations and funds, and
keeps them on journal entry and cheque lines. The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel are the same as in 1.6.3. `openspout/openspout` moves to 5.21.0 and
`spomky-labs/cbor-php` to 3.5.2, both for security advisories. `docker-compose.yml`,
`backup.sh` and `restore.sh` are unchanged. **One migration, no new `app:upgrade` step, and no
new settings.** Coming from 1.6.2 or earlier, read the sections below too: 1.6.3 fixed a
critical security hole.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.6.4` in the filenames.

### What changes

- **The migration** adds three columns to `bank_statement_lines`, for a bank transaction's
  class, description and draft. They stay empty until someone uses them.
- **API clients that send `class_id`, `location_id` or `fund_id` on journal entry lines**, or
  the first two on cheque lines, will see them take effect. They used to be ignored. An id that
  isn't one of the organization's is now a `422`. An update replaces the lines, so a client
  should send each line's tags back as it read them.
- **Deposits posted before the upgrade stay as they are.** A class or location on one of their
  lines was never counted in reports. To add it, edit the deposit and save it again. This
  changes the figures in reports by class or location for that date.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.6.4 (or stay on 1.6, which moves to 1.6.4 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.6.3 `docker-compose.yml` is the 1.6.4 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.6.4 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.6.4 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy `v1.6.4` with the unchanged deploy script, then run `php artisan app:upgrade --verify`
and `php artisan queue:restart`.

### Check it worked

The footer of every page shows `v1.6.4`, and `integrity:check` reports no issues.

### Rolling back

1.6.3 ignores the new columns, so you can deploy it again (`LINELEDGER_VERSION=1.6.3`, or
`v1.6.3`) without a restore. Accept your drafts first: 1.6.3 shows a draft as an ordinary
bank transaction, and would post it without its class or your description.

## 1.6.2 → 1.6.3

Released 2026-12-28. **A critical security fix. Upgrade now, from any earlier version.**
Livewire 4.3.2 to 4.4.13, which every earlier LineLedger release uses, let someone who could
reach a page that lists records in pages run their own code on the server
([GHSA-cj62-77f8-5j8p](https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p)).

PHP `^8.5` and every other dependency are the same as in 1.6.2. `docker-compose.yml`,
`backup.sh` and `restore.sh` are unchanged. **No migrations, no new `app:upgrade` step, and no
new settings.** Coming from an earlier release, read the sections below too.

### If you can't upgrade right away

There is no setting that closes the hole. Until you upgrade, turn off new registrations in
the site admin settings, and take the server offline or limit who can reach it if you can.
Existing users can still reach the affected pages.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.6.3` in the filenames.

### Docker

The 1.6.3 image appears about 75 minutes after the release.

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.6.3 (or stay on 1.6, which moves to 1.6.3 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.6.2 `docker-compose.yml` is the 1.6.3 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.6.3 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.6.3.

### Forge / bare metal

Deploy `v1.6.3` with the unchanged deploy script, then run `php artisan app:upgrade --verify`
and `php artisan queue:restart`.

### Check it worked

The footer of every page shows `v1.6.3`, and `integrity:check` reports no issues.

### If you think someone got in first

Upgrade, then change the credentials the server holds: the database, mail, Stripe, storage and
any other service in `.env` or the site admin settings. The advisory says to change `APP_KEY`
too. **Don't just replace it:** it encrypts stored details such as Social Insurance Numbers,
which can't be read without it. Put the old key in `APP_PREVIOUS_KEYS` so they still can be.

### Rolling back

Don't: 1.6.2 has the security hole.

## 1.6.1 → 1.6.2

Released 2026-12-28. Sales receipts and bills now show each line's discount under its unit
price, on the page and in the PDF. The full list is in `CHANGELOG.md`.

PHP `^8.5` and the dependencies are the same as in 1.6.1. `docker-compose.yml`, `backup.sh`
and `restore.sh` are unchanged. **No migrations, no new `app:upgrade` step, and no new
settings.** Coming from 1.6.0, read 1.6.0 → 1.6.1 below too.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.6.2` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.6.2 (or stay on 1.6, which moves to 1.6.2 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.6.1 `docker-compose.yml` is the 1.6.2 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.6.2 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.6.2.

### Forge / bare metal

Deploy `v1.6.2` with the unchanged deploy script, then run `php artisan app:upgrade --verify`
and `php artisan queue:restart`.

### Check it worked

The footer of every page shows `v1.6.2`, and `integrity:check` reports no issues.

### Rolling back

There is no schema change, so you can deploy 1.6.1 again (`LINELEDGER_VERSION=1.6.1`, or
`v1.6.1`) without a restore.

## 1.6.0 → 1.6.1

Released 2026-12-28. When you set up another organization, **Copy an existing organization**
works again, and dependencies are updated, five of them for security advisories. The full list
is in `CHANGELOG.md`.

PHP `^8.5` is the same as in 1.6.0. Laravel moves from 13.48 to 13.49 and the Stripe library
from 23 to 24. `docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged. **No
migrations, no new `app:upgrade` step, and no new settings.**

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.6.1` in the filenames.

### If you take card payments with Stripe

Requests to Stripe now use its API version `2026-12-16.endive`. There is nothing to set, and
connected accounts stay connected. After the upgrade, check that the next card payment shows
as paid in LineLedger.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.6.1 (or stay on 1.6, which moves to 1.6.1 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.6.0 `docker-compose.yml` is the 1.6.1 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.6.1 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.6.1.

### Forge / bare metal

Deploy `v1.6.1` with the unchanged deploy script, then run `php artisan app:upgrade --verify`
and `php artisan queue:restart`.

### Check it worked

The footer of every page shows `v1.6.1`, and `integrity:check` reports no issues.

### Rolling back

There is no schema change, so you can deploy 1.6.0 again (`LINELEDGER_VERSION=1.6.0`, or
`v1.6.0`) without a restore.

## 1.5.10 → 1.6.0

Released 2026-12-24. Payroll for 2027 (Canada only, experimental), pay statements by email,
single sign-on, webhooks,
Subtotal, Discount and Payment items on sales forms, the combined GST/HST and QST return for
Québec, and the REST API parts a WooCommerce plug-in needs, which are a **beta**. It also
carries many corrections, listed below with what to check. **If you run payroll in Canada,
upgrade before your first pay date in 2027:** 1.5.10 and earlier refuse it.

PHP `^8.5` is the same as in 1.5.10. Laravel moves from 13.46 to 13.48 and Livewire from
4.4.12 to 4.4.13; `CHANGELOG.md` lists the rest. **No config or env changes are required:** single sign-on stays
off until you set `SSO_ENABLED=true`, and webhooks do nothing until an organization adds
an endpoint. `backup.sh` and `restore.sh` are unchanged. `docker-compose.yml` gives
webhooks a queue of their own, and your 1.5.10 file still works (see Docker below).
**34 migrations and two new data steps**, all run by `app:upgrade`.

**Coming from 1.5.9 or earlier?** Read the sections below for each release you skip, then
come straight here. If you use payroll, don't miss **If you use payroll** under
1.5.9 → 1.5.10: it clears portal passwords, and the upgrade doesn't do it for you.

**Coming from 1.6.0-rc.1? Upgrade now: it has the security problems 1.5.10 fixes.** The sign-in
link emailed with an invoice could open the employee portal for a customer who is an employee
too. Seven migrations and the `accounts:mark-system-roles` step; everything else under *What the
upgrade does* is already done. Follow the steps for your kind of install, then read **If you use
payroll** under 1.5.9 → 1.5.10, which applies to you as well, and *What needs new permission*
below.

Most of these corrections apply from the upgrade on. **No posted document and no filed return
is changed by the upgrade.** What does change is below, with what to look at yourself.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.6.0` in the filenames. Keep it until
you know you're staying on 1.6.

### What the upgrade does

- **34 migrations** add tables, columns and indexes. They change no posted entry. If the
  upgrade is interrupted, run `php artisan app:upgrade` again.
- **`accounts:mark-system-roles`** marks the accounts payroll and employee reimbursements post
  to, so they are found whatever their number and name, and adds any that an organization with
  Payroll or Employees on is missing. Read what it prints: it names any unrelated account that
  pay runs were posted to, as 1.5.9 does (see 1.5.8 → 1.5.9 below), and says so when it can't
  tell which account reimbursements are owed on.
- **`contacts:recompute-balances`** corrects the customer and vendor balances shown in lists.
  The ledger is not touched.
- **The first night creates what stopped schedules missed.** Where one document that couldn't
  be posted had held up an organization's recurring documents, the others are created on the
  first run, with their original dates. Look at **Recurring** before that night if you don't
  want them, and turn off the schedules you no longer need.

### Reports that can show other figures for a past period

The books are the same; these reports read them correctly now. Keep the copies you filed or
sent.

- **T2125:** CCA for property acquired since November 21, 2018, usually more than before; net
  income no longer takes off book amortization as well as CCA; the schedule follows your
  fiscal period.
- **Income statement, cash basis:** discounts on whole invoices, credits and tax you can't
  claim back. A voided payment now comes off at the date of the void.
- **A/R and A/P Aging, Open Invoices and Open Bills** for a past date: what was owed that day,
  by due date.
- **Sales and purchases reports, Profit Insights and the cash-flow forecast:** foreign amounts
  count in home currency, and sales are net of a discount on the whole invoice.
- **Sales Tax report and open drafts:** a payment to an agency counts as a payment when it
  includes interest or a penalty.
- **T4 and RL-1** for a year you haven't finalized: one T4 for each province an employee
  worked in. CPP, QPP and EI over two provinces catch up or stop on the next pay runs.
- **Inventory Valuation** under weighted average: it used to show zero.
- **On SQLite:** reports include the first and last day of the period.

### What needs new permission

- **Payment lines on an invoice** need the permissions on payments received: Create to add one,
  Modify to change it, Delete to remove it. The predefined Sales role can't add one.
- **API keys can now read reports.** `reports:read` opens them all. An existing key opens those
  of its own domains: `accounting:read` the trial balance, profit and loss, balance sheet, cash
  flow and general ledger, `sales:read` the A/R aging, `purchases:read` the A/P aging and
  `tax:read` sales tax. In 1.6.0-rc.1 `accounting:read` opened them all: give a key that relied
  on that `reports:read`.
- **API keys that add a Payment line** need `receipts:write` as well as `invoices:write`.
- **API keys with `sales:write` or full access** can now also record and refund sales receipts,
  as far as their creator's role allows. A refund pays money out of an account. Look at who
  holds one under Settings → Security. A key with `invoices:write` alone can't.
- **Adding scopes to an API key** is for the person who created it, or an owner.
- **Balances, unit costs and stock value** show only to roles with View balance on that activity,
  in the customers and vendors lists, statements, the bank register and Stock on hand.
- **Restoring a backup in the app** gives access only to people who already share an organization
  with whoever restores it. Invite the others, or restore from the command line.

### If you use the REST API

- A field you leave out of an update of an invoice, sales receipt, credit memo, sales order or
  bill is kept. **Send `null` to clear it.**
- Quantity times price is rounded to the nearest cent; before, the fraction was dropped.
- Changing the customer or vendor of a paid document, paying a document in another currency,
  and naming a `currency_code` other than the contact's are a `422`.

`docs/api-v1.md` → What's new in 1.6.0 has the rest.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.6.0 (or 1.6 to take its patches). A 1.5 pin stays on 1.5.
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.5.10 `docker-compose.yml` works with 1.6.0; webhooks then go on the default
queue. The 1.6.0 file gives them a queue of their own, which the queue service takes
last, so a receiver that never answers doesn't hold up mail or backups. To use it, fetch it
before `docker compose up -d`, and carry over any change you made to yours by hand:

```bash
curl -fsSLO https://raw.githubusercontent.com/lineledger/lineledger/v1.6.0/docker/docker-compose.yml
```

The new optional settings (`SSO_ENABLED`, `SSO_ONLY`, `CONNECT_LINK_ENABLED` and the
`WEBHOOKS_*` switches) are in the 1.6.0 `.env.example`.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, takes the new compose file, moves to 1.6.0 and runs
`app:upgrade --verify`. If you joined the next channel for the release candidate and don't want
the next one, run `lineledger channel stable`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.6.0 and the pre-deploy job runs `app:upgrade`. With the spec you have, webhooks go on the
default queue. To give them their own, as a new app does, change the queue worker's
`run_command` to `--queue=default,webhooks` and add `WEBHOOKS_QUEUE=webhooks` to the app-level
environment, in the same change (Settings → App Spec, or `doctl apps spec get` and
`doctl apps update --spec`).

### Forge / bare metal

Deploy `v1.6.0` with the unchanged deploy script. Then run `php artisan app:upgrade --verify` and
`php artisan queue:restart`. Webhooks go on the default queue unless you give them their
own: change the worker's command to
`php artisan queue:work --queue=default,webhooks --tries=3 --timeout=120 --sleep=3` first,
then set `WEBHOOKS_QUEUE=webhooks` (README → Laravel Forge, step 6).

### Check it worked

- The footer of every page shows `v1.6.0`.
- Settings → Lists → Items offers the types Subtotal, Discount and Payment, and
  Settings → Security links to **Webhooks** from the API keys panel.
- `php artisan integrity:check` reports `Ledger integrity OK.` It may also print the two
  new warnings described next.

### Worth checking after the upgrade

Run `php artisan integrity:check`. It has two new warnings, which don't fail the check or send
an email: invoices and bills closed against credit that is gone, and a difference between the
stock on hand and its inventory account. `--fix` opens those invoices and bills again, so look
at them first.

Then, if it applies to you:

- **Discounts on a whole invoice:** invoices with one were charged tax on the full price. The
  general ledger of Sales Discounts lists them.
- **Provincial or US sales tax on vendor credits:** it was posted to the agency's account. The
  general ledger of that account shows which ones.
- **Nova Scotia HST:** the rate has been 14% since April 1, 2025. Settings → Lists → Tax codes
  tells you if the only code you have for it is still at 15%.
- **Invoices and bills made from an order with a discount or a second tax:** compare drafts
  with their order before you post them, and orders billed in parts with what was billed.
- **Donation receipts with an advantage:** the Status filter **Advantage has no value** finds
  receipts that may state too much.
- **Pay items whose tax boxes you changed:** look at each one before the next pay run.
- **Monthly depreciation drafts:** take out the lines of assets you deleted.
- **Amounts typed with a decimal comma,** such as `50,00`: they were read a hundred times too
  large. So were opening balances and lists imported from such files.
- **Bank statements:** two identical transactions on one statement, and PDF credit card
  statements. Importing the same file again brings up a transaction that was skipped.
- **Card payments from customers you bill in another currency:** compare the receipt with what
  Stripe collected.

### Rolling back

Going back to 1.5.10 needs no restore if you have only upgraded and looked around: 1.5.10
runs on the upgraded database as it is, and no migration needs rolling back. Don't run
`migrate:rollback`: it drops the new columns, and gives single sign-on users a random
password.

Once you have done real work in 1.6.0, go back with the backup you took before upgrading.
On 1.6.0's data, 1.5.10:

- can't read the new Subtotal, Discount and Payment items, so its items list fails and it
  can't back up that organization;
- can't show the new security events (single sign-on, API connect, webhook endpoints) on
  the admin Security page or an organization's security log;
- changes the amounts of a tax-inclusive invoice or sales receipt when you save it, and of
  an invoice with Subtotal, Discount or Payment lines;
- stops its nightly recurring invoices at one with a Subtotal line or a total of 0.00, and
  resumes the schedules 1.6.0 paused on a restored copy;
- can void a partly refunded sales receipt, so the refund counts twice;
- refuses pay dates after December 31, 2026, and can't find a payroll account that has both a
  new number and a new name;
- doesn't send webhooks. Let the queue empty before you switch, or the waiting deliveries
  fail.

Single sign-on users have no password on 1.5.10: they need a password reset.

To put everything back exactly as it was, restore the backup you took before upgrading.

## 1.5.9 → 1.5.10

Released 2026-12-24. **A security release: upgrade now if you use payroll.** The sign-in link
emailed with an invoice, statement or reminder could also open the employee portal for a
customer who is an employee too. The portal has pay statements and tax slips, with the full
SIN. The Cheques list and the Vendor Activity report also showed net pay to members who can't
open pay runs. The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel are the same as in 1.5.9. `openspout/openspout` moves to 5.16.2 and
`spomky-labs/pki-framework` to 1.6.5, both for security advisories. `docker-compose.yml`,
`backup.sh` and `restore.sh` are unchanged. **One migration, no new `app:upgrade` step, and no
new settings.**

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.10` in the filenames.

### What changes

- **The migration** adds one column, `audience`, to `portal_login_links`.
- **Employees signed in to the employee portal have to sign in again**, and an employee
  sign-in link sent before the upgrade has to be requested again.
- **API keys** need `employees:write` as well as `customers:write` to change the email address
  of a contact who is both a customer and an employee.
- **AI assistant proposals** can be confirmed only by the key or person that made them.

### If you use payroll

A portal password set by someone who shouldn't have had access still works after the
upgrade, and can't be told apart from the employee's own. **Clear the portal passwords of
everyone who is both a customer and an employee.** They can still sign in with an emailed link,
and set a new password there. On Docker, put `docker compose exec app` in front:

```bash
php artisan tinker --execute="echo App\Models\Contact::withoutGlobalScopes()->where('is_customer', true)->where('is_employee', true)->whereNotNull('portal_password')->update(['portal_password' => null]);"
```

It prints how many it cleared. Members added under Memberships are customers too, so they are
included.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.10 (or stay on 1.5, which moves to 1.5.10 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.5.9 `docker-compose.yml` is the 1.5.10 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.10 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.10 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.10`, and `integrity:check` reports no issues.

### Rolling back

1.5.9 ignores the new column, so you can deploy it again without a restore. **It brings the
security problems back**, so do it only if you must.

## 1.5.8 → 1.5.9

Released 2026-12-22. **If you run payroll, upgrade soon.** With most of the setup wizard's
industry charts, pay runs posted wages, CPP and other deductions to unrelated accounts that
had payroll's numbers. The grand total of the all-accounts General Ledger also counted other
organizations' entries. The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel 13.46 are the same as in 1.5.8. `league/commonmark` moves to 2.11.1,
`phpseclib/phpseclib` to 4.0.5 and `mtdowling/jmespath.php` to 2.11.0, all for security
advisories. `docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged. **No
migrations, one new `app:upgrade` step, and no new settings.**

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.9` in the filenames.

### What happens

- **`app:upgrade` runs `payroll:backfill-accounts`** as its last data step, for Canadian
  organizations with Payroll on. It creates the payroll accounts they are missing. Where
  another account has the usual number, payroll's gets the next free one: Wages & Salaries
  Expense becomes 6201 when 6200 is taken.
- **Nothing already posted is moved.** Where pay runs were posted to an unrelated account,
  the step names it and payroll goes on using it, so that what you owe stays in one place.

### If you run payroll

Read what the step prints; `php artisan payroll:backfill-accounts --payroll-on` prints it
again. If it says that pay runs post to an account that isn't payroll's, for example
`Pay runs post CPP Payable to "2400 Customer Deposits & Retainage Held"`:

1. Under **Accounts**, change that account's number to one that is free.
2. Under **Settings → Organizations**, open the organization and save it. Payroll gets its own
   account, and later pay runs use it.
3. **Move what payroll already posted** with a journal entry from the old account to the new
   one. For a payable, move what is still owed, before you record the next remittance. For an
   expense, move the year's wages or employer costs. Check it with your accountant, especially
   if a period is closed or a return has been filed.

A payroll account that was renamed as well as renumbered isn't found. The step then creates
a new one, so give the old one its name back first if you want to keep it.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.9 (or stay on 1.5, which moves to 1.5.9 by itself).
docker compose pull && docker compose up -d
docker compose logs app | grep -A40 "Payroll accounts"
docker compose exec app php artisan app:upgrade --verify
```

Your 1.5.8 `docker-compose.yml` is the 1.5.9 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.9 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.9 and the pre-deploy job runs `app:upgrade`. The step's output is in that job's log.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.9`. `php artisan payroll:backfill-accounts --payroll-on`
creates 0 accounts for every organization, and names none, or only ones you have yet to
separate as described above. `integrity:check` reports no issues.

### Rolling back

There is no schema change, so you can deploy 1.5.8 again (`LINELEDGER_VERSION=1.5.8`, or
`v1.5.8`) without a restore. **Don't post pay runs on it:** 1.5.8 looks for payroll's
accounts by number only, so it posts to the unrelated accounts again.

## 1.5.7 → 1.5.8

Released 2026-12-19. Customers, vendors and membership levels can have a second default
tax, such as QST beside GST. Invoices can be emailed as a PDF with no links, and customer
emails show your logo. **Four fixes affect the books, so upgrade soon,** and check the
sections below that apply to you: refunds of foreign-currency credit memos, foreign-currency
payments in Undeposited Funds, tax codes with no tax agency, and filed QST or PST returns.
API keys and bank reconciliations also keep payroll details to people who can open pay runs
now. The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel 13.46 are the same as in 1.5.7. Guzzle moves from 8.7.0 to 8.8.1 and
`guzzlehttp/psr7` from 3.6.1 to 3.7.0, and no other dependency changes.
`docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged. **Two migrations, no new
backfills, and no new settings.**

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.8` in the filenames.

### What happens

- **The migrations** add three columns: `email_include_link` on `invoice_settings`, which
  starts switched on, so invoice emails keep their link to view and pay online, and
  `default_secondary_tax_code_id` on `contacts` and `membership_levels`, which stays empty
  until someone picks a second tax. Nothing is backfilled, and nothing already posted
  changes.
- **Customer emails look different.** Invoice, reminder, estimate and statement emails show
  the organization's logo in place of its name, when it has one that isn't an SVG.
- **"CC my business email" goes to another address than before** if the sender signs in with
  a different email than the organization's. The dialog shows the address under the box.
- **Purchase forms fill in more.** Picking a vendor fills in its default expense account and
  that account's taxes on lines that have no account yet.

### If you have refunded a credit memo in a foreign currency

Until now such a refund was booked in your own currency: 1,000.00 USD left the bank as
1,000.00 CAD, and the USD credit stayed on the books. `php artisan integrity:check` now names
each of these refunds. **Void or delete the refund, then refund the credit memo again** with
**Refund to client**, entering the rate from your bank statement.

Until they are corrected, the nightly check emails you about them, and
`app:upgrade --verify`, `lineledger upgrade` and `restore.sh` end with a failed check. The
upgrade or restore itself is complete at that point, and the app is running, even though
`restore.sh` says then that it is still stopped.

### If you put foreign-currency payments in Undeposited Funds

Until now a deposit took such a payment at face value: 1,000.00 USD went into a CAD bank
account as 1,000.00 CAD, and the rest of its value stayed in Undeposited Funds. Look through
the Undeposited Funds account for payments and sales receipts in another currency. For each
one, **take it off its deposit first**, if it is on one (or void the deposit if it holds
nothing else), then edit it and set **Deposit to** to the bank account the money went into.
One that isn't on a deposit yet needs the same edit, because a deposit now refuses it.

### If a tax code has no tax agency

Open Settings → Lists → Tax codes. If no code is marked **Needs an agency**, there is nothing
to do. Tax on a marked code went to income on a sale instead of to a payable account, and no
return showed it. Choose the code's agency, then open each posted invoice, sales receipt and
credit memo that used it and save it again without changing anything: that moves its tax. The
1.5.8 section of `CHANGELOG.md` covers purchases, and documents in a closed or filed period.

Until the agency is chosen, a document with tax on that code can't be posted, and a recurring
invoice that posts automatically stays a draft. **An integration that creates tax codes** now
has to send `agency_id` for a code that charges tax.

### If you file QST or PST

Until now a filed return only protected the first tax code on each line. With GST first
and QST or PST second, a document dated in the filed period could still change that tax.
**Compare each filed QST or PST return with the balance of its payable account.** A
difference means something was entered or changed in the period after filing. From 1.5.8
such a document is refused, as it already was for the first tax.

### If you run payroll and use the API

An API key made by someone who can't open pay runs no longer gets payroll details from
`/api/v1/journal-entries`. It gets those entries as "Payroll", with their number, date,
status and totals, and a `403` when it opens or changes one. An integration that needs
payroll lines needs a key made by the Owner, or by someone who can open pay runs.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.8 (or stay on 1.5, which moves to 1.5.8 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.5.7 `docker-compose.yml` is the 1.5.8 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.8 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.8 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.8`. Settings → Invoices has **What invoice emails
contain**, and a customer's form takes up to two **Default tax codes**. `integrity:check`
reports no issues, or names refunds to correct as described above.

### Rolling back

The schema changes are added columns, which 1.5.7 ignores, so you can deploy 1.5.7 again
(`LINELEDGER_VERSION=1.5.7`, or `v1.5.7`) without a restore. What 1.5.7 does with the rest:

- **Invoice emails carry their link again,** also for an organization that chose the PDF
  only.
- **Second default taxes are kept but not filled in.** Check the tax on new documents for
  customers and vendors that have one.
- **A filed QST or PST return, and payroll details, are no longer protected** as described
  above.
- **Refunds of foreign-currency credit memos, deposits of foreign-currency payments, and tax
  on a code with no agency post wrongly again.** Don't record any until you are back on
  1.5.8. Ones already recorded on 1.5.8 stay right, as long as nobody edits them.

## 1.5.6 → 1.5.7

Released 2026-12-16. **This release includes security fixes, so upgrade soon:** Symfony
moves to 8.2.2 for advisories published the same day. A bank deposit can be applied to a
customer's open invoices from the statement import or For Review, and For Review finds
payments recorded after the import. Estimates can be emailed to customers, who accept or
reject them online. Each customer can have their own default email messages, and the
Journal Entries list has filters, columns and downloads. The full list is in
`CHANGELOG.md`.

PHP `^8.5` and Laravel 13.46 are the same as in 1.5.6. Eight Symfony packages move from
8.2.1 to 8.2.2 and no other dependency changes. `docker-compose.yml`, `backup.sh` and
`restore.sh` are unchanged. **Three migrations, no new backfills, and no new settings.**

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.7` in the filenames.

### What happens

- **The migrations** add one table, `estimate_emails`, and columns that stay empty until
  someone uses the new features: `invoice_email_message` and `estimate_email_message` on
  `contacts`, `estimate_email_default_message` on `invoice_settings`, and
  `suggested_invoice_allocations` and `rejected_journal_entry_ids` on
  `bank_statement_lines`. Nothing is backfilled, and nothing already posted changes.
- **Lines already waiting in For Review may become a Possible match.** Opening the page
  checks them against the books, and a line whose amount is already recorded within a few
  days of the bank's date asks you to confirm the match or say it isn't one. Nothing
  posts until you choose.
- **Anyone who can work For Review can apply a deposit to invoices,** even without access
  to customer payments. Paying bills from a bank line already worked this way.
- **The estimate form starts with the fields your invoices show,** instead of all of them.
  The **Fields** menu on the form changes them.
- **The log may name a reverse proxy that isn't trusted.** If it does, add the address to
  `TRUSTED_PROXIES`; `README.md` → HTTPS / reverse proxy has examples. Nothing is trusted
  automatically.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.7 (or stay on 1.5, which moves to 1.5.7 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.5.6 `docker-compose.yml` is the 1.5.7 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.7 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.7 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.7`. An estimate's **Actions** menu has **Send by
email**, and the Journal Entries list has **Columns** and **Download**.

### Rolling back

Going back brings back the Symfony versions with the published advisories, so do it only
if you must, and not for long. The schema changes are an added table and added columns,
which 1.5.6 ignores, so you can deploy 1.5.6 again (`LINELEDGER_VERSION=1.5.6`, or
`v1.5.6`) without a restore.

**First, while still on 1.5.7, run this.** 1.5.6 doesn't know the label 1.5.7 puts on a
bank line it suggested an invoice for, and For Review and the statement import fail on
such a line:

```bash
php artisan tinker --execute='DB::table("bank_statement_lines")->where("suggestion_source", "open_invoice")->update(["suggestion_source" => null]);'
```

On Docker, put `docker compose exec app` in front of it. It changes only that label, not
the payments already recorded. What 1.5.6 does with the rest:

- **Decide every Possible match in For Review before going back.** 1.5.6 shows them as
  ordinary lines, and accepting one posts the money a second time.
- **Links in estimate emails stop working.** Answers customers already gave stay on the
  estimates.
- **Default email messages for a customer are kept but not used.** Invoice emails go back
  to the default message in Settings → Invoices.

## 1.5.5 → 1.5.6

Released 2026-12-14. Global search finds documents by amount, date, account, contact
and line description; mixed-use expenses can book only their business share; a
statement import can be undone; a fixed asset takes the depreciation already recorded
before it was added; and credit card CSV imports ask how the file signs charges.
Invoice and statement emails now go out From the configured address, and the Opening
balances fixed-asset and inventory imports no longer fail. The full list is in
`CHANGELOG.md`.

PHP `^8.5`, Laravel 13.46 and every other dependency are the same as in 1.5.5.
`docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged. **Two migrations, no
new backfills, and one new optional setting, `MAIL_NO_REPLY_ADDRESS`.**

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.6` in the filenames.

**If you send mail through Resend or SES** and want invoices and statements to keep
coming From a no-reply address, add `MAIL_NO_REPLY_ADDRESS` to `.env` (for example
`MAIL_NO_REPLY_ADDRESS=no-reply@books.example.com`) before you upgrade. Leave it unset
on SMTP: an SMTP login usually owns one mailbox and refuses any other sender. It is
ignored while settings are saved at **Admin → Email**.

### What happens

- **The migrations** add columns that stay empty or at their defaults until someone
  uses the new features: `assets.prior_depreciation_cents` (0), and
  `business_use_percent` on `accounts` plus `business_use_percent` and
  `full_amount_cents` on `expense_lines`, `bill_lines` and `cheque_lines` (null, which
  means 100%). Nothing is backfilled, and nothing already posted changes.
- **Mail sent in an organization's name comes From the configured address.**
  Invoices, statements, payment reminders, report emails and pay-portal messages were
  sent From a made-up `no-reply@` on the configured domain, which most SMTP logins
  refused or dropped. They now use `MAIL_FROM_ADDRESS` (or the address saved at
  **Admin → Email**), still under the organization's name with Reply-To pointing at
  it, unless `MAIL_NO_REPLY_ADDRESS` is set. Sending now says **queued for delivery**,
  and **Admin → Email** warns when queued email is waiting with no queue worker.
- **Business use % is off until an organization turns it on** under Features, and an
  account has no percent until someone gives it one. Existing lines are untouched.
- **Credit card CSV imports with one amount column ask how charges are signed** the
  first time a layout is imported, then remember the answer for that layout.

### Docker

```bash
./backup.sh
# Optional, Resend or SES only: add MAIL_NO_REPLY_ADDRESS to .env (see Before you start).
# In .env, set LINELEDGER_VERSION=1.5.6 (or stay on 1.5, which moves to 1.5.6 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.5.5 `docker-compose.yml` is the 1.5.6 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.6 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.6 and the pre-deploy job runs `app:upgrade`. To set `MAIL_NO_REPLY_ADDRESS`, add it
to the app's environment variables first.

### Forge / bare metal

Add `MAIL_NO_REPLY_ADDRESS` to `.env` if you want it, deploy with the unchanged deploy
script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.6`. **Admin → Email** has **Send a test through the
queue**, and that test arrives. **Banking → Import statement** lists an account's
imported statements with **Undo import**, and the organization's Features include
**Business use of expenses**.

### Rolling back

The schema changes are added columns, which 1.5.5 ignores, so you can deploy 1.5.5
again (`LINELEDGER_VERSION=1.5.5`, or `v1.5.5`) without a restore. What 1.5.5 does with
the new data:

- **Depreciation already recorded is ignored, so automatic depreciation books it
  again.** Before going back, turn off **Automatic depreciation** on every asset that has
  depreciation already recorded, or set a closing date that covers those months; 1.5.5
  drafts depreciation for every past month it finds uncovered.
- **Business-use lines keep their posted amounts** (the business share), but 1.5.5
  shows only that share, not the full receipt or the percent, and saving such a
  document there rebuilds its lines without the split.
- **Organization mail goes back to the made-up `no-reply@` sender**, which SMTP logins
  may refuse again. `MAIL_NO_REPLY_ADDRESS` is ignored.
- **A statement import undone in 1.5.6 stays undone**; its transactions are deleted,
  each leaving its deleted-transaction record.

## 1.5.4 → 1.5.5

Released 2026-12-13. An Income or Expense account can carry two default tax codes (GST
and QST in Quebec), invoices can be numbered with a fixed suffix such as the year,
sales documents gain a **Contract signed with** field and a choice of where
registration numbers print, and a paid foreign-currency invoice prints the
home-currency total it was recorded at. Dismissed Inbox items can be restored or
deleted with their files, invited people join their organization instead of being
asked to set one up, and Laravel and other dependencies move past new security
advisories. The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel 13 are the same as in 1.5.4; Laravel moves to 13.46.0 for six
security advisories, with the other dependency updates listed in `CHANGELOG.md`. TCPDF
stays on 6.11.4: `composer.json` ignores its one SSRF advisory, which needs a URL that
LineLedger never gives it, because the fix (TCPDF 7) can't print T4 slips or merged
PDFs yet. `docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged. **Three
migrations, no new backfills, and no new app settings.**

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.5` in the filenames.

### What happens

- **The migrations** add columns that stay empty or at their defaults until someone
  uses the new features: `accounts.default_secondary_tax_code_id`,
  `contract_contact` on `invoices`, `estimates` and `sales_orders`, and
  `number_suffix`, `show_contract_contact` and `tax_number_position` on
  `invoice_settings`. Nothing is backfilled.
- **Documents print as before.** Registration numbers stay at the bottom of the page
  until someone picks **Under the document title** under Settings → Invoices → Tax &
  footer, and invoice numbering is unchanged until someone sets a suffix under
  Numbering. One thing appears on its own: a foreign-currency invoice that is paid in
  full now prints, in grey under Balance Due, the home-currency total it was recorded
  at.
- **Accounts keep their one default tax code.** A second one applies only once someone
  adds it in Chart of Accounts. Expense and reimbursement lines now pick up an
  account's default tax code, as bills and cheques already did.
- **Fulfilling a sales order carries its Customer PO #** to the invoice it creates,
  along with any contract contact.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.5 (or stay on 1.5, which moves to 1.5.5 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.5.4 `docker-compose.yml` is the 1.5.5 one; there is nothing to fetch.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.5 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.5 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.5`. Settings → Invoices shows **Where registration
numbers print** under Tax & footer and a **Numbering** section, and the Inbox has
**Active** and **Dismissed** views.

### Rolling back

The schema changes are added columns, which 1.5.4 ignores, so you can deploy 1.5.4
again (`LINELEDGER_VERSION=1.5.4`, or `v1.5.4`) without a restore. What 1.5.4 does
with the new data:

- **An invoice-number suffix is ignored, and numbering goes wrong.** 1.5.4 counts on
  from the last digits of the latest invoice number, so after `877/027` it offers
  `877/028`. An organization that set a suffix should type its invoice numbers by
  hand until it returns to 1.5.5.
- **The rest is kept but not used.** An account's second default tax code no longer
  fills in on lines, contract contacts neither show nor print, registration numbers
  print at the bottom of the page again, and paid foreign invoices stop printing the
  home total. All of it is back when you return to 1.5.5.
- **Inbox.** Dismissed items stay hidden, with no Dismissed view to restore them from.
  Deleted items and their files are gone either way.

## 1.5.3 → 1.5.4

Released 2026-12-07. Payments, invoices, bills and the other foreign-currency
documents have an **Exchange rate** box, so each one can post at the rate your bank or
supplier used. UK organizations can file VAT returns under HMRC's Flat Rate Scheme,
an organization can turn AI features off, a draft tax return can be deleted and a
draft donation receipt voided, Docker installs can choose MySQL 9.7, and the passkey
libraries move past new security advisories. The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel 13 are the same as in 1.5.3; the Symfony components move to
8.2 with the other dependency updates listed in `CHANGELOG.md`. `backup.sh` and
`restore.sh` are unchanged. `docker-compose.yml` and `.env.example` read a new,
optional `MYSQL_VERSION`, 8.4 unless set. **Two migrations, no new backfills, and no
new app settings.**

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.4` in the filenames.

### What happens

- **The migrations** add nullable columns for the Flat Rate Scheme:
  `tax_agencies.flat_rate_scheme` and its two account columns,
  `tax_returns.outside_scheme_journal_line_ids` and `tax_returns.flat_rate`, and
  `tax_return_lines.flat_rate_treatment`. They stay empty until a UK organization
  turns the scheme on for its VAT agency, so nothing is backfilled.
- **Documents and payments keep the rates they were saved with.** The new Exchange
  rate box shows each foreign document's saved rate. One thing changes when you edit
  one: moving a foreign document or payment to another date now brings that date's
  rate with it, if its saved rate is the rate on file for its old date. Before, a
  posted invoice kept the rate of the day it first posted whatever date it was moved
  to. A rate someone typed stays.
- **Draft tax returns the API hid are finished.** `DELETE /tax-returns/{id}` used to
  hide a draft (a soft delete). `app:upgrade`'s existing `deletions:purge-soft-deleted`
  step now deletes any such draft for good, each leaving a "Draft (earlier release)"
  record on the Voided/Deleted Transactions report, and the API deletes drafts that
  way from now on.
- **Tax figures on unfiled returns can move.** A voided manual journal entry that
  keyed tax to an agency's payable account now cancels out of Collected and the input
  tax credits, and a UK VAT return's Boxes 6 and 7 follow the line that stays on the
  return. The net owing doesn't change, and filed returns keep the figures they were
  filed with. Check a draft return again before you file it.
- **AI stays on.** The new **Allow AI features** switch on the organization edit page
  starts on, so AI features work as before until someone turns it off.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.4 (or stay on 1.5, which moves to 1.5.4 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

Your 1.5.3 `docker-compose.yml` keeps running MySQL 8.4 and works with 1.5.4. Fetch
the 1.5.4 file only if you want to choose a MySQL version, and read README → MySQL
version before you set `MYSQL_VERSION=9.7`: that move is one-way. If you changed the
`image:` line by hand, put the same version in `.env` as `MYSQL_VERSION` before you
replace the file, or the new one starts 8.4.

```bash
curl -fsSLO https://raw.githubusercontent.com/lineledger/lineledger/v1.5.4/docker/docker-compose.yml
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.4 (its `docker-compose.yml`
included) and runs `app:upgrade --verify`. If you changed the MySQL `image:` line in
`docker-compose.yml` by hand, set `MYSQL_VERSION` to that version in `.env` first: the
upgrade from 1.5.3 runs 1.5.3's `lineledger` command, which doesn't carry it over.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.4 and the pre-deploy job runs `app:upgrade`. `MYSQL_VERSION` doesn't apply to its
managed database.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.
`MYSQL_VERSION` is for Docker installs; on your own server, MySQL is the server's job.

### Check it worked

The footer of every page shows `v1.5.4`, and the organization edit page shows **Allow
AI features**. In an organization with a foreign currency turned on, a new invoice to
a customer in that currency shows an **Exchange rate** box below its lines.

### Rolling back

The schema changes are added nullable columns, which 1.5.3 ignores, so you can deploy
1.5.3 again (`LINELEDGER_VERSION=1.5.3`, or `v1.5.3`) without a restore, unless one of
these applies. Then restore the backup instead:

- **Docker on MySQL 9.7.** 1.5.3's compose file runs MySQL 8.4, which can't open a
  database that 9.7 has upgraded.
- **A deleted tax return.** If anyone deleted a draft tax return on 1.5.4, or
  `app:upgrade` finished one the API had hidden, 1.5.3 can't read that deletion
  record, and its Voided/Deleted Transactions report fails for any period that
  includes it.
- **The AI switch was used.** Turning **Allow AI features** off or on records a
  security event that 1.5.3 doesn't know, and the Security tab of its Audit Logs
  report fails for any period that includes it.

Documents and payments keep the rates saved on them. An organization on the Flat Rate
Scheme sees standard VAT figures on new returns and on the VAT Return report until you
return to 1.5.4; the returns it filed keep their boxes and their flat-rate entry.

## 1.5.2 → 1.5.3

Released 2026-12-06. Each organization chooses how amounts print on its documents,
French text uses the official French abbreviations throughout, editing an
attachment's description works again, and the docs screenshots show the current
sidebar. The full list is in `CHANGELOG.md`.

PHP `^8.5`, Laravel 13 and every dependency are the same as in 1.5.2.
`docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged. **One migration, no
backfills, and no config or env changes.**

**Coming from 1.5.1?** Go straight to 1.5.3. 1.5.2's migration runs on the way, so
read 1.5.1 → 1.5.2 below too: Canadian and American organizations move to Letter
paper, and report PDFs print in the organization's document language.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.3` in the filenames.

### What happens

- **The migration** adds a nullable `companies.money_format`. Empty means "Automatic:
  follow each document's language", so nothing is backfilled.
- **French documents print amounts the French way.** Every document used to print
  1,234.56. From 1.5.3 a document in French (an invoice, estimate, statement, report
  PDF, or a customer email) prints 1 234,56 $ and 9,975 %, and one in English keeps
  $1,234.56, until someone picks a format under Settings → Organizations → Money
  format, which then applies to every document. Screens keep 1,234.56. Cheques and
  slips on the official CRA and Revenu Québec forms are unchanged.
- **French text uses the official abbreviations.** Screens, documents and docs in
  French say RPC, AE, RRQ, RQAP, ARC, RE, IGRF, DPA and CSPAAT/CAT, and TPS, TVH, TVQ
  and TVP, where some still said CPP, EI, QPP, QPIP, CRA, ROE, GIFI, CCA and WSIB/WCB.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.3 (or stay on 1.5, which moves to 1.5.3 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.3 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.3 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.3`. Settings → Organizations shows **Money
format** under Paper size, and the invoice PDF of an organization whose documents are
in French shows its total as 1 234,56 $.

### Rolling back

The only schema change is the added nullable column, which 1.5.2 ignores, so you can
deploy 1.5.2 again (`LINELEDGER_VERSION=1.5.2`, or `v1.5.2`) without a restore.
Documents go back to 1,234.56 and French text to the mixed abbreviations until you
return to 1.5.3, which still has each organization's money format.

## 1.5.1 → 1.5.2

Released 2026-12-05. Each organization chooses the paper its PDFs print on, report
PDFs print in the organization's document language, and the in-app documentation and
the getting-started manual are refreshed for this release. The full list is in
`CHANGELOG.md`.

PHP `^8.5`, Laravel 13 and every dependency are the same as in 1.5.1.
`docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged. **One migration, no
backfills, and no config or env changes.**

**Coming from 1.4.6 or earlier?** Go straight to 1.5.2, but read 1.4.6 → 1.5.0 below
first: that is where the migrations and the new `app:upgrade` steps are.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.2` in the filenames.

### What happens

- **The migration** adds a nullable `companies.paper_size`. Empty means "the country's
  default", so nothing is backfilled.
- **PDFs change paper size for Canadian and American organizations.** Every PDF used
  to print on A4. From 1.5.2 an organization in Canada or the United States prints on
  Letter, and one anywhere else stays on A4, until someone picks Letter, Legal or A4
  under Settings → Organizations → Paper size. Cheques, the CRA and Revenu Québec
  slips and the UK statutory accounts keep their own forms' sizes.
- **Report PDFs follow the organization's document language.** An organization whose
  documents are in French now gets its report PDFs in French too, whoever downloads
  them and whether they are downloaded, emailed or sent on a schedule. Reports on
  screen stay in each person's own language.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.2 (or stay on 1.5, which moves to 1.5.2 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.2 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.2 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.2`. Settings → Organizations shows **Paper size**
under Document language, and a Canadian organization's invoice PDF is 8.5 × 11 in.

### Rolling back

The only schema change is the added nullable column, which 1.5.1 ignores, so you can
deploy 1.5.1 again (`LINELEDGER_VERSION=1.5.1`, or `v1.5.1`) without a restore. PDFs
go back to A4 and report PDFs back to English until you return to 1.5.2, which still
has each organization's paper size.

## 1.5.0 → 1.5.1

Released 2026-12-04. A security patch. `laravel/framework` moves from 13.43.0 to
13.45.0 for GHSA-c25c-x5r7-2v5m (high), and a foreign currency deactivated under
Settings → Currencies now shows **Reactivate**, which turns it back on with the AR and
AP control accounts it already had. The full list is in `CHANGELOG.md`.

PHP `^8.5` is unchanged and `laravel/framework` is the only dependency updated. **No
migrations, no backfills, and no config or env changes.** `docker-compose.yml`,
`backup.sh` and `restore.sh` are unchanged from 1.5.0. Forge / bare metal: the deploy
script's `composer install` picks up the new lock file.

**Coming from 1.4.6 or earlier?** Go straight to 1.5.1, but read 1.4.6 → 1.5.0 below
first: that is where the migrations and the new `app:upgrade` steps are.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.5.1` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.1 (or stay on 1.5, which moves to 1.5.1 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.1 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.1 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.5.1`. Under Settings → Currencies, an inactive
foreign currency shows **Reactivate**.

### Rolling back

Nothing in the database changed, so you can deploy 1.5.0 again
(`LINELEDGER_VERSION=1.5.0`, or `v1.5.0`) without a restore. A currency reactivated
on 1.5.1 stays active.

## 1.4.6 → 1.5.0

Released 2026-12-03. Users and roles, Delete as QuickBooks Desktop does it, a filing and
payment deadlines calendar, nightly organization backups with `backup:verify`, an MCP
server that reads invoices, and security fixes that keep organizations sharing an
installation apart. The full list is in `CHANGELOG.md`.

PHP `^8.5`, Laravel 13 and every dependency are the same as in 1.4.6.
`docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged. **Eight migrations and
two new `app:upgrade` steps**, one of which permanently deletes hidden records; see What
happens.

**Payroll for 2027 is not in this release.** LineLedger calculates payroll for pay
dates through December 31, 2026 and refuses later ones rather than use superseded
rates. The 2027 tables and further payroll improvements will come in a future
release, once Revenu Québec publishes its 2027 *Source Deduction Table for Québec
Income Tax* (TP-1015.TI-V), expected soon.

**Coming from 1.4.5 or earlier?** Read the sections below for each release you skip, then
come straight here. **Coming from a 1.5.0 candidate?** See that heading below.

### Change these before you upgrade

- **If you forward documents by email, set `INBOUND_EMAIL_ENABLED=true`.** The setting was
  documented but never read. It now is, its default is `false`, and while it is off the
  inbound-email webhook answers 404.
- **If you use AI bank-statement import** (`BANK_IMPORT_AI_ENABLED`), each organization
  now has to turn on **Use AI to read bank statements** on its edit page. Until then its
  statements aren't sent.
- **If you pinned an AI model** for receipts, bank import or insights, note that the
  default is now `claude-sonnet-5-5` and the features ask for structured output. A model
  without effort support needs `INBOX_OCR_EFFORT`, `BANK_IMPORT_AI_EFFORT` and
  `INSIGHTS_AI_EFFORT` set to empty.
- **`REQUIRE_EMAIL_VERIFICATION`** stays on for an existing install, whose `.env` doesn't
  have the line. New installs from the Docker template, the Droplet and App Platform start
  with it off.

Everything else is optional and off, or at a safe default, when unset:
`TWO_FACTOR_REQUIRED_FOR`, `ATTACHMENT_QUOTA_MB`, `HEAVY_QUEUE` (set it only once a worker
runs that queue), `COMPANY_COUNTRIES`, `COMPANY_PURGE_AFTER_DAYS` (30),
`RESTORE_USER_MATCHING`, `RESTORES_PER_HOUR` (10), `BACKUPS_PER_DAY` (20),
`RESTORE_MAX_UNPACKED_MB` (2048), `RESTORE_MAX_ENTRIES` (200000) and
`RESEND_PER_SECOND` (5). Raise the restore limits first if you restore larger backups.

### What happens

- **Migrations.** Four tables for roles, then `create_deadlines_tables`,
  `add_purge_at_to_companies_table`, `create_deleted_transactions_table` and
  `add_unattributed_to_company_api_keys_table`.
- **`access:sync-roles`** gives every organization the 15 predefined roles and converts
  every member and pending invitation: Admin → **Full Access**, Accountant →
  **Accountant**, and each Custom member gets a role generated for their sections, named
  "Custom: Customers, Vendors" and so on. Nobody's access to pages changes.
- **`deletions:purge-soft-deleted` permanently** finishes the deletes earlier releases only
  hid (soft delete):
  - a hidden draft is removed for good, leaving a "Draft (earlier release)" record on
    Reports → Voided/Deleted Transactions and in the audit log, and its number stays
    reserved;
  - a hidden row that holds a journal entry or a Stripe payment, or that something still
    links to, is listed in the output and left alone;
  - a hidden account, contact, item or asset category nothing uses is deleted; one still
    in use comes back as inactive, so the documents naming it open again.

The Docker entrypoint runs these on the first boot. To see what the data steps would do
first, start with `MIGRATE_ON_BOOT=false` and run `php artisan migrate --force`, then
`php artisan app:upgrade --dry-run`: while migrations are pending a dry run only lists
them and the steps.

### What people will notice

- **Settings → Users and roles** replaces the member list on the organization page, and
  asks for the password or a two-factor code before it opens.
- **Balances follow View balance.** A Custom member converted from sections sees cash,
  receivables and payables on the dashboard only if their sections included Banking,
  Customers or Vendors, and net income only with Reports.
- **Payroll names and wages** on the general ledger, the transactions report, the bank
  register and the journal show only to people who can open pay runs. Payroll carries an
  **Experimental** badge, and turning it on asks for a confirmation.
- **Delete** on every transaction that can be voided, for roles with the Delete
  permission, and on inactive list records nobody uses. Owners can switch off deleting
  posted and voided transactions under the organization's settings (Deleting
  transactions).
- **Deadlines** in the sidebar, with reminder emails from 07:00 in each organization's
  timezone.
- **Deleting an organization** now erases it 30 days later (`COMPANY_PURGE_AFTER_DAYS`).
  A site admin can restore it from Admin → Companies before then. Organizations deleted
  before this release get no purge date.
- **Nobody can delete their account while they own an organization.**
- **Public forms and outgoing mail have new limits**: portal sign-in links, employee portal
  passwords, verification mail and support tickets, and at most 10 addresses on a
  document or statement. See `CHANGELOG.md` → Security.
- **API:**
  - `DELETE …?permanent=true` deletes a document for good (204, or 409 with `blockers`),
    and `POST …/void` voids one. Plain `DELETE` on a posted document still voids it, with
    a `Deprecation` header; on a draft it now deletes it for real.
  - `DELETE` on a list record removes it for good, and answers 409 while it is used. A
    system account can't be deleted.
  - `DELETE /api/v1/journal-entries/{id}` answers 422 for an entry another document
    created.
  - An API key can do no more than the person who created it may do now. One whose maker
    deleted their account can do nothing; one made with no maker (the console) keeps its
    scopes as its only limit.
- **MCP:** new read-only tools on the Business Q&A server (`get-invoice-tool`,
  `invoice-lines-tool`, `customer-payments-tool`, `upcoming-deadlines-tool`). A client that
  asks before calling a new tool asks once for each. Connections made with an API key now
  follow their creator's permissions.

### Before you start

- Take a backup. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and `storage/`
  commands under 1.1.0 → 1.2.0, with `1.5.0` in the filenames. **Keep it:** it is the only
  way to get back the hidden rows the new step removes, and exactly the access everyone
  had.
- Note who can reach what (the member list on each organization's page), so you can
  compare it with Settings → Users and roles afterwards.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.5.0. An install pinned to 1.4 stays on 1.4.x until
# you change it to 1.5 or 1.5.0.
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.5.0 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.5.0 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy `v1.5.0` with the unchanged deploy script, then run
`php artisan app:upgrade --verify` and `php artisan queue:restart`. Make sure the
scheduler runs (`* * * * * php artisan schedule:run`): it now also runs
`deadlines:notify` (hourly) and `companies:purge-deleted` (daily at 03:00).

### Coming from a 1.5.0 candidate

- **From 1.5.0-rc.5 or rc.4:** one migration,
  `2026_12_03_100000_add_unattributed_to_company_api_keys_table`.
- **From 1.5.0-rc.3:** that, and the `deletions:purge-soft-deleted` step.
- **From 1.5.0-rc.2:** those, and the deadlines, purge-date and deleted-transactions
  migrations.
- **From 1.5.0-rc.1:** those, and 1.4.4's GIFI code correction (1.4.3 → 1.4.4 below).

Change these before you upgrade, above, applies to every candidate. An install on the
next channel gets 1.5.0 by itself; to follow stable again, see `README.md` → Release
channels.

### Check it worked

- The footer of every page shows `v1.5.0`.
- `php artisan migrate:status` (Docker: prefix it with `docker compose exec app`) shows
  nothing pending.
- `php artisan access:sync-roles --dry-run` prints, for each organization, `would add 0
  predefined role(s), 0 member(s) and 0 invitation(s) converted`.
- **Settings → Users and roles** lists every member, with the role they were converted to.
- An invoice's Actions menu offers **Delete**, and Reports → Accountant & Taxes lists
  **Voided/Deleted Transactions**.
- `php artisan integrity:check` reports `Ledger integrity OK.`

### Rolling back

Restore the backup you took to put everything back exactly as it was. Deploying 1.4.6
without a restore also starts, because 1.4.6 ignores the new tables and columns, but:

- what was deleted stays deleted, including the hidden rows, and 1.4.6's automatic
  numbering could hand a deleted number out again;
- members keep the access they had on 1.4.6, and anyone whose roles you set on 1.5.0, or
  who joined on it, has none until someone ticks their sections again;
- deadline emails stop, an organization an owner deleted is held rather than erased, and
  the security fixes are gone.

## 1.4.5 → 1.4.6

Released 2026-12-01. A small patch for self-hosters. `php artisan user:verify
<email>` marks an account's email verified from the server, for when its verification
link can't arrive, and README → Self-hosting with Docker → "If the verification email
never arrives" covers that and forgotten passwords on an install whose mail doesn't
work. The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel 13 are unchanged. **No migrations, no backfills, no config or
env changes, and no dependency updates.** `docker-compose.yml`, `backup.sh` and
`restore.sh` are unchanged from 1.4.5; `.env.example` only gains a comment.

**Coming from 1.4.4 or earlier?** Go straight to 1.4.6, but read the sections below for
each release you skip first. 1.4.5 is a security patch.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.4.6` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.4.6 (or stay on 1.4, which moves to 1.4.6 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.4.6 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.4.6 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`.

### Check it worked

The footer of every page shows `v1.4.6`, and `php artisan list user` lists
`user:verify` (Docker: prefix it with `docker compose exec app`).

### Rolling back

Nothing in the database changed, so you can deploy 1.4.5 again
(`LINELEDGER_VERSION=1.4.5`, or `v1.4.5`) without a restore. Accounts already verified
with `user:verify` stay verified.

## 1.4.4 → 1.4.5

Released 2026-11-30. A security patch. The Symfony components LineLedger runs on move to
8.1.12 and `web-auth/webauthn-lib`, the passkey library, to 5.3.17, for advisories
published in November 2026. Upgrade soon: `symfony/http-kernel` and `routing` handle
every request, the mailer sends every email, and passkey sign-in reads what the browser
sends through `webauthn-lib` and `symfony/serializer`. Invoices also take a Customer
PO # through the API, credit memos take negative quantities, and the open Dependabot
updates come along (Laravel 13.43, Fortify 1.43 with `laravel/passkeys` 0.3.0,
Livewire 4.4.9, Flux 2.22). The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel 13 are unchanged. **No migrations, no backfills, no config or
env changes.** `docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged from
1.4.4.

**Coming from 1.4.3 or earlier?** Go straight to 1.4.5, but read the sections below for
each release you skip first. 1.4.4's GIFI migration still runs, and still can't be
undone.

### What people will notice

- **Credit memos take a negative quantity**, for re-charging a substituted item inside
  a credit. Sales by Item counts that item as sold.
- **API integrations:** a credit memo whose total isn't greater than zero now gets a
  422 naming `lines`, saved as a draft (`"post": false`) included; posting one always
  failed. `POST` and `PATCH /api/v1/invoices` accept `customer_po`, and invoices return
  it.
- **Passkeys:** if members sign in with passkeys, try one after upgrading.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.4.5` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.4.5 (or stay on 1.4, which moves to 1.4.5 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

If the app container won't start, `docker compose logs app` says why; `README.md` →
Self-hosting with Docker lists the usual causes.

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.4.5 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.4.5 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script: its `composer install` and `npm ci && npm run
build` pick up the new versions. Then run `php artisan app:upgrade --verify` and
`php artisan queue:restart`. Don't skip the restart: a queue worker keeps the old
Symfony code loaded until it restarts.

### Check it worked

The footer of every page shows `v1.4.5`. To check Symfony itself, run this in the app's
directory (Docker: prefix it with `docker compose exec app`). It prints `v8.1.12`:

```bash
php -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("symfony/http-kernel"), PHP_EOL;'
```

### Rolling back

Nothing in the database changed, so you can deploy 1.4.4 again
(`LINELEDGER_VERSION=1.4.4`, or `v1.4.4`) without a restore, but that brings back the
vulnerable Symfony and passkey releases. While on 1.4.4, leave alone any credit memo
saved with a negative quantity: editing one there reposts it the old way, as a negative
debit.

## 1.4.3 → 1.4.4

Released 2026-11-17. A patch. The GIFI Statement now uses the CRA's codes and names
and downloads as a GIFI file (.gfi) for tax software, QuickBooks sub-accounts keep
their parents on import, payment and tax pickers accept only what they offer, and
release candidates get a next channel of their own. `laravel/framework` 13.42 and
`phpseclib/phpseclib` 4.0.3 fix two advisories. LineLedger doesn't use the affected
Laravel feature, and phpseclib only reads LineLedger's own OAuth keys. The full list is
in `CHANGELOG.md`.

PHP `^8.5` and Laravel 13 are unchanged. **One migration, run by `app:upgrade`; no
backfills, no config or env changes.** `docker-compose.yml`, `backup.sh` and
`restore.sh` are unchanged from 1.4.3. The Droplet's `lineledger` command gains
`lineledger channel`, and App Platform's `deploy.sh` gains `--tag`.

**Coming from 1.4.2 or earlier?** Go straight to 1.4.4, but read the sections below for
each release you skip first.

### What happens

- **One migration corrects GIFI codes.** The GIFI catalog had the wrong name on 18 codes,
  six of them CRA totals. The migration moves each account to the code the CRA uses for
  the name the account showed: an account on "8620 Insurance" goes to 8690, which is
  Insurance to the CRA, and one on "2589 Other long-term assets" goes to 2420. It moves
  each account once, in every organization. Restoring a backup made before 1.4.4 does
  the same to the restored accounts.

### What people will notice

- **The GIFI Statement shows the CRA's names, and some accounts sit on new codes.**
  Anyone who keyed an earlier GIFI Statement into a T2 return should check that return
  against the corrected statement. Its Download menu adds **GIFI file for tax software
  (.gfi)**, for DT Max, Taxprep, ProFile, TaxCycle and Pro Tax.
- **Inbox review's Paid from follows the Expense form.** A petty-cash account kept as a
  current asset disappears from it until someone switches on **Use to pay expenses**
  for that account in the Chart of Accounts.
- **API integrations:** `deposit_to_account_id` on a receipt must now be a bank or
  Undeposited Funds account, and `paid_from_account_id` on a bill payment a bank or
  credit card. Any other account gets a 422; it used to be accepted. A document already
  saved on another account keeps it when updated.
- **Card payments:** `stripe/stripe-php` 23 moves the Stripe API version to
  2026-10-28.endive. If organizations take card payments through Stripe, try one
  payment after upgrading.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.4.4` in the filenames. Keep it: the
GIFI migration can't be undone, so the backup is the way back to 1.4.3.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.4.4 (or stay on 1.4, which moves to 1.4.4 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, installs the new `lineledger` command, moves to
1.4.4 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.4.4 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script: its `composer install` and `npm ci && npm run
build` pick up the new versions. Then run `php artisan app:upgrade --verify` and
`php artisan queue:restart`.

### Check it worked

- The footer of every page shows `v1.4.4`.
- `php artisan migrate:status` (Docker: prefix it with `docker compose exec app`) shows
  `2026_11_16_120000_correct_gifi_codes_on_accounts` as `Ran`.
- **Reports → GIFI Statement** uses the CRA's names (8690 is Insurance), and none of its
  lines is a CRA total such as 2589 or 9367.

### Rolling back

Restore the backup you took before upgrading. Deploying 1.4.3 over the corrected codes
doesn't put them back: 1.4.3 shows its old, wrong names on some of them (8690 as
Interest and bank charges, for one) and lists accounts on codes it doesn't know, such as
1000 and 3600, under Unassigned accounts.

## 1.4.2 → 1.4.3

Released 2026-11-05. A security patch for the Symfony components LineLedger runs on.
Symfony published eleven advisories on November 4, 2026, and 1.4.3 moves every
`symfony/*` package to its fixed release: 8.1.11 for the components, 3.8.1 for the
contracts. LineLedger's own code is unchanged. Upgrade soon: `symfony/http-foundation`
handles every request, passkey sign-in reads what the browser sends through
`symfony/serializer`, and one advisory covers the `PRIVATE_SUBNETS` keyword that
`TRUSTED_PROXIES` accepts. The full list is in `CHANGELOG.md`.

PHP `^8.5` and Laravel 13 are unchanged; only `composer.lock` moved. **No migrations,
no backfills, no config or env changes.** `docker-compose.yml`, `backup.sh` and
`restore.sh` are unchanged from 1.4.2.

**Coming from 1.4.1 or 1.4.0?** Go straight to 1.4.3, but read the 1.4.1 → 1.4.2
section below first: what your Custom members will notice applies to you too.
**Coming from 1.3.1?** Follow the 1.3.1 → 1.4.0 steps below, but pin
`LINELEDGER_VERSION=1.4.3` or check out `v1.4.3`.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.4.3` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.4.3 (or stay on 1.4, which moves to 1.4.3 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.4.3 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.4.3 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script: its `composer install` installs the new
versions from `composer.lock`. Then run `php artisan app:upgrade --verify` and
`php artisan queue:restart`. Don't skip the restart: a queue worker keeps the old
Symfony code loaded until it restarts.

### Check it worked

The footer of every page shows `v1.4.3`. To check Symfony itself, run this in the app's
directory (Docker: prefix it with `docker compose exec app`). It prints `v8.1.11`:

```bash
php -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("symfony/http-foundation"), PHP_EOL;'
```

### Rolling back

Nothing in the database changed, so you can deploy 1.4.2 again
(`LINELEDGER_VERSION=1.4.2`, or `v1.4.2`) without a restore, but that brings back the
vulnerable Symfony releases.

## 1.4.1 → 1.4.2

Released 2026-11-05. A security patch for organizations with **Custom** members, whose
access is limited to the sections ticked for them. Section access only guarded the
organization's own pages, so such a member could still read figures through a combined
report group, find other sections' records in search, keep scheduled report emails
going after losing Reports access, and download any attachment by its link. It also
fixes Edit on a member, which did nothing on the organization page. Owners and Admins
see no change. Upgrade soon if you have Custom members.

PHP `^8.5`, Laravel 13 and every dependency are unchanged. **No migrations, no
backfills, no config or env changes.** `docker-compose.yml`, `backup.sh` and
`restore.sh` are unchanged from 1.4.1.

**Coming from 1.4.0?** Go straight to 1.4.2: it contains everything in 1.4.1.
**Coming from 1.3.1?** Follow the 1.3.1 → 1.4.0 steps below, but pin
`LINELEDGER_VERSION=1.4.2` or check out `v1.4.2`.

### What your members will notice

- **Search** returns only what a Custom member's sections let them open: with
  Customers alone, invoices, credit memos, receipts and customers, but no bills or
  journal entries.
- **Combined report groups** open only for someone with Reports in every
  organization in the group. A deleted organization drops out of every group.
- **Scheduled report emails** pause on their next run when the person who scheduled
  them was removed, has a disabled account, or can no longer open Reports or one of the
  reports in the schedule. The reason goes to the application log. The schedule's
  owner sees "Schedule paused" on Reports → Memorized Reports, and saving the
  schedule again resumes it once they have access back.
- **Attachment downloads** need the section of the record the file belongs to (a
  bill's receipt needs Vendors), or Documents.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.4.2` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.4.2 (or stay on 1.4, which moves to 1.4.2 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.4.2 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.4.2 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script. Then run `php artisan app:upgrade --verify`
and `php artisan queue:restart`.

### Check it worked

On an organization's page, click Edit beside a member: the member's dialog opens. If
you have a Custom member without Vendors, search for a bill number while signed in
as them: no bills come back.

### Rolling back

Nothing in the database's shape changed, so you can deploy 1.4.1 again
(`LINELEDGER_VERSION=1.4.1`, or `v1.4.1`) without a restore, but that reopens the gaps.
Schedules 1.4.2 paused stay paused until someone resumes them.

## 1.4.0 → 1.4.1

Released 2026-11-02. A patch release for one serious 1.4.0 bug. On any installation
whose `APP_URL` isn't `localhost`, which is nearly every real one, every action on an
open page answered **400 Bad Request**: switching or sorting the bank register, moving
between periods in a report, saving a form without reloading the page. Nothing was
logged ([#180](https://github.com/lineledger/lineledger/issues/180)). Upgrade as soon
as you can. Pages still loaded; only the actions inside them failed.

PHP `^8.5`, Laravel 13 and every dependency are unchanged. **No migrations, no
backfills, no config or env changes.** `docker-compose.yml`, `backup.sh` and
`restore.sh` are unchanged from 1.4.0.

**Coming from 1.3.1?** Follow the 1.3.1 → 1.4.0 steps below (its trusted-hosts and
trusted-proxies settings, its migrations and backfills), but go straight to 1.4.1:
pin `LINELEDGER_VERSION=1.4.1`, or check out `v1.4.1`. 1.4.1 contains everything in
1.4.0, so you don't need to stop at 1.4.0 first.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.4.1` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.4.1 (or stay on 1.4, which moves to 1.4.1 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.4.1 and runs `app:upgrade --verify`.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.4.1 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script. Then run `php artisan app:upgrade --verify`
and `php artisan queue:restart`.

### Check it worked

Open Banking → Bank register and click a column heading. The register re-sorts in
place instead of showing "400 Bad Request".

### Rolling back

Nothing in the database changed, so you can deploy 1.4.0 again
(`LINELEDGER_VERSION=1.4.0`, or `v1.4.0`) without a restore, but that brings the 400s
back. To leave the 1.4 line altogether, use the 1.3.1 → 1.4.0 rollback steps, which
restore a backup.

## 1.3.1 → 1.4.0

Released 2026-10-29. A minor release that adds statutory accounts for UK companies and an
Airy invoice layout, with fixes to security, foreign currency, payroll year-end filing and
restores. PHP `^8.5` and Laravel 13 are unchanged (Laravel moves from 13.37 to 13.39);
`phpoffice/phpword` is new (the statutory accounts' Word download), `symfony/mime` moves
from 8.1.7 to 8.1.10, and `vlucas/phpdotenv` 5.8 refuses an unclosed double quote in
`.env` (see below).
**Nine migrations and two new `app:upgrade` steps** (`backup:repair-encrypted-columns`,
then `currency:backfill-reversal-memos`), all run by `app:upgrade`. **New settings:**
`TRUSTED_HOSTS` and `TRUSTED_PROXIES`; behind a load balancer, CDN or reverse proxy, set
`TRUSTED_PROXIES` before you upgrade. `CRA_TRANSMITTER_NUMBER` and `CRA_TRANSMITTER_TYPE`
are no longer read, `CRA_TRANSMITTER_LANGUAGE` now defaults to each organization's
language, and `APP_URL_CA` and `APP_URL_US` now default to empty.
`docker/digitalocean/app.yaml` gains `TRUSTED_PROXIES`, `docker-compose.yml` changes only
in comments, and `backup.sh` and `restore.sh` are unchanged from 1.3.1. **The `1.3` tag
stays on 1.3.1:** if `.env` pins `LINELEDGER_VERSION=1.3`, change it to `1.4.0` (or `1.4`).
Take a backup first; with these migrations it is the supported way back to 1.3.1. Coming
from 1.3.0 or earlier, do the earlier steps below first. Each subsection below covers one
change that asks something of an operator.

### Trusted hosts and proxies

Two security fixes change what the app accepts from the network, and both can need a
setting before you upgrade. Links in email (password reset, email verification,
invitations, portal sign-in, and every other notification) are now always built on
`APP_URL`; outside local development the app answers only on `APP_URL`'s host and the
new `TRUSTED_HOSTS`, and refuses any other with **400 Bad Request**. Forwarded client
addresses (`X-Forwarded-For`, `-Proto`, `-Port`) now count only from the proxies in
the new `TRUSTED_PROXIES`, which is empty by default; until now every peer was trusted.
`X-Forwarded-Host` is no longer honoured at all. **No migrations, no backfills.**
`docker/digitalocean/app.yaml` gains `TRUSTED_PROXIES`, and `docker-compose.yml`
changes only in a comment.

#### Before you start

Take a backup as usual. Then answer two questions for your installation:

1. **Is `APP_URL` the address people type?** It must be, host and scheme. If people
   (or Stripe's webhook, the inbound-email provider, an MCP client) also reach it by
   another name, list those names in `TRUSTED_HOSTS`, comma-separated. Anything else
   gets 400 after the upgrade. Subdomains of `APP_URL` are not included.
2. **Does a load balancer, CDN or reverse proxy sit in front of the app?** If so, set
   `TRUSTED_PROXIES` to the address it connects from, and make sure it passes the
   original `Host` header through. Without it the app sees every visitor as the
   proxy's IP, can't tell the request was HTTPS, and rejects signed links (email
   verification, file uploads). If nothing sits in front, leave it empty.

#### Docker

Reached directly (`SERVER_NAME` with ports 80/443, or plain HTTP on a LAN): nothing
to set, provided `APP_URL` is the address you use. Behind your own reverse proxy, add
`TRUSTED_PROXIES` to `.env` first. For a proxy on the same Docker host,
`172.16.0.0/12` covers the Docker networks it connects from; publish the app on
loopback (`HTTP_PORT=127.0.0.1:8080`) so nothing else can reach that port. The proxy
must pass `Host` through (nginx: `proxy_set_header Host $host;`, Apache:
`ProxyPreserveHost On`). Then upgrade as usual:

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.4.0 (or 1.4), plus TRUSTED_PROXIES / TRUSTED_HOSTS if you need them.
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

#### DigitalOcean Droplet

Run `lineledger upgrade`. The Droplet serves the app itself, so `TRUSTED_PROXIES`
stays empty. It answers on its domain (or its IP, before `lineledger domain`); to
reach it by another name too, `lineledger config TRUSTED_HOSTS other.example.com`.

#### DigitalOcean App Platform

**This release changes `app.yaml`, and `./deploy.sh` doesn't update an existing
app's spec.** Before you redeploy, open the app in the control panel → **Settings →
App-Level Environment Variables → Edit**, add `TRUSTED_PROXIES` with the value `*`,
and save. (Saving redeploys the app; releases before this one ignore the setting.)
The load balancer is the only way to reach the containers, so trusting whatever
connects is safe there, and without it email verification and uploads fail. Then
run `./deploy.sh` again as usual. If your own domain is the primary one, the
`.ondigitalocean.app` address now answers 400; add it to `TRUSTED_HOSTS` if anyone
still uses it.

#### Forge / bare metal

If the site's own nginx faces the internet, nothing to set. If the domain is proxied
by Cloudflare (the orange cloud) or the server sits behind a load balancer, set
`TRUSTED_PROXIES` in Forge → Site → Environment first: the balancer's private
address, or Cloudflare's published ranges (<https://www.cloudflare.com/ips/>), IPv4
and IPv6 joined with commas. This prints that list:

```bash
{ curl -fsS https://www.cloudflare.com/ips-v4; echo; curl -fsS https://www.cloudflare.com/ips-v6; } | grep . | paste -sd, -
```

A site serving more than one domain lists the others in `TRUSTED_HOSTS`. Then deploy
with the unchanged deploy script (its `config:cache` picks the settings up), run
`php artisan app:upgrade --verify` and `php artisan queue:restart`.

#### Behaviour to know about

- **400 Bad Request for any host the app isn't configured for**, on every page and
  the API. Local development (`APP_ENV=local`) is exempt, and so is the `/up` health
  check, which Docker and App Platform call by the container's own address.
- **Links in email follow `APP_URL`**, even on a site that answers on several hosts,
  and even for mail sent while handling a request on another of them.
- **The sign-in form counts per account as well as per IP.** Five attempts a minute
  for one email address from one IP, as before, and now ten a minute for one address
  from any number of IPs. Someone hammering an address can keep its owner waiting a
  minute at a time; the security monitor reports it.
- **`security:monitor` and Admin → Security group failed sign-ins by the email address
  tried** as well as by IP, with the same `SECURITY_ALERT_FAILED_LOGIN_THRESHOLD`, so
  attempts spread over many IPs still raise an alert.
- **Check it worked:** sign in, then look at Admin → Security. Your own sign-in should
  show your IP address, not your proxy's.

#### Rolling back

Nothing in the database changed. Deploy the previous release again; it ignores
`TRUSTED_HOSTS` and `TRUSTED_PROXIES` and goes back to trusting every peer.

### An unclosed double quote in `.env`

`vlucas/phpdotenv` 5.8 refuses a `.env` file in which a double-quoted value never
closes: the app won't start, and prints "The environment file is invalid!" with the line
it couldn't read. Version 5.7 silently ignored that setting and every line after it, so an
installation with this typo has been running without them. **No migrations, no
backfills.** Only **Forge and bare-metal** installations read `.env` this way; Docker, the
DigitalOcean Droplet and App Platform pass settings to the app as environment variables
and need nothing.

Before you upgrade, list the lines whose double-quoted value doesn't close on the same
line:

```bash
grep -nE '^[^#]*="[^"]*$' .env
```

Each line it prints either starts a value that deliberately spans several lines, which is
fine, or is missing its closing quote. Add the missing quote, then check the settings that
follow it: they take effect for the first time once the quote is fixed.

### Employee SINs survive a restore

**No migrations, no config or env changes.** A restore now encrypts each employee SIN with
this server's key, so it comes back readable whichever server made the backup. A restore
made before this release stored the SINs unencrypted, where the app can't read them, and
`app:upgrade` gains a fourth step that repairs them, Encrypted columns
(`backup:repair-encrypted-columns`).

- **It encrypts the SINs an earlier restore stored unencrypted**, with this server's key,
  so they read back exactly as they were stored. It never touches a value that is already
  encrypted, and a second run finds nothing. To see first what it would change in each
  organization, run `php artisan backup:repair-encrypted-columns --dry-run`; give it an
  organization's ID or slug to check just that one.
- **A SIN encrypted under a different `APP_KEY` can't be recovered.** The step counts
  these for each organization (`… do not decrypt with this APP_KEY`) and leaves them as
  they are: enter each one again on the employee's payroll setup. Until you do, the RL-1
  and ROE exports file 000000000 for that employee, and the T4 page names the employee and
  refuses the CRA XML download. The printed T4 slip shows only the SIN's last four digits.
- **A backup no longer fails on such a SIN.** It leaves the SIN out, and the restore
  preview says how many employees come back without one.

### Void reversals carry the foreign-currency memo

Upgrade as usual: back up first, then let `app:upgrade` run. This backfill is its fifth
step; the fourth, `backup:repair-encrypted-columns`, is also new in this release.

#### The backfill: reversal currency memos

Until this release a void reversed each journal line in the home currency but dropped its
foreign-currency amount and rate, so every voided foreign-currency document (invoice, bill,
credit memo, vendor credit, receipt, bill payment, deposit, cheque, transfer) left its
foreign amount on its accounts. `app:upgrade` now runs `currency:backfill-reversal-memos`
after the two banking backfills and `backup:repair-encrypted-columns`:

- It copies the currency, rate and foreign amount of each original line onto the reversal
  line that mirrors it, foreign debit and credit swapped. Home amounts are not touched, so
  no balance, report or audit-chain entry changes.
- It then re-checks each customer and vendor whose AR or AP lines it filled, and re-opens
  any invoice or bill that Close settled balance had closed against a credit memo, vendor
  credit or receipt that was later voided. Those documents show as owing again, which is
  what the ledger said all along. Each re-open is recorded in the audit trail.
- A reversal it cannot match to its original line for line (edited after it was posted,
  or two lines it cannot tell apart) is left as it is and listed as `Skipped reversal …`.
  It is listed on every run until fixed. When it is a void, `integrity:check` reports it
  too, so `app:upgrade --verify` fails until then.

It is idempotent: a second run fills nothing. To see what it would do first, per
organization, run `php artisan app:upgrade --dry-run` (or
`php artisan currency:backfill-reversal-memos --dry-run`).

**Preview it with `php artisan currency:backfill-reversal-memos --dry-run`.** This release
also has migrations, and while one is pending `app:upgrade --dry-run` previews none of the
data steps. So apply them first (`php artisan migrate --force`), run the dry run, read what
it would fill, re-open and skip in each organization, then run `app:upgrade`. Under
Docker, set `MIGRATE_ON_BOOT=false` for this upgrade, or the `app` container runs
`app:upgrade`, this backfill included, as it starts; prefix the commands with
`docker compose exec app`.

#### Behaviour to know about

- **Revaluations already posted are not changed.** A Home Currency Adjustment run after a
  foreign-currency void revalued the voided amount as if it were still open. Each
  adjustment reverses itself the next day, so balances after it are right, but the
  unrealized gain or loss it posted at that period end counted the voided documents. The
  backfill says how many adjustments that affects and from which date. Review the
  period-end figures they produced. Where it matters and the period is still open, correct
  the Unrealized Gain or Loss account with a journal entry.
- **`integrity:check` has a sixth check:** a voided entry and its reversal must cancel in
  foreign units on every account. It is report-only, with no `--fix`; the backfill above
  is the repair.

### Foreign-currency accounts reconcile in their own currency

**No migrations, no backfills, no config or env changes.** A bank or credit-card account in
a foreign currency now reconciles in that currency, the one its statements are in: the
reconcile screen, completed reconciliations and their downloads, statement matching and the
bank register all count its transactions in it.

- **A foreign account you reconciled before by typing home-currency figures** can show a
  Difference other than 0.00 on those completed reconciliations: their ticked transactions
  now count in the account's currency, while the balances you typed are home amounts. Its
  next reconciliation starts from the last ending balance, a home figure, so when you begin
  it, select **Edit details** and correct the **Beginning balance** to the statement's
  balance in the account's currency.

### Journal entries on foreign-currency accounts

A journal line on a foreign-currency account (a foreign bank or credit-card account, or a
currency's receivable or payable account) now records its amount in that currency and
the rate, and the period-end revaluation reads that amount. **Lines saved before the
upgrade are not changed.** A line saved without its foreign amount still stands for no
foreign units, so each revaluation keeps writing its home amount off as an unrealized
loss (or gain), and a write-off posted that way still doesn't reduce what the customer or
vendor owes in their currency.

`app:upgrade` deliberately has no backfill for this. The foreign amount was never stored,
so it can't be recovered: working it out from the home amount at the day's rate would
write a guessed balance into posted entries, one that would then disagree with the bank
statement. And some of these lines are meant to carry no foreign units at all — a
hand-made revaluation, or an adjustment that clears a leftover home balance on a foreign
receivable — so converting every one would break those. Each one needs a person who
knows the real foreign amount.

**Find them.** Read-only, on MySQL or SQLite — manual entries with a posted line on a
foreign-currency account and no foreign amount:

```sql
SELECT je.company_id, je.id AS entry_id, je.entry_no, je.entry_date,
       a.code AS account_code, a.currency_code, jl.debit_cents, jl.credit_cents
FROM journal_lines jl
JOIN journal_entries je ON je.id = jl.journal_entry_id
JOIN accounts a ON a.id = jl.account_id
WHERE jl.is_posted = 1
  AND jl.currency_code IS NULL
  AND a.currency_code IS NOT NULL
  AND je.source_type IS NULL
  AND je.voided_at IS NULL
  AND je.reverses_entry_id IS NULL
ORDER BY je.company_id, je.entry_date;
```

**Fix each one** in the web app: open the entry under Accounting → Journal and select
Edit. The line on the foreign account now shows an amount in the account's currency,
worked out from its home amount at the rate on file for the entry date, with the home
amount unchanged. Type the real foreign amount (from the bank statement or the invoice)
and the rate the home amount was booked at — home ÷ foreign, so the entry still balances
— then Save changes. To fix many entries at once, `PATCH /api/v1/journal-entries/{id}`
with each line's home and foreign cents and no `fx_rate` sets the rate the two imply (see
`docs/api-v1.md` §2.3). Leave alone a line that is meant to carry no foreign units, such
as a hand-made revaluation: the journal now gives every line on a foreign account a
foreign amount, so editing that entry there would add one.

**Opening Balances workspace.** The draft trial balance no longer posts a target on a
foreign-currency account; that balance is a journal entry in the account's currency. In
a workspace that isn't finalized, the next save on any tab drops the old home-only line
from the opening entry, and the account's target shows in the Unexplained balance until
you post that journal entry. A finalized workspace keeps its entry as it is: un-finalize
it, re-save the account's row on the Trial balance tab, post the journal entry, and
finalize again.

Revaluations already posted reversed themselves the next day, so only the reports for
those period ends carry the extra loss. Whether to restate a closed period is your
accountant's call; the first revaluation after the lines are fixed is correct.

### Vacation taken relieves Vacation Payable

**One migration, no backfills, no config or env changes.** `app:upgrade` applies the
migration.

#### What the migration does

- **`pay_run_line_earnings.accrual_relief_cents`** (new nullable column): how much of each
  posted earning was paid out of the employee's accrued vacation pay. Earnings posted
  before the upgrade keep it empty, which tells a void to reverse them exactly as they
  were posted.

#### Behaviour to know about

**Taking accrued vacation settles Vacation Payable.** From the first pay run posted after
the upgrade, vacation an employee takes is charged to Vacation Payable (or a Dollars
policy's own liability account) instead of to Wages & Salaries Expense, up to the vacation
pay they have accrued, and their vacation pay balance goes down by the same amount. This
covers time off on a time-off policy whose Code is `vacation` (the built-in vacation pay
under Accrue to liability) or on a Dollars policy. Time off on a vacation policy with any
other code still pays exactly as before, without touching the accrued vacation pay.
Balances are kept by code, so renaming the code of a policy in use leaves its existing
balance behind. Pay beyond the accrued balance is still paid and expensed as wages. Gross
pay, source deductions, remittances, T4s and ROEs are unchanged. Runs posted before the
upgrade are not touched.

#### Correcting pay runs posted before the upgrade

Only organizations that paid out accrued vacation before upgrading need this. Each dollar
of it was expensed twice: as Vacation Pay Expense when it accrued, and again as wages when
it was paid. So Wages & Salaries Expense and Vacation Payable are both overstated by it.
Unless the vacation was entered as an amount rather than in hours, the employee's vacation
pay balance was not lowered either. Do steps 2 and 3 together: correcting one without the
other leaves Vacation Payable out of step with the balances, and the next vacation would
be settled from pay the employee has already received.

1. **Work out what was taken**, employee by employee. Take the vacation earnings on their
   posted pay statements. For a salaried employee, whose salary paid the vacation, use the
   vacation hours × annual salary ÷ the standard annual hours in Settings → Payroll. Never
   count more than they had accrued at the time.
2. **Fix the books** with a journal entry: debit Vacation Payable (or the policy's
   liability account) and credit Wages & Salaries Expense (or the employee's wage
   account), for the total. Date it in the period the vacation was paid if that period
   is still open, otherwise in the current period. If the vacation fell in a fiscal year
   you have closed, ask your accountant whether to adjust that year through retained
   earnings instead.
3. **Fix each employee's balance**, by the vacation they took in hours (a take entered as
   an amount already lowered it). No screen edits a dollar balance yet. On a Dollars
   policy that was given an opening balance, lowering the **Opening balance** on the
   employee's setup page moves the balance down by the difference. Otherwise an operator
   lowers it from the command line, once per employee. Set the organization's slug, the
   employee's name and the amount in cents. For a Dollars policy, use its code instead of
   `vacation` and leave out the last line, which keeps the built-in balance on the
   profile in step:

   ```bash
   php artisan tinker --execute='
   $profile = App\Models\EmployeePayrollProfile::withoutGlobalScopes()
       ->whereHas("company", fn ($q) => $q->where("slug", "your-organization"))
       ->whereHas("contact", fn ($q) => $q->where("display_name", "Jordan Avery"))
       ->firstOrFail();
   $balance = App\Models\EmployeeAccrualBalance::withoutGlobalScopes()
       ->where("employee_payroll_profile_id", $profile->id)
       ->where("code", "vacation")
       ->firstOrFail();
   $balance->decrement("balance_cents", 12345);
   $profile->forceFill(["vacation_balance_cents" => $balance->balance_cents])->save();'
   ```

   Under Docker, prefix it with `docker compose exec app`.

### Payroll: TD1 claims, shared pay dates and Indian Act exempt income

**Two migrations, no backfills, no config or env changes.** `app:upgrade` applies them.

#### Before the next pay run

- **Recalculate each pay run still in Calculated status before you post it.** A run
  calculated before the upgrade has no record of the year-to-date it was worked out
  against, so posting it asks for a recalculation. A calculated run that will never be
  posted now also blocks posting any later run for the same employee: post it, or open it
  and save it as a draft.
- **Turn on Indian Act exempt income for status Indian employees** whose employment income
  is exempt under section 87 of the Indian Act, on the Tax credits (TD1) card of their
  payroll setup. Turn on **CPP exempt** too unless you elected CPP coverage for them on form
  CPT124 (in Quebec, **QPP exempt** unless you filed form RR-2-V). **Income tax exempt**
  alone still reports their pay as taxable in T4 box 14. Pay runs calculated before the
  upgrade follow the new switch, so their 2026 T4 moves to code 71.

## 1.3.0 → 1.3.1

Released 2026-10-24. A patch release: a site admin without two-factor authentication
is now told to turn it on before setting up email (the site admin area, Admin → Email
included, has always required it), the DigitalOcean Marketplace image build passes
DigitalOcean's image check, and `livewire/livewire` moves from 4.4.7 to 4.4.8 for a
security advisory. PHP `^8.5` and Laravel 13 are unchanged, and so is every other
dependency. **No migrations, no backfills, no config or env changes**, and `docker-compose.yml`,
`backup.sh` and `restore.sh` are unchanged from 1.3.0. Coming from 1.2.2 or earlier, do
the earlier steps below first.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.3.1` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.3.1 (or stay on 1.3, which moves to 1.3.1 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### DigitalOcean Droplet

Run `lineledger upgrade`. It backs up, moves to 1.3.1 and runs `app:upgrade --verify`.
The login message on the Droplet stays as 1.3.0 installed it.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.3.1 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script; its `composer install` picks up Livewire 4.4.8.
Then run `php artisan app:upgrade --verify` and `php artisan queue:restart`.

### Rolling back

Nothing in the database changed, so going back to 1.3.0 is a matter of deploying it
again: set `LINELEDGER_VERSION=1.3.0`, or check out `v1.3.0`. No restore is needed.

## 1.2.2 → 1.3.0

Released 2026-10-22. A minor release that adds a one-click install on a DigitalOcean
Droplet (`docker/digitalocean/droplet/install.sh` and a Marketplace image; see the
README) and lets site admins set up outgoing email in the app (Admin → Email). It also
changes what happens when mail isn't set up yet, and where alerts with a blank address
go. PHP `^8.5`, Laravel 13 and the dependencies are unchanged. **No migrations, no
backfills, no config or env changes**, and `docker-compose.yml`, `backup.sh` and
`restore.sh` are unchanged from 1.2.2. Coming from 1.2.1 or earlier, do the earlier
steps below first.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.3.0` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.3.0 (or 1.3).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

**The `1.2` tag stays on 1.2.2.** If `.env` pins `LINELEDGER_VERSION=1.2`, change it to
`1.3.0` (or `1.3`, which follows the 1.3.x patches). `latest` moves to 1.3.0 by itself.

### DigitalOcean App Platform

Run `./deploy.sh` again. The app follows the `latest` image tag, so the redeploy picks up
1.3.0 and the pre-deploy job runs `app:upgrade`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify` and
`php artisan queue:restart`.

### Behaviour to know about

- **Mail settings saved in Admin → Email override `MAIL_*`.** Nothing changes until a
  site admin saves settings there. Once saved, the app sends through that SMTP server
  whatever `.env` says, and saving restarts the queue workers so they pick it up. Remove
  the saved settings on the same page to go back to `MAIL_*`.
- **SMTP with no host now writes mail to the log instead of failing.** With
  `MAIL_MAILER=smtp` and `MAIL_HOST` blank, every email used to fail the request or job
  that sent it. Now each one is written to the log, and site admins see a banner until
  mail is set up. Installs with a working mailer, or with `MAIL_MAILER=log`, behave as
  before. On a brand-new install in this state, the first account, which becomes the
  site admin, signs in without verifying its address; every later account still
  verifies.
- **Alerts whose address is set but blank now go to the site admins.** This covers
  `SECURITY_ALERT_EMAIL`, `LEDGER_INTEGRITY_ALERT_EMAIL`, `OPS_ALERT_EMAIL` and
  `EXCHANGE_RATE_HEALTH_ALERT_EMAIL`: the security, ledger-integrity, failed-job,
  scheduled-task and exchange-rate alerts. They used to be skipped; now each one is
  emailed to every active site admin. If you blanked an address to silence those
  alerts, they will start arriving. Set it to an address that should get them instead.
  An unset variable still falls back as before.

### Rolling back

1.3.0 has no migrations, so going back to 1.2.2 is a matter of deploying it again: set
`LINELEDGER_VERSION=1.2.2`, or check out `v1.2.2`. Settings saved in Admin → Email stay
in the database, where 1.2.2 ignores them, and mail goes back to the `MAIL_*` values.

## 1.2.1 → 1.2.2

Released 2026-10-22. A patch release that adds a one-command deploy to DigitalOcean App
Platform (`docker/digitalocean/deploy.sh`; see the README), makes backup restores and
QuickBooks ledger imports work when the queue worker runs on a different machine from the
web server, and brings five usability fixes (AR/AP aging and the bank register remember
their filters, the last bank account survives signing out, suggested cheque numbers skip
labels like `e-transfer`, and Reconcile waits for a statement that is still uploading).
PHP `^8.5`, Laravel 13 and the dependencies are unchanged. **Two migrations, no
backfills, no config or env changes**, and `docker-compose.yml`, `backup.sh` and
`restore.sh` are unchanged from 1.2.1. Coming from 1.2.0 or 1.1.0, do the earlier steps
below first.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.2.2` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.2.2 (or stay on 1.2, which moves to 1.2.2 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

The entrypoint runs the two migrations on boot unless `MIGRATE_ON_BOOT=false`.

### Forge / bare metal

Deploy with the unchanged deploy script, then run `php artisan app:upgrade --verify`
(it applies the two migrations and runs the integrity check) and
`php artisan queue:restart`.

### What the migrations do

- **`user_preferences`** (new table): the last bank account each user picked, per
  organization. It used to live in the session, so each user picks their account once
  more after the upgrade.
- **`company_restores.disk`** (new column, default `local`): which disk an uploaded
  restore bundle is waiting on. Existing rows are on the local disk, which is what the
  default says.

### Behaviour to know about

- **Restore bundles and QuickBooks ledger uploads now wait on the backups disk.** If
  `BACKUP_DISK` is `local` (the default), nothing changes. If it points at a bucket,
  these uploads now land in that bucket under `restores/` and `migrations/` instead of in
  `storage/app/private/`, so a queue worker on another machine can read them. Ledger
  uploads are deleted once the import finishes; restore bundles are kept, as before.

### Rolling back

Both migrations only add, so going back to 1.2.1 is a matter of deploying it again: set
`LINELEDGER_VERSION=1.2.1`, or check out `v1.2.1`. No restore is needed. Finish any
restore or QuickBooks ledger import in progress first: 1.2.1 looks for those uploads on
the local disk.

## 1.2.0 → 1.2.1

Released 2026-10-19. A patch release: it fixes OFX, QFX and QBO bank-statement uploads
(Banking → Import rejected real bank files as the wrong type) and takes the October
dependency updates, including `laravel/framework` 13.37 and `smalot/pdfparser` 2.13.1,
which hardens PDF statement parsing against crafted files. PHP `^8.5` and Laravel 13 are
unchanged. **No migrations, no backfills, no config or env changes**, and
`docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged from 1.2.0. Coming from
1.1.0, do the 1.1.0 → 1.2.0 steps below first.

### Before you start

Take a backup as usual. Docker: `./backup.sh`. Forge / bare metal: the `mysqldump` and
`storage/` commands under 1.1.0 → 1.2.0, with `1.2.1` in the filenames.

### Docker

```bash
./backup.sh
# In .env, set LINELEDGER_VERSION=1.2.1 (or stay on 1.2, which moves to 1.2.1 by itself).
docker compose pull && docker compose up -d
docker compose exec app php artisan app:upgrade --verify
```

### Forge / bare metal

Deploy with the unchanged deploy script. `composer install` and
`npm ci && npm run build` both pick up updated dependencies, so keep those lines. Then run
`php artisan app:upgrade --verify` (nothing to migrate; it runs the integrity check) and
`php artisan queue:restart`.

### Rolling back

Nothing in the database changed, so going back to 1.2.0 is just a matter of deploying it
again: set `LINELEDGER_VERSION=1.2.0`, or check out `v1.2.0`. No restore is needed.

## 1.1.0 → 1.2.0

Released 2026-10-18. 31 commits since 1.1.0; PHP `^8.5` and Laravel 13 are unchanged
(`laravel/framework` moves to 13.35 with a dependency refresh), and `ext-intl` is now a
declared requirement. 10 migrations, one of which rewrites data and cannot be undone; no
new backfills; no config file rewritten. No env var was renamed, removed or made
required. The headline changes — French, United Kingdom organizations, tax-return
adjustments and reconciliation, overpayment refunds, and the warn-or-block lock date —
are in `CHANGELOG.md`.

### Before you start

Take a full backup exactly as for 1.1.0 (below): a database dump **with triggers**, the
storage volume or directory, and `.env`. Docker: `./backup.sh`. Forge / bare metal:

```bash
mysqldump --single-transaction --triggers --routines -u root -p lineledger \
    | gzip > ~/lineledger-pre-1.2.0.sql.gz
tar czf ~/lineledger-storage-pre-1.2.0.tar.gz storage/
cp .env ~/lineledger-env-pre-1.2.0 && chmod 600 ~/lineledger-env-pre-1.2.0
```

This release insists on it because `move_bc_and_yukon_companies_off_us_pacific_time`
changes existing organizations' time zones and its `down()` does nothing: the dump is
the only route back to 1.1.0.

Two checks on the host, bare metal only (the Docker image already passes both):

- **Time zone data.** British Columbia stays on UTC−7 from November 1, 2026. This must
  print `-07:00`; if it prints `-08:00`, update the system's tzdata package (and restart
  PHP-FPM) before upgrading, or BC organizations' "today" runs an hour behind all winter.

  ```bash
  php -r 'echo (new DateTime("2026-12-01", new DateTimeZone("America/Vancouver")))->format("P"), PHP_EOL;'
  ```

- **`ext-intl`.** `php -m | grep intl` must print `intl`. 1.1.0 already used it to format
  money; `composer install` now refuses to run without it.

### Docker

```bash
cd lineledger                   # the directory holding docker-compose.yml and .env
./backup.sh                     # dump + storage volume + .env into ./backups

# In .env, set LINELEDGER_VERSION=1.2.0.
docker compose pull && docker compose up -d
docker compose logs -f app      # app:upgrade runs on boot; wait for "LineLedger ready (role: app)"
docker compose exec app php artisan app:upgrade --verify
```

`docker-compose.yml`, `backup.sh` and `restore.sh` are unchanged from 1.1.0, so there is
nothing to download. `docker/.env.example` gains commented-out `APP_LOCALE`, `BRAND_*` and
`SUPPORT_ENABLED` lines; copy any you want into your `.env` (see *New settings*). With
`MIGRATE_ON_BOOT=false`, run `app:upgrade --dry-run` and then `app:upgrade --verify`
yourself, straight away, as for 1.1.0.

### Forge / bare metal

1. **Back up** and run the two host checks (above).
2. **Optional, large installs: maintenance mode.** Two migrations add two indexes each,
   to `customer_receipts` and `cheques`. On MySQL each index build holds a metadata lock;
   with hundreds of thousands of rows, writes can stall for a minute or more.
   `php artisan down --render=errors::503`, then `php artisan up` after step 4.
3. **Deploy Now.** The 1.1.0 deploy script is unchanged and every line still matters:
   `npm ci && npm run build` (the line-item column resizing is a new JavaScript module),
   `config:cache` (`config/brand.php` and `config/support.php` are new), and
   `queue:restart` (queued mail now renders in each recipient's language).
4. **Verify**, from the site directory:

   ```bash
   php artisan up                    # if you took it down
   php artisan app:upgrade --verify  # nothing left to migrate; runs the integrity check
   ```

### What the migrations do

**Slow** marks the index builds that hold locks on large tables; **irreversible** is why
the backup is not optional.

| Migration | Change |
| --- | --- |
| `2026_09_07_120000_add_locale_to_users_companies_contacts` | Nullable `locale` on `users`, `companies` and `contacts`. **Sets every existing organization's document language to `en`**; users stay unset (the staff app uses `APP_LOCALE` until they pick a language) and so do contacts (their documents use the organization's language) |
| `2026_09_21_000001_add_company_registration_number_to_companies_table` | Nullable `companies.company_registration_number` (the UK Companies House number) |
| `2026_09_22_000001_add_use_for_expenses_to_accounts_table` | `accounts.use_for_expenses`, default off ("Use to pay expenses" on a liability) |
| `2026_09_23_000001_create_tax_return_adjustments_table` | New table for a return's adjustments; `tax_returns` gains `other_adjustments_cents`, `adjustment_journal_entry_id` (FK) and a JSON `reconciliation` snapshot |
| `2026_10_05_000001_add_statement_columns_to_invoice_settings` | Nullable JSON `invoice_settings.statement_columns`; unset keeps the default statement columns |
| `2026_10_05_000002_move_bc_and_yukon_companies_off_us_pacific_time` | **Irreversible, rewrites data.** Canadian organizations in BC on `America/Los_Angeles` move to `America/Vancouver`, and Yukon ones to `America/Whitehorse`. A zone an owner picked themselves is left alone |
| `2026_10_14_000001_add_refund_links_to_customer_receipts_table` | **Slow.** `refunded_receipt_id` and `from_invoice_id` + two indexes on `customer_receipts` |
| `2026_10_14_000002_add_refund_links_to_cheques_table` | **Slow.** The same two columns + two indexes on `cheques` |
| `2026_10_15_000001_add_lock_mode_to_companies_table` | `companies.lock_mode`, default `block`, so the lock date behaves as before |
| `2026_10_16_000001_add_vat_boxes_to_tax_returns_table` | Nullable JSON `tax_returns.vat_boxes`: a UK return's nine boxes, frozen at filing |

### The backfills

None new. `app:upgrade` still runs the two 1.1.0 backfills, which find nothing left to do
on an install that has already run them. The two data changes in this release (document
language, BC and Yukon time) happen inside their migrations. A draft tax return saved
under 1.1.0 stores its figures for the list the next time it is saved; its own page works
them out live meanwhile.

### Behaviour changes that are on by default

**Time zones in BC and Yukon.** Organizations moved by the migration keep UTC−7 through
the winter instead of falling back with US Pacific time, so between November and March
"today", report stamps, payment reminders and scheduled report emails line up with local
time.

**Lock date: Block, with a password override.** Every organization keeps the Block mode it
effectively had, but an Owner or Admin who posts into a locked period is now offered a
one-transaction override after re-entering their password, written to the audit log as
`period.lock_overridden`. Close the books also offers **Warn and confirm**, which any
member can pass. The API, MCP and scheduled jobs are never offered an override.

**Reconciliation locks protect lines, not dates.** A new entry dated inside a reconciled
period now posts (it shows as uncleared on the next reconciliation); changing or voiding
anything a completed reconciliation ticked is refused, including through invoice, bill,
receipt and other document edits that 1.1.0 let through. The journal form warns before
posting into a reconciled period or a prior fiscal year.

**Paid and refunded documents are guarded.** An invoice can't be edited below what its
receipts applied, a credit memo can't be voided or edited below its refunds, and a
refunded payment can't be voided or moved to another customer until its refund is
removed.

**Home currency must have two decimals.** An organization already on JPY or another zero-
or three-decimal currency keeps it and can still save its other settings, but card
payments and multi-currency are off for it, and a backup holding one is refused on
restore. Nothing in its books is changed.

**Language.** Nothing changes for anyone until they pick French: existing organizations
are set to English, and the staff app follows each user's own setting (default
`APP_LOCALE`). A **new** Québec organization starts with French documents, and a new
organization elsewhere takes the language of the person creating it. Customer emails,
PDFs and the portal follow the customer's language, then the organization's.

**Smaller ones.** The organization switcher opens the chosen organization's Dashboard;
the browser tab title follows `APP_NAME` (set `APP_NAME="Line Ledger"` for the spaced
form); the Sales Tax report no longer counts a remittance as an input tax credit, so a
period containing one shows a lower Paid and a higher, correct Net.

### New settings

All optional; leaving them out keeps 1.1.0's behaviour. Run `php artisan config:cache`
(Forge) or `docker compose up -d` (Docker) after changing any.

| Key | Default | Meaning |
| --- | --- | --- |
| `APP_LOCALE` | `en` | Language of signed-out pages, and of documents when neither the customer nor the organization has one |
| `APP_REGION` | derived from the host | Now also accepts `GB`; a `.uk` host derives it. Picks the marketing site the legal links point at |
| `APP_URL_GB`, `MARKETING_URL_GB` | empty | The UK twin, for the project's own deployments; empty keeps it out of the country switcher |
| `BRAND_LOGO`, `BRAND_LOGO_DARK` | the LineLedger mark | Your logo on the sign-in, registration and onboarding screens; any path the browser can fetch |
| `BRAND_FOOTER_OWNER` | `Local Foundry Inc.` | The company named in the footer's copyright line |
| `BRAND_SHOW_PROJECT_LINKS` | `true` | `false` drops the upstream version, licence, source and legal links. Read the AGPL-3.0 §13 note in `config/brand.php` first |
| `SUPPORT_ENABLED` | `true` | `false` removes the Support entry and `/support`; existing tickets stay readable in the admin portal |

### Scheduler

Nothing to configure; no scheduled command was added or moved. The nightly
`integrity:check` (04:00) gains one check, **over-refunded receipts**: a payment with
more refunded than it left unapplied. Each finding names the receipt; remove a refund
or an application to clear it.

### API changes for integrators

Send integrators the updated `docs/api-v1.md` and `resources/api/openapi.yaml` (spec
`version: 1.2.0`). In order of how likely each is to break a client:

- **Filing an unreconciled tax return is refused.** `POST /tax-returns/{id}/file` answers
  422 when the return differs from its tax payable account, unless
  `accepted_difference_cents` names that exact difference. `POST /tax-returns/{id}/void`
  also reverses the adjustment entry filing posted.
- **`unapplied_cents` on receipts nets out refunds**, and a refund receipt reports 0
  rather than its negative amount. New on receipts: `refunded_cents`, `credit_memo_id`,
  `refunded_receipt_id`, `from_invoice_id`; on cheques: `refunded_receipt_id`,
  `from_invoice_id`.
- **New: `POST /invoices/{id}/refund`** pays a customer's overpayment back by card
  (a negative receipt) or as a draft refund cheque.
- **Tax returns take `adjustments`** on create and update. Omitting `adjustments` or
  `excluded_journal_line_ids` on a `PATCH` now keeps the saved values; 1.1.0 cleared the
  excluded lines.
- **Deposit lines accept a negative `amount_cents`** (a card refund or a fee); only 0 is
  refused.
- **Journal entries.** `DELETE` refuses a draft created by another document (422).
  `PATCH` on a posted entry checks both its old and new date against the lock date, and
  refuses one with a reconciled line.
- **Paid and refunded documents.** Edits that drop an invoice below its applied receipts,
  or a credit memo below its refunds, and voids of a refunded credit memo or payment,
  answer 422.
- **MCP connectors** now speak protocol revision 2026-07-28. Clients that `initialize`
  keep working; there is no `Mcp-Session-Id` header any more, and an unexpected error in
  a tool comes back as a tool error. Both servers report version 1.2.0.

The UK VAT boxes, the document language and the Companies House number are not exposed
in the API.

### Rolling back

As for 1.1.0: restore the pre-upgrade backup onto 1.1.0 code, and **never
`migrate:rollback` a live ledger**. Here it would not even get you back: the BC and Yukon
time zone move has no `down()`. Anything entered after the backup is lost.

**Docker:**

```bash
docker compose stop app queue scheduler
# In .env: LINELEDGER_VERSION=1.1.0
./restore.sh backups/lineledger-db-<ts>.sql.gz backups/lineledger-storage-<ts>.tar.gz
```

**Forge / bare metal:** the 1.1.0 steps below, with `git checkout v1.1.0` and the
`pre-1.2.0` files.

### After the upgrade

- **The footer shows 1.2.0.** If it still reads 1.1.0, the deploy did not take.
- **Check the time zone** under Settings → Organizations for any BC or Yukon
  organization: it should read America/Vancouver or America/Whitehorse.
- **Tell your users about French** if they need it: each person sets their language
  under Settings → Profile; an organization's document language is on its settings page,
  and a customer's on their record.
- **Self-hosts that rebrand** can now do it without a fork: see *New settings*.
- **Integrators** should be told about the 422 on filing before they meet it.

## 1.0.0 → 1.1.0

Released 2026-09-18. 52 commits since 1.0.0; PHP `^8.5` and Laravel 13 are unchanged
(`laravel/framework` moves to 13.32 with a dependency refresh). 21 migrations, two
backfills, one rewritten config file, and a handful of behaviours that are on by default.
No env var was renamed, removed or made required.

### Before you start

Take a full backup: a database dump **with triggers**, the storage volume or directory,
and `.env`. Two reasons this release insists on it:

- One migration is one-way. `allow_duplicate_cheque_numbers` drops the unique index on
  cheque numbers; once anyone reuses a number ("EFT", "DD"), that index can never be
  recreated, so the dump is the only route back to 1.0.0.
- The audit log's immutability triggers are part of the schema. A dump taken without
  `--triggers` restores a ledger whose history can be edited.

**Docker** — `docker/backup.sh` writes three timestamped files into `./backups` (or
`BACKUP_DIR`): the dump (`--single-transaction --triggers --routines`, gzipped), a tar of
the storage volume, and a copy of `.env`. The Docker path below fetches and runs it.

**Forge / bare metal** — from the site directory:

```bash
mysqldump --single-transaction --triggers --routines -u root -p lineledger \
    | gzip > ~/lineledger-pre-1.1.0.sql.gz
tar czf ~/lineledger-storage-pre-1.1.0.tar.gz storage/
cp .env ~/lineledger-env-pre-1.1.0 && chmod 600 ~/lineledger-env-pre-1.1.0
```

Dump as MySQL `root`: the triggers carry a definer, and restoring them needs a privileged
user. S3 buckets (attachments, logos, backups) sit outside `storage/` and are untouched.

### Docker

```bash
cd lineledger                   # the directory holding docker-compose.yml and .env
BASE=https://raw.githubusercontent.com/lineledger/lineledger/v1.1.0/docker
curl -fsSLO $BASE/docker-compose.yml          # 1.1.0 compose file: MIGRATE_ON_BOOT, backup profile
curl -fsSLO $BASE/backup.sh && curl -fsSLO $BASE/restore.sh && chmod +x backup.sh restore.sh
./backup.sh                     # dump + storage volume + .env into ./backups

# In .env, set LINELEDGER_VERSION=1.1.0 (it ships commented out: uncomment it).
docker compose pull && docker compose up -d
docker compose logs -f app      # app:upgrade runs on boot; wait for "LineLedger ready (role: app)"
docker compose exec app php artisan app:upgrade --verify
```

The `app` container's entrypoint runs `app:upgrade` (migrations, then both backfills)
before it starts serving, and the `queue` and `scheduler` containers wait for it to be
healthy, so the workers never run 1.1.0 code against a 1.0.0 schema. Recreating the
containers is the queue restart. The closing `app:upgrade --verify` finds nothing left
to migrate or backfill; it is there for the integrity check (see *Scheduler*).

To run the upgrade step yourself — to see `--dry-run` first, or to keep the boot short —
set `MIGRATE_ON_BOOT=false` in `.env` before `up -d`. The container then boots without
touching the database and prints the command to run:

```bash
docker compose exec app php artisan app:upgrade --dry-run
docker compose exec app php artisan app:upgrade --verify
```

On a 1.0.0 database the dry run lists the 21 pending migrations and reports the two
backfills as running after them: it can only preview them once the schema is current.

Do it straight away: with `MIGRATE_ON_BOOT=false` the site serves 1.1.0 code against the
old schema until you do.

Building locally instead of pulling: `git fetch --tags && git checkout v1.1.0`, then from
`docker/`: `./backup.sh && docker compose build && docker compose up -d`. arm64 hosts
that built locally because the image was amd64-only can go back to pulling.

### Forge / bare metal

1. **Back up** (above).
2. **Resolve any local edit to `config/cheque.php`.** The file is rewritten in 1.1.0 and
   `git pull` is the deploy script's second line; a conflict there aborts the deploy with
   the old code still live. `git stash` your copy (or `git checkout -- config/cheque.php`),
   deploy, then re-measure from the new file — see *Cheque layout*.
3. **Optional, large installs: maintenance mode.** Seven migrations add foreign keys or
   indexes: three ALTERs on `bank_statement_lines`, three on `cheques`, one on
   `cheque_lines`. On MySQL each index build holds a metadata lock, and on a table with
   hundreds of thousands of rows the migrate step can stall writes for minutes. From the
   site directory: `php artisan down --render=errors::503`, then `php artisan up` after
   step 6. Small installs finish in seconds and can skip this.
4. **Update the deploy script** (Forge → Site → Deployment). One line changes:
   `migrate --force` becomes `app:upgrade`.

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

   Every line is load-bearing this release. `npm ci && npm run build`: four new
   JavaScript modules (edit-lock heartbeat, Escape-back, in-cell calculator, date picker)
   are imported by `app.js`, and a 1.0.0 `public/build` breaks all four. `config:cache`:
   `config/edit_locks.php` is new, and a cached 1.0.0 config has no `edit_locks` key.
   `queue:restart`: five queued job classes changed, and a long-running `queue:work`
   keeps the old ones in memory.
5. **Deploy Now.**
6. **Verify**, from the site directory:

   ```bash
   php artisan up                    # if you took it down
   php artisan app:upgrade --verify  # nothing left to migrate or backfill; runs the check
   php artisan schedule:list         # edit-locks:prune should be listed, daily
   ```

### What the migrations do

All 21 add columns or tables; none moves or deletes data. **Slow** marks the index and
foreign-key builds that hold locks on large tables; **irreversible** is why the backup is
not optional.

| Migration | Change |
| --- | --- |
| `2026_09_01_000001_create_opening_balance_states_table` | New table: one row per organization for the Opening balances workspace |
| `2026_09_01_000002_create_opening_balance_rows_table` | New table: the workspace's draft trial-balance targets, one per account |
| `2026_09_01_000003_add_is_opening_balance_to_credit_memos_table` | `credit_memos.is_opening_balance` (default false) + index |
| `2026_09_01_000004_add_is_opening_balance_to_vendor_credits_table` | `vendor_credits.is_opening_balance` (default false) + index |
| `2026_09_01_000005_add_is_opening_balance_to_cheques_table` | `cheques.is_opening_balance` (default false) + index; first of three ALTERs on `cheques` |
| `2026_09_01_000006_add_is_opening_balance_to_deposits_table` | `deposits.is_opening_balance` (default false) + index |
| `2026_09_01_000010_add_hide_zero_qty_lines_to_invoice_settings` | `invoice_settings.hide_zero_qty_lines`, default off, so printed invoices are unchanged |
| `2026_09_01_000011_add_comparison_basis_to_report_packages_table` | `report_packages.comparison_basis`, default `off`, so existing packages render as before |
| `2026_09_01_000012_add_cash_flow_activity_to_report_group_lines_table` | Nullable `report_group_lines.cash_flow_activity` override for combined cash flow statements |
| `2026_09_03_000001_add_show_daily_insights_to_users_table` | `users.show_daily_insights`, **default ON** — every user starts seeing the daily insight card |
| `2026_09_03_000010_add_payee_suggestions_to_bank_statement_lines_table` | **Slow.** Two FKs (`suggested_contact_id`, `suggested_bill_id`) + `suggestion_source` + index on `bank_statement_lines` |
| `2026_09_03_000011_add_action_contact_id_to_bank_rules_table` | `bank_rules.action_contact_id` FK (rules can set the payee) |
| `2026_09_04_000001_add_suggested_tax_codes_to_bank_statement_lines_table` | **Slow.** Two more FKs on `bank_statement_lines` (`suggested_tax_code_id`, `suggested_secondary_tax_code_id`) |
| `2026_09_04_000002_add_suggested_bill_allocations_to_bank_statement_lines_table` | **Slow.** Nullable JSON `suggested_bill_allocations` on `bank_statement_lines`; third touch of that table |
| `2026_09_04_000020_add_is_other_name_to_contacts_table` | `contacts.is_other_name` (default false) + index; no existing contact changes role |
| `2026_09_04_000030_add_day_anchor_to_recurring_schedules` | `day_anchor` on `recurring_documents`, `recurring_journal_entries`, `report_email_schedules`; default keeps every schedule as it was |
| `2026_09_10_000001_allow_duplicate_cheque_numbers` | **Irreversible.** Adds a plain index on `cheques (company_id, bank_account_id, cheque_no)`, then drops the unique one; `payroll_cheques` keeps its unique index |
| `2026_09_12_000001_add_contact_id_to_cheque_lines_table` | `cheque_lines.contact_id` FK; existing AR/AP cheque lines stay unattributed until the cheque is re-saved |
| `2026_09_12_000002_add_payee_address_to_cheques_table` | Six nullable `payee_*` address columns on `cheques`; old cheques print the payee's current address |
| `2026_09_12_000003_create_edit_locks_table` | New table: edit leases; excluded from organization backups; swept by `edit-locks:prune` |
| `2026_09_17_000001_add_escape_goes_back_to_users_table` | `users.escape_goes_back`, **default ON** — Escape navigates back for every user |

### The backfills

`app:upgrade` runs both, for every organization, after the migrations. Both work outside
a tenant context and both are idempotent.

**`banking:backfill-line-memos [--dry-run]`** — the bank leg of every posted deposit,
cheque, expense, transfer, receipt, sales receipt, bill payment, tax-return payment and
payroll remittance was written with a bare label ("Deposit", "Cheque 2001"); 1.1.0 posts
"Deposit: August rent", and the backfill rewrites the old rows to match. It only touches
a memo still exactly equal to the old label, on the document's own bank-account line, so
hand-edited memos and every other leg are left alone; amounts are untouched and nothing
reposts. **If skipped:** rows posted before 1.1.0 keep the bare label. Cosmetic.
`--dry-run` prints how many memos each organization would rewrite ("would rewrite N bank
line memo(s)") without writing them. `app:upgrade --dry-run` passes it through once the
schema is current; while migrations are still pending it lists them and reports the
backfills as running after them.

**`banking:backfill-reconciliation-stamps [--dry-run]`** — a service-charge or interest
adjustment that a reconciliation replaced mid-edit, or left unticked, kept the cleared
stamp it was posted with. The backfill un-clears those lines (`cleared_at` and the
reconciliation id only) on completed reconciliations. **If skipped:** the register's
cleared balance stays permanently off from the reconciled balance, and the replaced
charge's reversal reappears as a phantom deposit on the next reconciliation. A
reconciliation whose ticked lines no longer line up with its stamped ones (typically
after a restored backup, which renumbers lines but not the ticked list) is left alone and
printed as **`Skipped reconciliation #N`**; `app:upgrade` does not stop on it, but each
one needs a person to open that reconciliation and check it.

### Behaviour changes that are on by default

**Edit locks.** Opening a record to edit takes a short lease on it. Other members see who
is editing instead of the form; show-page actions (void, post, delete) and list row
actions wait; Owners and Admins can take over. Settings live in `config/edit_locks.php`
and are read from `.env`; the 1.0.0 `.env.example` files do not list them, so add the
ones you want by hand.

| Key | Default | Meaning |
| --- | --- | --- |
| `EDIT_LOCKS_ENABLED` | `true` | **Kill switch.** `false` makes every lock call a no-op and restores 1.0.0 behaviour, API included |
| `EDIT_LOCKS_TTL_SECONDS` | `120` | Lease length without a heartbeat; keep it above 60, since hidden tabs renew about once a minute |
| `EDIT_LOCKS_HEARTBEAT_SECONDS` | `30` | How often an open edit page renews |
| `EDIT_LOCKS_IDLE_MINUTES` | `15` | An idle page stops renewing after this, so an overnight tab does not hold a record |
| `EDIT_LOCKS_PRUNE_AFTER_DAYS` | `7` | Released rows untouched this long are deleted by `edit-locks:prune` |

Changing any of them needs `php artisan config:cache` (Forge) or `docker compose up -d`
(Docker re-caches config on boot).

**Escape goes back.** On any signed-in page, Escape does what the browser's Back button
does; an open modal, dropdown or picker closes first, and a form with unsaved typing asks
first. Per user, on by default: Settings → Appearance → "Escape goes back".

**Daily insight card.** The dashboard shows the organization's daily insight, and the
sidebar gains an Insights link. Per user, on by default: the Insights page has "Show
daily insights on my dashboard".

**Cheque date comb.** Printed cheques date the comb YYYYMMDD (Payments Canada Standard
006) with a matching Y Y Y Y M M D D legend; 1.0.0 printed MMDDYYYY. Both come from one
key, `date_comb_format` (`'Ymd'`), so the digits and legend cannot disagree. Pre-printed
stock legended the other way needs `'mdY'` — see *Cheque layout* for how to change it.

### Cheque layout

`config/cheque.php` was re-measured end to end against Intuit voucher stock. If you never
edited it, the new file is the whole point: output lands on pre-printed stock without
adjustment. If you did edit it, start again from the new file; nothing carries over.

- Every `fields` entry is now `[x, baseline]`, not `[x, top]`, and every value moved. Old
  coordinates pasted into 1.1.0 print misaligned by about a glyph height.
- Removed: `amount_words_pad_width`. Replaced by `amount_words_star_prefix` (5), which
  means something different: a fixed five stars before the amount, not a fill to the
  margin. A customised pad width is silently ignored.
- Changed: `date_digit_pitch` 14 → 11.142, `date_subscript_drop` 18 → 9.9,
  `date_label_offset` −36 → −31.98, `voucher_line_height` 14 → 18, and every font size
  (`size_body` 10.02, `size_date_comb` 10.02, `size_label` 7.98, `size_subscript` 6).
- New: `date_comb_format`, `date_label_drop`, `date_subscript_x_offset`, `size_payee`,
  the `address_*` payee block, the `cheque_payee_address` field, and a `columns` block.
  Voucher text is now hard-truncated at its column width, mid-word, with no ellipsis, so
  a long account name or memo no longer overprints the column beside it.

There is no env override and nothing to publish: the file is code. **Forge:** edit it in
the checkout after the deploy and re-measure; expect the same conflict at the next
release. **Docker:** the file is baked into the image, so build locally with your edit or
bind-mount it over `/app/config/cheque.php` on the `app` service. Print one test cheque
before a cheque run.

### Scheduler

Nothing to configure. `edit-locks:prune` is registered in `routes/console.php`, so the
existing every-minute `schedule:run` cron (Forge) or the `scheduler` container (Docker)
picks it up; `schedule:list` shows it as daily.

`integrity:check` (nightly at 04:00, unchanged) grows from three checks to five, and the
first run after the upgrade will email `LEDGER_INTEGRITY_ALERT_EMAIL` about conditions
that predate it:

- **Check 4, invoice/bill paid-cache drift.** A receipt or bill payment moved between
  documents under 1.0.0 left the old document's cached paid amount stale. Heal it with
  `php artisan integrity:check --fix`, which reposts through the payment posters and
  lists what changed.
- **Check 5, tax on an AR/AP cheque line.** Report-only. Cheque lines coded to Accounts
  Receivable or Payable could carry sales tax under 1.0.0, double-counting it. History is
  not rewritten; the repair is to open each named cheque and save it, which reposts it
  under the audit chain with the tax stripped.

Run `app:upgrade --verify` (or `integrity:check --no-alert`) by hand first, so the 04:00
email is not a surprise.

### API changes for integrators

Send integrators the updated `docs/api-v1.md` and `resources/api/openapi.yaml` (spec
`version: 1.1.0`). In order of how likely each is to break a client:

- **`423 Locked` with `Retry-After`.** `PATCH`/`PUT`, `DELETE` and every
  `POST /{resource}/{id}/{action}` (`post`, `void`, `fulfill`, `cancel`, `refund`,
  `file`) answer 423 while a member has that record open in the web app. An API key has
  no user, so any live lock refuses it. Nothing is written; retry after `Retry-After`
  seconds (1 to 120 by default). Exempt: `bank-reconciliations`, `stock-adjustments` and
  `tax-return-payments` never return 423, nor do `GET`s or creates, and a contact reached
  through the wrong role route still 404s rather than 423s. `EDIT_LOCKS_ENABLED=false`
  restores 1.0.0 behaviour.
- **Negative invoice lines.** `POST`/`PATCH /invoices` accept a negative
  `unit_price_cents` (quantity stays positive). A total that nets to zero or a credit is
  refused with a 422 pointing at credit memos. A revenue leg that nets negative posts as
  a debit rather than a negative credit.
- **New fields:** `balance_cents` on invoices and `unapplied_cents` on receipts. Clients
  computing `total_cents - amount_paid_cents` overstate the balance on a partly
  reconciled invoice and should switch.
- **`sales_rep_id`** is accepted on create and update of invoices and credit memos and
  returned on both; 1.0.0 silently dropped it. It is the contact id of an employee in
  the key's organization, now shown on the Employees page as "Contact ID (API)".
- **`PATCH /cheques/{id}` reposts a posted cheque** instead of refusing. Closed-period,
  filed-return and completed-reconciliation guards apply to both the old and the new
  date; only a voided cheque stays frozen. The 1.0.0 spec said otherwise.
- **Tax on AR/AP cheque lines is stripped.** A tax code, tax cents or override sent on a
  cheque line coded to a receivable or payable control account is dropped, no error.
- **Document numbers are saved on update** across invoices, estimates, sales orders,
  credit memos, sales receipts, customer receipts, bills, bill payments, purchase orders,
  vendor credits and deposits; 1.0.0 returned success and kept the old number. A
  duplicate within the organization is now a 422 rather than a constraint 500.
- **Cheque numbers may repeat** within a bank account. A client that relied on a
  constraint error to detect a duplicate gets a successful create; the API does not warn.
- **`/transfers` is now in the spec.** The endpoint existed; the OpenAPI file omitted it.

### Rolling back

Rollback is a restore of the pre-upgrade backup onto 1.0.0 code. Re-pinning the old tag
on its own runs 1.0.0 against a 1.1.0 schema, and **never `migrate:rollback` a live
ledger**: the `down()` methods drop columns and tables holding data written since, and
`allow_duplicate_cheque_numbers` cannot be rolled back at all once a number is repeated.
Anything entered after the backup is lost either way.

**Docker:**

```bash
docker compose stop app queue scheduler
# In .env: LINELEDGER_VERSION=1.0.0
./restore.sh backups/lineledger-db-<ts>.sql.gz backups/lineledger-storage-<ts>.tar.gz
```

`restore.sh` drops and recreates the database, loads the dump as root (the triggers need
it), replaces the storage volume, and starts the stack. Its last step, `app:upgrade
--verify`, does not exist in 1.0.0 and reports an error after the restore has already
completed; run `docker compose exec app php artisan integrity:check` instead. If `.env`
changed since the backup, copy the `lineledger-env-<ts>` file back first.

**Forge / bare metal**, from the site directory:

```bash
php artisan down
git checkout v1.0.0                 # detached; git checkout main before your next deploy
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci && npm run build
mysql -u root -p -e 'DROP DATABASE lineledger; CREATE DATABASE lineledger;'
gunzip -c ~/lineledger-pre-1.1.0.sql.gz | mysql -u root -p lineledger
tar xzf ~/lineledger-storage-pre-1.1.0.tar.gz
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart && php artisan up
```

### After the upgrade

- **`failed_jobs`.** Under 1.0.0 the nightly per-company jobs failed for every
  soft-deleted organization and paged ops hourly; 1.1.0 stops that, but the dead rows
  are still there. Look with `php artisan queue:failed`, then clear them with
  `php artisan queue:prune-failed --hours=0` (Docker: prefix `docker compose exec app`).
- **`schedule:list`** should show `edit-locks:prune` (daily) alongside `integrity:check`
  (04:00). If the scheduler was already dead, `edit_locks` rows now accumulate too.
- **The footer shows the running version**, linking to the GitHub release. If it still
  reads 1.0.0, the deploy did not take.
- **Docker: nightly dumps.** `docker compose --profile backup up -d` starts a sidecar
  that writes `lineledger-db-<ts>.sql.gz` (triggers included) every
  `BACKUP_INTERVAL_SECONDS` (default 86400) into `BACKUP_DIR` (default `./backups`, a
  host folder that `docker compose down -v` cannot delete) and prunes dumps older than
  `BACKUP_KEEP_DAYS` (default 14). Database only; `backup.sh` covers the storage volume.
- **Decide on edit locks** before a second person opens a record the first one is
  editing, and tell integrators about the 423 before they meet it in production.
- **Organization settings** gain an "AI assistant writes (MCP)" switch. It stays off
  unless an owner turns it on, and does nothing unless the operator also sets
  `MCP_WRITE_ENABLED=true`.
