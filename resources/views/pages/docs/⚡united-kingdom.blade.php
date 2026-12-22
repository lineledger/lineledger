<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documentation — United Kingdom & VAT')] class extends Component {}; ?>

<section class="w-full p-6">
    <x-pages::docs.layout
        :heading="__('United Kingdom & VAT')"
        :subheading="__('Keep a UK or Isle of Man organization’s books in pounds, charge VAT, and work out the nine boxes of your VAT return.')"
    >
        <flux:text>
            {{ __('An organization created with the United Kingdom as its country is set up the way a British business expects: pounds sterling, an April year end, a British chart of accounts, HM Revenue & Customs as its VAT agency, and day-first dates on everything it prints. This page covers what is different from a Canadian or US organization. Everything else — invoicing, bills, banking, reports — works exactly as the rest of this documentation describes.') }}
        </flux:text>

        {{-- ───────────────────────── Set up ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Set up a UK organization') }}</flux:heading>
        <flux:text>
            {{ __('Choose United Kingdom as the Country on the first step of the setup wizard, then pick your Nation: England, Scotland, Wales, Northern Ireland, or the Isle of Man. The base currency fills in as pounds sterling and the fiscal year starts in April; change the month to your company’s accounting reference date if it differs. The Timezone comes from your browser rather than the country, so check that it reads London, Dublin, Lisbon. The country cannot be changed once the organization exists, so pick it carefully.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/united-kingdom/wizard-uk.png') }}"
            alt="{{ __('Step 1 of the setup wizard with United Kingdom chosen as the Country, England as the Nation, pounds sterling as the Base currency, London, Dublin, Lisbon as the Timezone, and April as the Fiscal year start month') }}"
            caption="{{ __('Step 1 of the wizard for a UK organization. Pounds sterling and an April year start are filled in for you.') }}"
        />

        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('The organization types use UK names: Sole trader, Partnership / LLP, Limited company (Ltd), Non-profit, and Other / None. Non-profit then asks for an Unincorporated association or a Non-profit corporation. Registered charity is a Canadian (CRA) structure and is not offered, so a UK charity can keep its books as a non-profit but cannot issue Gift Aid or other donation receipts from LineLedger.') }}</li>
            <li>{{ __('A limited company or an LLP is asked for its Company number — the Companies House number, or the Isle of Man Companies Registry number. It is optional, and you can add or change it later on the organization’s edit page. A number of up to seven digits is padded with leading zeros to the usual eight (12345 becomes 00012345); a number with a prefix, such as SC123456, is kept as typed, in capitals and without spaces.') }}</li>
            <li>{{ __('The sales tax step asks Are you VAT-registered? Switch on I’m VAT-registered and charge VAT to add a VAT Payable account, HM Revenue & Customs as your VAT agency, and four tax codes: VAT (Standard VAT, 20%), VAT-R (Reduced VAT, 5%), ZR (Zero-rated, 0%), and EX (Exempt). Leave it off if you are not registered.') }}</li>
            <li>{{ __('Equity follows the organization type — a limited company gets 3100 Ordinary Shares — and the bank account is named Current Account. The starting payment methods are Cash, Cheque, BACS, Faster Payments, Direct Debit, Wire, and Credit card.') }}</li>
        </ul>

        <x-docs.callout type="note" heading="{{ __('The Isle of Man') }}">
            {{ __('Isle of Man businesses are inside the UK VAT area, but their VAT is run by the Isle of Man Customs and Excise Division. Pick Isle of Man as the Nation and the VAT agency is named Isle of Man Customs and Excise instead of HM Revenue & Customs. Moving an existing organization onto or off the island in its settings renames the agency to match, unless you have renamed it yourself.') }}
        </x-docs.callout>

        {{-- ───────────────────────── VAT numbers ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Your VAT number') }}</flux:heading>
        <flux:text>
            {{ __('The VAT registration number is entered on the wizard’s VAT step or later under Settings → Invoices, and is checked for the shape HMRC issues: GB followed by 9 digits, or 12 for a branch or group member, or GBGD or GBHA followed by 3 digits for a government department or health authority. Northern Ireland traders can enter an XI number. Spaces, dots, and dashes are dropped and a bare 9- or 12-digit number gets its GB prefix, so 123 4567 89 is stored as GB123456789. A number that does not fit is refused when you save.') }}
        </flux:text>

        {{-- ───────────────────────── Documents ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Invoices and other forms') }}</flux:heading>
        <flux:text>
            {{ __('A UK organization’s printed forms — invoices, estimates, credit memos, sales orders, receipts, statements, bills, purchase orders, vendor credits, and bill payments — write dates day first, so 04/03/2026 is 4 March, and show amounts with the document’s own currency symbol: £ on a sterling invoice, € on one in euros. The footer prints the VAT number as VAT No. (when Show tax number on invoices is on in Settings → Invoices) and, beneath it, the Company number whenever one is on file. They print on A4 unless you pick another Paper size under Settings → Organizations.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/united-kingdom/invoice-uk.png') }}"
            alt="{{ __('A UK invoice PDF with amounts in pounds, a 20% VAT line, day-first invoice and due dates, and the VAT No. and Company number in the footer') }}"
            caption="{{ __('An invoice from Thames Valley Trading Ltd. Dates are day first, amounts are in pounds, and the VAT and company numbers print in the footer.') }}"
        />

        {{-- ───────────────────────── VAT Return report ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('The VAT Return report') }}</flux:heading>
        <flux:text>
            {{ __('Reports → All Reports → VAT Return (under Sales Tax) works out the nine boxes of an HMRC VAT return from your books. It opens on the last complete calendar quarter; the Quarter menu offers Last quarter and This quarter, and the Start and End dates take any other period — type them in if your VAT quarters do not follow the calendar. With more than one VAT agency, an Agency list picks which one. CSV downloads the boxes.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/united-kingdom/vat-return.png') }}"
            alt="{{ __('The VAT Return report showing Boxes 1 to 9 with their descriptions and amounts, Boxes 3 and 5 in bold, the Start and End dates, the Quarter menu, and the CSV button') }}"
            caption="{{ __('The VAT Return report for a quarter. Boxes 1 to 5 carry pence; Boxes 6 to 9 are whole pounds.') }}"
        />

        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Box 1, VAT due on sales, and Box 4, VAT reclaimed on purchases, are the same figures a tax return for the period shows as Collected and Paid (Input VAT). They come from the VAT Payable account in the ledger, so VAT keyed in a journal entry counts too.') }}</li>
            <li>{{ __('Box 3 is Box 1 plus Box 2, and Box 5 is Box 3 less Box 4. When Box 4 is larger, Box 5 reads Net VAT to be reclaimed from HMRC and the line beneath the table says the agency owes you.') }}</li>
            <li>{{ __('Box 6 is the value before VAT of your sales — invoices and sales receipts less credit memos — and Box 7 of your purchases — bills, expenses, and cheques less vendor credits. Only lines coded to one of the agency’s tax codes count, including zero-rated and exempt ones; a line with no tax code is treated as outside the scope of VAT and left out, as are opening-balance documents. Amounts are in pounds, converted at each document’s own rate, with the pence dropped as HMRC asks.') }}</li>
            <li>{{ __('Boxes 2, 8, and 9 cover Northern Ireland’s trade in goods with the EU, which the books do not separate, so they always show zero. Fill them in when you file if they apply to you.') }}</li>
            <li>{{ __('A voided document counts where the ledger puts it: in its own period, and again — taken off — in the period of its reversing entry.') }}</li>
        </ul>

        <flux:text>
            {{ __('These are the normal VAT rules. When the agency is on HMRC’s Flat Rate Scheme, Boxes 1, 4, 6, and 7 are worked out the scheme’s way instead — see') }}
            <a class="underline" href="#flat-rate-scheme">{{ __('Flat Rate Scheme') }}</a>
            {{ __('further down this page.') }}
        </flux:text>

        <x-docs.callout type="warning" heading="{{ __('LineLedger does not file with HMRC') }}">
            {{ __('Nothing is submitted to HMRC. Copy the boxes into Making Tax Digital–compatible software to file, and check them there. The Flat Rate Scheme is worked out once you turn it on for your VAT agency; cash accounting and the reverse charge are not worked out.') }}
        </x-docs.callout>

        {{-- ───────────────────────── UK tax returns ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Filing a UK VAT return') }}</flux:heading>
        <flux:text>
            {{ __('To review the transactions behind the boxes, leave some out, or add adjustments, file a tax return for the quarter as described in') }}
            <a class="underline" href="{{ route('docs.tax-returns') }}" wire:navigate>{{ __('Tax returns') }}</a>{{ __('. A UK return’s page adds a VAT return (nine boxes) panel under the tiles. On a draft it is worked out live and follows every line you leave out — a document left out comes off Boxes 6 and 7 as well as Box 1 or Box 4. An Other adjustment has no box of its own, so it goes where HMRC puts small corrections: an increase in what you owe in Box 1, a decrease in Box 4. Box 5 therefore always equals the return’s Net owing.') }}
        </flux:text>
        <flux:text>
            {{ __('Filing freezes the nine boxes with the rest of the snapshot, and the panel then reads As filed. They no longer change if a document in the period is edited later, so the return keeps showing what you sent HMRC.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/united-kingdom/tax-return-filed.png') }}"
            alt="{{ __('A filed UK tax return showing the Collected, Paid (Input VAT), Adjustments, and Net owing tiles above the VAT return (nine boxes) panel marked As filed') }}"
            caption="{{ __('A filed UK return. The nine boxes are frozen at filing, beside the usual tiles and snapshot.') }}"
        />

        <flux:text>
            {{ __('Deadlines can remind you of each quarter’s VAT return and payment, as well as Corporation Tax, Companies House and Self Assessment dates: open Deadlines and select Add suggested deadlines. See') }}
            <a class="underline" href="{{ route('docs.deadlines') }}" wire:navigate>{{ __('Deadlines') }}</a>{{ __('.') }}
        </flux:text>

        {{-- ───────────────────────── Flat Rate Scheme ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8" id="flat-rate-scheme">{{ __('Flat Rate Scheme') }}</flux:heading>
        <flux:text>
            {{ __('A business on HMRC’s Flat Rate Scheme still charges VAT on its invoices at the usual rates, but it owes HMRC a flat percentage of its turnover including VAT and does not reclaim the VAT on most of its purchases. Turn the scheme on for your VAT agency and the VAT Return report, your tax returns, and the journal entry that filing posts all follow it. Take a quarter with one invoice for £10,000 plus £2,000 VAT: the turnover including VAT is £12,000, so at a flat rate of 16.5% you owe £1,980, and the £20 you keep is income.') }}
        </flux:text>
        <flux:text>
            {{ __('The rules followed are the ones HMRC publishes in') }}
            <a class="underline" href="https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2" target="_blank" rel="noopener">Flat Rate Scheme for small businesses (VAT Notice 733)</a>
            {{ __('and') }}
            <a class="underline" href="https://www.gov.uk/guidance/how-to-fill-in-and-submit-your-vat-return-vat-notice-70012" target="_blank" rel="noopener">How to fill in and submit your VAT Return (VAT Notice 700/12)</a>{{ __('. The accounting follows HMRC’s Business Income Manual at BIM31585. LineLedger does not decide whether you may use the scheme or which flat rate is yours — confirm both with HMRC or your accountant.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Turn the scheme on') }}</flux:heading>
        <p><strong>{{ __('To put a VAT agency on the scheme:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Settings → Lists → Tax codes and, in the Tax agencies section, select the pencil beside your VAT agency.') }}</li>
            <li>{{ __('Switch on Flat Rate Scheme. One rate appears, filled in at 16.5% — the rate for a limited cost business.') }}</li>
            <li>{{ __('Under From, enter the day you joined the scheme, and change Flat rate (%) to your own rate if it is not 16.5%. A rate takes up to two decimals.') }}</li>
            <li>{{ __('For each change of rate, select Add a rate change and enter the new rate with the day it starts. In your first year as a VAT-registered business HMRC takes one percentage point off your flat rate, so 16.5% becomes 15.5%: enter the reduced rate from the day you joined and your full rate from the day the reduction ends.') }}</li>
            <li>{{ __('Leave Left the scheme on (optional) blank while you are on the scheme. Once you leave, enter the first day you are back under the normal VAT rules.') }}</li>
            <li>{{ __('Pick a Flat rate income account and an Irrecoverable VAT account, or leave both on “Create a new account automatically”. Left alone, an income account named Flat Rate Scheme VAT Adjustment and an expense account named Irrecoverable VAT are used, and added to your chart of accounts if it does not have them yet.') }}</li>
            <li>{{ __('Select Save. While the agency is on the scheme, the Tax agencies table shows a Flat Rate Scheme badge beside it with the rate in force today.') }}</li>
        </ol>

        <x-docs.callout type="warning" heading="{{ __('Leaving the scheme is not switching it off') }}">
            {{ __('Switching Flat Rate Scheme off clears the rates and both accounts from the agency, so every period that is not yet filed is worked out under the normal rules again. When you leave the scheme, keep the switch on and fill in Left the scheme on instead: earlier periods stay under the scheme, and a period that holds the date is split at it. A filed return keeps the figures it was filed with either way.') }}
        </x-docs.callout>

        <flux:heading size="md" class="mt-6">{{ __('What the boxes show') }}</flux:heading>
        <flux:text>
            {{ __('Each day of a VAT period is either on the scheme at one flat rate, or off it. A period that holds a change of rate, the day you joined, or the day you left is worked out in parts, one for each run of days, and the parts are added together. Days off the scheme follow the normal rules set out under The VAT Return report.') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Flat rate turnover is every sale coded to one of the agency’s VAT codes — standard, reduced, zero-rated, or exempt — at its value including VAT: invoices and sales receipts less credit memos, counted on the document’s own date, which is HMRC’s basic turnover method. A line with no tax code is treated as outside the scope of VAT and left out.') }}</li>
            <li>{{ __('The flat rate VAT is that turnover multiplied by your flat rate, rounded to the nearest penny.') }}</li>
            <li>{{ __('Box 1 is the flat rate VAT, in place of the VAT you charged, plus any VAT accounted for outside the scheme, which is due in full.') }}</li>
            <li>{{ __('Box 4 holds only the input VAT you reclaim outside the scheme, and Box 7 only the value before VAT of those purchases. Everything else you buy stays out of both.') }}</li>
            <li>{{ __('Box 6 is your flat rate turnover including VAT, plus the value before VAT of any sales outside the scheme.') }}</li>
            <li>{{ __('Boxes 2, 8, and 9 still show zero, Box 3 is still Box 1 plus Box 2, and Box 5 still equals the return’s Net owing.') }}</li>
        </ul>
        <flux:text>
            {{ __('The VAT Return report shows the working in a Flat Rate Scheme panel under the boxes: each run of days with its Turnover including VAT, Flat rate, and Flat rate VAT, then the Effect on the net owing — the flat rate VAT, less the VAT charged on sales in the scheme, plus the input VAT not reclaimed. A tax return for the period shows the same panel, and a Flat Rate Scheme tile between Adjustments and Net owing. Collected and Paid (Input VAT) stay the VAT recorded in your books; the tile is what the scheme adds to them, or takes off, to reach the Net owing. The Reconciliation carries a Flat Rate Scheme row too, so the scheme leaves its Difference unchanged.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('What filing posts') }}</flux:heading>
        <flux:text>
            {{ __('Filing a return under the scheme brings your books into line with it. One journal entry, dated the last day of the period, carries the scheme’s effect together with any adjustments coded to other accounts:') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('The flat rate VAT less the VAT you charged on sales in the scheme goes to the Flat rate income account. In the example above the flat rate VAT is £20 less than the VAT charged, so the entry debits VAT Payable £20 and credits Flat Rate Scheme VAT Adjustment £20. When the flat rate VAT is the larger figure, the entry runs the other way.') }}</li>
            <li>{{ __('The input VAT you do not reclaim goes to the Irrecoverable VAT account: a debit there and a credit to VAT Payable.') }}</li>
        </ul>
        <flux:text>
            {{ __('VAT Payable then ends the period at the return’s Net owing — Box 5 — and Record payment clears it as usual. Your income comes to your sales including VAT less the flat rate VAT, and the VAT you could not reclaim is an expense: the treatment set out in VAT Notice 733 and in the Business Income Manual at BIM31585. On a draft the panel lists these lines under Filing will post; on a filed return it reads Posted on filing and links to the entry. Voiding the return reverses the entry.') }}
        </flux:text>
        <flux:text>
            {{ __('Filing also freezes the calculation on the return, beside the nine boxes: each run of days with its turnover, flat rate, and flat rate VAT. VAT Notice 733 asks you to keep a record of that calculation. A return under the scheme will not file while the agency has no Flat rate income account or Irrecoverable VAT account, and its entry is refused like any other when the last day of the period is on or before your closing date.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Capital goods and VAT outside the scheme') }}</flux:heading>
        <flux:text>
            {{ __('The scheme’s defaults are the cautious ones: the VAT on every invoice, sales receipt, and credit memo is replaced by the flat rate, and no input VAT is reclaimed. VAT Notice 733 accounts for capital goods outside the scheme, under the normal rules, and you mark them on the tax return. When any day of its period is on the scheme, each line in the Preview has an Outside the scheme checkbox beside Include.') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('A single purchase of capital goods costing £2,000 or more including VAT. Tick it and its VAT is reclaimed in Box 4, with its value before VAT in Box 7, instead of going to Irrecoverable VAT. When a bill, expense, or cheque you tick comes to less than £2,000 including VAT, the form lists it in a warning, and still lets you file.') }}</li>
            <li>{{ __('The sale of capital goods whose VAT you reclaimed that way. Tick it and its VAT is due in full in Box 1, its value before VAT goes in Box 6, and it stays out of your flat rate turnover.') }}</li>
        </ul>
        <flux:text>
            {{ __('A tick covers the whole document — one document is never part in and part out of the scheme — and is saved with the draft. A line dated on a day off the scheme has a dash in place of the checkbox, because the normal rules already apply to it. On the return’s page every line outside the scheme carries an Outside the scheme badge, before and after filing. The VAT Return report has no ticks: it shows the period with nothing taken outside the scheme, so start a tax return to account for capital goods. If you edit a ticked document while the return is still a draft, the ledger replaces its VAT line and the tick is lost, just as an unchecked Include is — tick it again before you file.') }}
        </flux:text>
        <flux:text>
            {{ __('Voiding a transaction follows what was done with the transaction itself. When an earlier, filed return accounted for it outside the scheme, its void is outside the scheme too: the VAT you reclaimed is paid back through Box 4, or the VAT you paid in full comes off Box 1, and the checkbox is ticked and cannot be changed. A void in the same period as its transaction moves with the transaction’s tick, and any other void is in the scheme unless you tick it. A vendor credit or credit memo carries no link to the bill or invoice it corrects, so tick it yourself when that document was outside the scheme; left unticked, the credit is treated in the scheme and the VAT reclaimed, or paid in full, is not taken back.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Manual journal entries') }}</flux:heading>
        <flux:text>
            {{ __('VAT keyed straight to the VAT Payable account in a journal entry has no sales document behind it, so there is no turnover to apply the flat rate to. A credit there — VAT you owe — is always outside the scheme and due in full in Box 1: its checkbox is ticked and cannot be changed. A debit — VAT to reclaim — is treated like any other input VAT: not reclaimed, and moved to Irrecoverable VAT when you file, unless you tick it.') }}
        </flux:text>
        <flux:text>
            {{ __('Voiding such an entry writes the opposite line, and that line is treated like the one it undoes. A voided credit comes off Box 1 in full. A voided debit takes the input VAT back: out of Irrecoverable VAT when it was not reclaimed, or out of Box 4 when a filed return reclaimed it. On the same return the two lines cancel out.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('What the scheme does not work out') }}</flux:heading>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Whether you may join or must leave the scheme, and your flat rate. Relevant goods are not tracked, so LineLedger cannot test whether you are a limited cost business.') }}</li>
            <li>{{ __('The cash-based and retailer’s turnover methods. Turnover is always counted on the invoice date.') }}</li>
            <li>{{ __('Bad debt relief, VAT you paid before you registered, and the stock adjustment on leaving the scheme. Add each to the return as an adjustment.') }}</li>
            <li>{{ __('A document that is partly in and partly out of the scheme, and a zero-rated or exempt sale of capital goods: it posts no VAT line, so there is nothing to tick and it stays in your flat rate turnover. Use an adjustment for either.') }}</li>
            <li>{{ __('A void dated across a change of flat rate, or across the day you joined or left the scheme. Every line is treated by its own date, so the void comes off under the rules of the day it is dated, not those of the transaction it undoes: a sale made on the scheme and voided after you left comes off Box 1 at the full VAT charged, though only the flat rate was paid on it. Correct the difference with an adjustment on the return.') }}</li>
            <li>{{ __('The Sales Tax report. It still shows the VAT recorded in your books, collected less paid, on screen and in its downloads; a note on the page names the agencies on the scheme and links to the VAT Return for the figure to pay.') }}</li>
            <li>{{ __('Boxes 2, 8, and 9, the reverse charge, and submission to HMRC, as for any UK organization.') }}</li>
        </ul>
        <flux:text>
            {{ __('The Sales tax to set aside insight uses the VAT owed under the scheme, and integrations can set the scheme up, tick lines outside it, and read the frozen calculation through the API — see') }}
            <a class="underline" href="{{ route('docs.api') }}" wire:navigate>{{ __('API') }}</a>{{ __('.') }}
        </flux:text>

        {{-- ───────────────────────── Statutory accounts ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Statutory accounts') }}</flux:heading>
        <flux:text>
            {{ __('Reports → Accountant & Taxes → Statutory Accounts produces the year-end accounts a small company files, as one PDF laid out the way an accountant presents them: a cover, company information and contents, then numbered pages with the directors’ report, the primary statements and the notes, each with the prior year alongside. Download it as a PDF to file, or as a Word document to edit the wording first — the Word version has the same layout, and its page numbers and contents page are live fields that Word updates when the file opens. Choose the framework at the top: FRS 102 Section 1A (small entities) gives the Statement of Comprehensive Income, Statement of Financial Position, Statement of Changes in Equity and full notes; FRS 105 (micro-entities) gives the shorter balance sheet, an optional profit and loss account and the three notes a micro-entity discloses. The documents are always in English, whatever language you use LineLedger in, because Companies House takes accounts in English, and always on A4, whatever Paper size the organization’s other PDFs use.') }}
        </flux:text>
        <flux:text>
            {{ __('The period is a pair of dates rather than the fiscal-year setting, so a year ending on 5 April works as well as one ending on 31 March: set the year-end day and month once on the Company details tab, and Last year end picks the most recent completed year. The summary on the Accounts tab runs from the year you pick to the latest completed one, a column per year, so you can see the trend at a glance; the documents themselves always show the year you picked with its comparative. Every figure is worked to the penny and then each line is rounded to the pound on its own, with totals adding up the rounded lines; retained earnings is the balancing figure, so the balance sheet always balances. Each balance sheet is shown exactly as it rounds, so last year’s column matches last year’s accounts; the pound or two that rounding leaves between two balance sheets is taken up on the year’s largest expense line, so the change in equity reconciles.') }}
        </flux:text>
        <flux:text>
            {{ __('The Account mapping tab shows the line every account presents on. Each account starts on a sensible default worked out from its type and name — a dividend account is shown as a distribution in the change in equity rather than as an expense, a depreciation account as the year’s charge, a director’s loan as a creditor — and you can move any account to another line. The caption groups accounts within a line: accounts sharing a caption are added together on the income statement, in the debtors and creditors notes, and as one asset class in the tangible fixed assets note. An overdrawn bank account is shown as an overdraft under creditors, not netted against your other bank accounts, unless you give them the same caption.') }}
        </flux:text>
        <flux:text>
            {{ __('The Company details tab holds what the accounts say beyond the numbers: the legislation they are prepared under (UK Companies Act 2006 with the section 477 audit-exemption statements, or the Isle of Man Companies Acts), the company number and registered office, directors and their shareholdings, the secretary, principal activity, depreciation rates, the text of the taxation, related-party and other notes, the approval date and who signs. Changing the account mapping needs Modify on Chart of accounts, and saving the company details Modify on Organization and financial reports as well as access to Accounting; anyone who can view Organization and financial reports can view and download the accounts.') }}
        </flux:text>
        <x-docs.callout type="note" heading="{{ __('Fixed asset notes') }}">
            {{ __('The tangible fixed assets note reads cost and accumulated depreciation from separate accounts for each asset class. An asset class kept net in a single account still shows the right net book value, additions and charge, but its cost and depreciation brought forward restart each year — split it into cost and depreciation accounts for a complete note.') }}
        </x-docs.callout>
        <x-docs.callout type="warning" heading="{{ __('LineLedger does not file accounts') }}">
            {{ __('Download the PDF and file it with Companies House or the Isle of Man Companies Registry yourself, or hand it to your accountant. LineLedger does not produce iXBRL or a CT600 corporation tax return.') }}
        </x-docs.callout>

        {{-- ───────────────────────── Not available ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('What is not available for UK organizations') }}</flux:heading>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Payroll. The payroll engine is built on Canadian rules, so the Payroll switch is not offered; run UK payroll in other software and post its totals with a journal entry.') }}</li>
            <li>{{ __('Gift Aid and charity donation receipts — see Set up a UK organization above.') }}</li>
            <li>{{ __('Making Tax Digital submission, and the VAT special schemes other than the Flat Rate Scheme.') }}</li>
            <li>{{ __('Online filing of statutory accounts (iXBRL) and the CT600 corporation tax return.') }}</li>
            <li>{{ __('Settings → Tax & filing and the CRA income-tax reports, which are for Canadian organizations.') }}</li>
        </ul>

        <flux:text>
            {{ __('Running your own LineLedger server for UK customers? APP_REGION and the .uk host settings are covered on') }}
            <a class="underline" href="{{ route('docs.self-hosting') }}" wire:navigate>{{ __('Self-hosting & upgrades') }}</a>{{ __('.') }}
        </flux:text>
    </x-pages::docs.layout>
</section>
