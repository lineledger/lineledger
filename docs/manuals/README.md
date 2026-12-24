# Manuals

PDF user manuals built from live LineLedger sessions: real organization, real postings, unretouched screenshots.

> **Captures, prose and the PDF were regenerated 2026-12-24 for the final LineLedger 1.6.0.** All
> 34 figures were recaptured from a fresh run of the scenario and compared with the committed
> ones. Four had changed and were replaced: **About** now begins the Settings menu (14–16), and
> the reconciliation's completed stamp shows the day of this run (28). The other 30 were
> identical and kept, among them the seven whose footer shows the version (01, 06–11): it
> already read v1.6.0. Five of the 30 (01, 07, 08, 10, 18) had lost their sRGB tag, so the same
> picture went in with it. The prose now points to *Settings → About* for the version, names the
> *Warn and confirm* mode in full, says that closing the books takes your password and also
> stops deletes, says what *As of* opens at under *Opening balances*, and finds the in-app
> guides under *Documentation* in the user menu.
> The version shows in the footer figures and in three places in the prose (the opening line,
> the *Register* section and the closing line). At the next release, retake those figures,
> change those lines and render again. Recapture per *Regenerating* below whenever you next
> revise a manual, so the images keep pace with the prose.
>
> History: 1.6.0-rc.1 (2026-12-22) replaced 17 figures, for the wizard's line for people who
> were invited, *Default tax codes*, **Webhooks** in the Settings menu, *Amounts include tax*
> and *organization* in place of *company*.

## getting-started/

**"LineLedger: Your First Month"** — a club treasurer's walkthrough (Edgemont Photo Club, an unincorporated association in BC): create the organization, membership level + member, dues invoice → cash receipt → bank deposit → January 31 reconciliation with a $2 service charge, then the month-end reports. Source `getting-started.md`, screenshots in `images/`, deliverable `lineledger-getting-started.pdf`.

## Regenerating

1. **Isolated DB** (keeps your dev data intact):
   `mysql -u root -e "CREATE DATABASE IF NOT EXISTS lineledger_manual"`
   `php artisan config:clear && DB_DATABASE=lineledger_manual php artisan migrate`
   (No `--seed` — zero users keeps `/register` open and the walkthrough authentic.) A throwaway
   SQLite file works too — `DB_CONNECTION=sqlite DB_DATABASE=/abs/path/manual.sqlite` on every
   command below; the 1.1.0, 1.2.0, 1.5.2 and 1.6.0 captures used one. Export the same `DB_*` variables in the
   shell you run `artisan`/`tinker` from, or those commands hit your dev database instead.
2. **Serve built assets**: `npm run build && DB_DATABASE=lineledger_manual php artisan serve --port=8080`
   No queue worker needed — every flow in the manual posts synchronously.
3. **Re-capture** with a headless browser at 1440×900 @2x, light mode, following the scenario
   values in the manual itself (all dates January 2026; statement ending balance $8.00; service
   charge $2.00 → 6010 Bank Charges). Number screenshots `01-…` to `34-…` as in `images/`.
   File numbers follow capture order, not figure numbers: `34-reports-hub.png` is Figure 29,
   and `29-…` through `33-…` are Figures 30–34. Figures 6, 9, 11, 12 and 17 are full-page
   captures, scaled to fit 2000 px on the long side (1440 px wide CSS, so 1954×2000, 1544×2000,
   2000×1579, 1428×2000, 2000×1871 in 1.6.0 — a pixel either way is normal). Figures 3 and 4
   are scrolled 34 px, and 14 is scrolled 74 px, so that the last line their text mentions stays in view; 18 is a clip of
   the member page header (1660×380, cropped from the 2x viewport at +880+40); every
   other figure is the 1440×900 viewport at 2x, so 2880×1800 with no downscaling.
4. **Render** with the gstack make-pdf binary (it is not on `PATH`), from
   `docs/manuals/getting-started/`:

   ```bash
   ~/.claude/skills/gstack/make-pdf/dist/pdf generate --style plain --cover --toc --no-confidential \
     --title "LineLedger: Your First Month" --author "LineLedger" --date "December 2026" --strict \
     getting-started.md lineledger-getting-started.pdf
   ```

   **`--style plain` is required.** make-pdf now defaults to `--style swiss`, which adds a
   2.6 in left field for sub-headings, black heading bars and red accents: the figures shrink
   to about 5 in and the manual drops to 47 pages. `plain` is the look the manual has always
   had (1 in margins, a 6.5 in column, 53 pages in 1.5.2 and 1.6.0). If the Aside render fails with
   *Browser protocol methods are private*, prefix the command with `GSTACK_SKIP_ASIDE=1` to
   render through gstack's own Chromium, as the 1.5.2 and 1.6.0 PDFs were.

   If gstack lives somewhere else, point `$MAKE_PDF_BIN` at the binary or run the `/make-pdf`
   skill, which resolves it for you. Add `--strict` to fail the build on a missing or misnamed
   screenshot instead of rendering a placeholder. Eyeball the two raw
   `<img style="max-height: 7.6in">` figures (9 and 12) in the output — they are the only
   hand-sized images.
5. **Verify** before shipping: reconciliation difference $0.00; balance sheet $8 / income statement $10 − $2 = $8 / cash flow +$8; `DB_DATABASE=lineledger_manual php artisan integrity:check` reports OK.

Gotchas learned the hard way:

- **Email verification comes before the wizard.** After *Create account* the app stops at
  `/email/verify`. With `MAIL_MAILER=log` the signed link lands in `storage/logs/laravel.log`
  — open it in the capture browser — or mark the user verified:
  `DB_DATABASE=lineledger_manual php artisan tinker --execute='App\Models\User::first()->markEmailAsVerified();'`.
  Then open `/`, not `/dashboard` (there is no such route — the dashboard is
  `{company}/dashboard`), to land in the wizard. The manual's *Verify your email address*
  section has no figure.
- **Never type a password into a figure.** Figure 1 shows the registration form with Name,
  Email and the terms box filled in and both password fields left blank. The 1.2.0, 1.5.2
  and 1.6.0 captures never submitted it: they shot the form while the database had zero users, then
  created Riley Park (riley.park@example.com, random password, `site_admin`, email verified,
  terms recorded via `App\Support\Legal\LegalDocuments::record()`) with `tinker`, and signed
  the capture browser in through a **scratch-only** `php -S` router. That router, kept outside
  the repo and never part of the app, serves `public/` like `artisan serve` and adds a
  `/__autologin?user=<email>&to=/path` route that calls `Auth::login()`, regenerates the
  session and stamps `auth.password_confirmed_at` (so `password.confirm` pages don't stop the
  run). The 1.5.2 router refuses unless the database is a SQLite file in a scratch directory;
  use it only against a throwaway database on 127.0.0.1. Serve it with
  `PHP_CLI_SERVER_WORKERS=4` (Livewire fires parallel requests), `QUEUE_CONNECTION=sync`,
  `MAIL_MAILER=log`, and **`TURNSTILE_ENABLED=false`** — with Turnstile on, figure 1 gains a
  challenge widget and the sign-in pages can't be passed headless.
- **No country banner on your own server.** The guest country-switcher banner ("Go to
  Canada / Stay here") renders only when the request host is one of the project's own hosted
  sites (`config('app.app_urls')`), so a local or self-hosted capture never shows it, and
  there is nothing to dismiss before figure 1. The auth pages do now carry an
  **English · Français** switcher above the footer; leave it on English.
- **Timezone label.** America/Vancouver is listed in the wizard (and settings) as
  *British Columbia (no DST)*; the browser's zone pre-selects it. Pick it explicitly if the
  capture browser runs in another zone.
- **Wizard defaults to undo.** Step 2 pre-selects *Non-profit corporation* (and shows the
  restricted-contributions question) — pick *Unincorporated association*. Step 3 keeps
  *Standardized accounts* (beside *Copy an existing organization* and *Start minimal*). Step 4
  pre-selects Employees, Fixed assets, Membership and Donations & grants — leave only Membership
  on; the nested *Payroll (Experimental)* switch under Employees starts off and stays off.
  Step 6 offers *Start fresh*, *Import from QuickBooks* and *Restore from a backup*; keep
  *Start fresh* and type 2026-01-01 over today's date.
  Step 5 for a BC organization has **two** switches, *I charge GST/HST* and *I charge PST*,
  both on by default — switch both off, or the chart gains sales-tax payable accounts and the
  28-account preview (figure 9) and Step 8 count change.
- Most date fields default to today, so backdate explicitly (wizard start date, the member's
  Joined and Term start, invoice date, receipt date, deposit date, and each report's As of or
  period dates). Two don't. The invoice **due date** starts at today + 30 days on
  a blank invoice, or at today + the level's terms on the *Bill dues now* draft (Due on receipt
  → today), and is recomputed from the payment terms only when you pick the customer or change
  the Terms field — changing the invoice date does **not** move it, so set the due date to
  2026-01-05 explicitly, as the manual does. The reconciliation's **statement date** defaults
  to the current month-end (or the month after the last completed statement), with the
  service-charge and interest dates following it — so set it to 2026-01-31 before touching
  anything else in the Begin dialog.
- **Expires must be typed.** The new-member form doesn't derive *Expires* from an annual level
  (Joined and Term start default to today; Expires stays blank) — type 2027-01-04. The contact
  "Country" field wants a 2-letter code (`CA`) — the field now says so itself.
- **Save & post on a receipt lands on the receipt**, not the invoice. Figure 22 is the
  invoice page reached from the receipt's INV-000001 link; it now has a *Payments* section
  listing REC-000001.
- A new deposit's receipt picker starts **unticked**. Tick REC-000001 before capturing figure 23,
  or the deposit total reads $0.00. The picker sorts and has an Export menu; leave the default
  sort for the capture.
- The bank register is **read-only**: no Clear all / Unclear all, no statement-balance or
  difference tiles, rows can't be ticked. Figure 24 is the two tiles (Ledger balance, Cleared
  balance) plus the deposit row, and a green tick only appears once the reconciliation clears it.
- **Reconcile flow.** Bank register → *Actions → Reconcile* opens the Reconcile page; its
  **Reconcile** button opens *Begin reconciliation* (the service-charge account pre-selects
  6010 Bank Charges, interest pre-selects 4900). *Reconcile now* returns to the Reconcile list
  ("Last reconciled on Jan 31, 2026" plus a toast), not to the record — open figure 28's
  *Bank reconciliation* page from the 2026-01-31 row. Its *Completed* stamp, like the dashboard
  chart's months in figure 11, shows the real capture date; the manual says so rather than
  pretending otherwise.
- Screenshot modals viewport-only (full-page makes them tiny).
- **Wait out success toasts.** *Post invoice* raises an "Invoice posted." toast in the
  bottom-right corner; figure 20 is shot after it fades (about six seconds). Figure 16 keeps its
  "Membership level saved." toast, as it always has.
- **Full-page captures of the app shell repeat or truncate.** With a fixed sidebar, a Chrome
  `captureBeyondViewport` screenshot tiles the viewport down the page, and gstack browse's
  full-page `screenshot` cuts the sidebar off at the first screen (losing the user menu at its
  foot). Resize the viewport to the page's `scrollHeight` instead — with gstack browse,
  `viewport 1440x<scrollHeight>` (a size-only change keeps the 2x scale and the page state;
  adding `--scale` recreates the browser context and drops both) — take
  `screenshot --viewport`, `sips -Z 2000` a copy, then `viewport 1440x900`.
- **Target `data-test` selectors.** Text selectors such as `button:has-text('Reconcile')` or
  an unnamed checkbox's snapshot ref often match several elements (the sidebar repeats page
  names) and the click silently does nothing. The wizard selects (`wizard-country`,
  `wizard-region`, …), the account, level, member, receipt and deposit forms
  (`receipt-pick-check`, …) and the register's `receive-payment-button` all carry `data-test`
  attributes; the reconciliation rows are `button[wire:click='toggleMark(<id>)']`.
- **Compare by eye, not by pixel count.** An AE/fuzz diff scores a 1 px layout shift about the
  same as a real content change (a filled-in field, a new sidebar entry). Put old and new side
  by side and look; replace a figure only when something visible differs.
- **Convert to sRGB before committing.** Aside's Chrome tags captures with the display's
  colour profile, so the teal accent looks washed out next to the older figures; gstack
  browse's headless captures come out untagged. Either way, run
  `sips --matchTo "/System/Library/ColorSync/Profiles/sRGB Profile.icc"` on each PNG (then
  `sips -Z 2000` for the full-page figures) so every committed figure carries the
  sRGB IEC61966-2.1 tag.
- The capture browser can drop its viewport and login after a long pause; re-set
  1440×900 @2x and log in again before carrying on.
