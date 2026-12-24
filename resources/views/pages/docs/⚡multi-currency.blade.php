<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documentation — Multi-currency')] class extends Component {}; ?>

<section class="w-full p-6">
    <x-pages::docs.layout
        :heading="__('Multi-currency')"
        :subheading="__('Invoice and pay customers and vendors in foreign currencies while your books stay in one.')"
    >
        <flux:text>
            {{ __('Multi-currency lets you trade with customers and vendors in other currencies while keeping a single set of books. Your organization has one home currency — the currency your financial statements are always expressed in — and you enable the foreign currencies you deal in alongside it. Our sample business, Demo Company Inc., keeps its books in CAD with USD enabled and a US customer, Stateside Imports (USD), to bill in dollars.') }}
        </flux:text>

        <flux:heading size="lg" class="mt-8">{{ __('How multi-currency works') }}</flux:heading>
        <flux:text>
            {{ __('Every journal entry is posted in home-currency amounts, so the ledger and every report always balance in one currency. When a transaction is in a foreign currency, the app also stores the foreign amount and the exchange rate it used, as a memo alongside the home figures. Reports read the home amounts; the foreign detail is there for reference and for revaluation.') }}
        </flux:text>

        <flux:text>
            {{ __('Each customer or vendor transacts in one declared currency. All of their invoices, bills, and payments use it, and the app keeps separate receivable and payable control accounts per currency so foreign balances stay visible. Bank and credit-card accounts can be denominated in a foreign currency too, and the cheques, expenses, and deposits that move through them take that currency.') }}
            {{ __('An invoice, bill, credit memo, vendor credit or payment stays in the currency it was entered in, so it can’t be moved to a customer or vendor who uses another one: enter it again for them.') }}
            {{ __('A payment only pays invoices and bills in its own currency. An earlier version could leave one in another currency than its customer or vendor uses: Receive payment and Pay bills leave it out and say why. Void it and enter it again for somebody who uses its currency. A payment already applied to one stays as it is, and can still be voided or deleted.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('Three things that lock') }}">
            {{ __('Your home currency is set when you create the organization, and Settings → Currencies treats it as fixed. The Currency box on Settings → Organizations still lets you pick another two-decimal currency (the Japanese yen and other currencies without cents aren’t offered), but changing it converts nothing — every posted amount keeps the value it was booked at — so leave it alone once the books have any activity. A customer’s or vendor’s currency locks once they have an invoice, bill, credit, receipt, or payment on the books. And a bank or credit-card account’s currency is fixed once the account has activity. Set all three up correctly from the start.') }}
            {{ __('An organization that already kept its books in a currency without cents, such as the yen, before that rule keeps it and can still save its other settings, but it cannot enable foreign currencies or take card payments, and an organization backup from it cannot be restored.') }}
        </x-docs.callout>

        {{-- ──────────────────────── Enable a currency ──────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Enable a currency') }}</flux:heading>
        <flux:text>
            {{ __('Settings → Currencies is where you enable the currencies you trade in. The page shows your home currency and lists each foreign currency you have turned on, with the codes of the receivable (AR control) and payable (AP control) accounts it uses and whether it is Active.') }}
        </flux:text>

        <p><strong>{{ __('To enable a foreign currency:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Settings and select Currencies.') }}</li>
            <li>{{ __('Under Add a currency, choose the currency from the list.') }}</li>
            <li>{{ __('Select Enable. The app creates its AR and AP control accounts automatically — for example, "Accounts Receivable (USD)" and "Accounts Payable (USD)" — and the Exchange rates and Period-end revaluation sections appear below.') }}</li>
        </ol>
        <flux:text>
            {{ __('Once enabled, a currency appears under Foreign currencies with an Active badge. Select Deactivate to stop offering it on new contacts and accounts; existing transactions are unaffected, and the row stays listed with an Inactive badge. Select Reactivate on that row to turn it back on with the same AR and AP control accounts it had before — no new accounts are created. The list offers the major two-decimal currencies — USD, EUR, GBP, AUD, and the like. Currencies with no decimals or three, such as the Japanese yen, cannot be enabled yet.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('Two accounts appear the first time') }}">
            {{ __('The very first time you enable any foreign currency, the app also creates two Other Expense accounts: Exchange Gain or Loss (for realized differences when a foreign invoice or bill settles) and Unrealized Gain or Loss (for period-end revaluation), numbered 7990 and 7991 unless those codes are already taken. Single-currency organizations never see this clutter, and you will not have to create either account by hand.') }}
        </x-docs.callout>

        <x-docs.figure
            src="{{ asset('docs/screenshots/multi-currency/currencies.png') }}"
            alt="{{ __('The Settings → Currencies page showing CAD as the home currency, USD listed under Foreign currencies with its AR control and AP control account codes and an Active badge, the Add a currency selector, and the Exchange rates and Period-end revaluation sections below') }}"
            caption="{{ __('Settings → Currencies. Demo Company Inc. keeps its home currency in CAD with USD enabled and Active. The Exchange rates and Period-end revaluation sections appear once a foreign currency is on.') }}"
        />

        <flux:heading size="md" class="mt-6">{{ __('Set a customer’s or vendor’s currency') }}</flux:heading>
        <flux:text>
            {{ __('The Currency box on the customer form (on the Payment & billing tab, shown once a foreign currency is enabled) and on the vendor form lists your home currency plus every active foreign currency. Leave it on the home currency unless that contact bills or pays in another one. Once the contact has an invoice, bill, credit memo, vendor credit, receipt, or payment — draft or posted — the box is greyed out. The customer form explains “Currency is locked once the customer has transactions.”; the vendor form’s note reads “Currency is locked once a vendor has posted transactions.”, though a draft locks it just the same. Two customers, or two vendors, can only be merged when they share a currency. See') }}
            <a class="underline" href="{{ route('docs.customers') }}" wire:navigate>{{ __('Customers') }}</a>
            {{ __('and') }}
            <a class="underline" href="{{ route('docs.vendors') }}" wire:navigate>{{ __('Vendors') }}</a>{{ __('.') }}
        </flux:text>

        {{-- ──────────────── Foreign bank and credit-card accounts ──────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Foreign bank and credit-card accounts') }}</flux:heading>
        <flux:text>
            {{ __('A US-dollar chequing account or a credit card billed in euros needs its own account in your chart, denominated in that currency. Once a foreign currency is enabled, the account dialog offers a Currency box for Bank and Credit Card accounts only; every other account stays in your home currency.') }}
        </flux:text>

        <p><strong>{{ __('To add a foreign bank or credit-card account:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Accounting → Chart of Accounts and select New account.') }}</li>
            <li>{{ __('Enter the Code and Name, and choose a Bank or Credit Card Type. A Currency box appears, set to your home currency — pick the foreign currency instead.') }}</li>
            <li>{{ __('Leave the opening balance blank. A foreign-currency account can’t take an opening balance here, but the Opening balance (optional) box may stay on screen after you pick the currency — it only gives way to a note saying so once the dialog refreshes. Anything you type in it is discarded when you save. Record the starting balance with a journal entry at the correct exchange rate instead.') }}</li>
            <li>{{ __('Select Save.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/multi-currency/account-currency.png') }}"
            alt="{{ __('The New account dialog on the Chart of Accounts with a Bank type chosen, the Currency box set to USD with its “Foreign-denominated Bank / Credit Card account. Fixed once it has activity.” note, and the foreign-currency opening-balance note in place of the Opening balance box') }}"
            caption="{{ __('The New account dialog for a foreign bank account. The Currency box appears only for Bank and Credit Card types, and a foreign account cannot take an opening balance here.') }}"
        />

        <flux:text>
            {{ __('The account’s currency is fixed once it has activity — the box is greyed out on Edit after that. Turn on the Currency column from the column menu on the Chart of Accounts to see each account’s currency at a glance. Cheques and expenses paid from a foreign account, and deposits into one, are converted at the rate on their date exactly like a foreign invoice (see Foreign documents below). To move money between a foreign account and a home one, use a transfer: the form asks for the Amount sent and the Amount received and books any difference to Exchange Gain or Loss — see') }}
            <a class="underline" href="{{ route('docs.banking') }}" wire:navigate>{{ __('Banking') }}</a>{{ __('.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Journal entries on a foreign account') }}</flux:heading>
        <flux:text>
            {{ __('A journal entry line on a foreign-currency account — a foreign bank or credit-card account, or a currency’s receivable or payable account — is entered in that account’s currency. Choose the account and a row opens under the line with the Debit and Credit in that currency, such as Debit (USD), and an Exchange rate filled in with the rate in force on the entry date: the rate a foreign document dated that day would lock. The line’s own Debit and Credit then show the home-currency equivalent, read-only, and those home amounts are what has to balance. If your bank used another rate, type it instead. A filled-in rate follows the Date if you change it; a rate you type, or one already saved with the entry, stays put.') }}
        </flux:text>

        <p><strong>{{ __('To record a foreign account’s opening balance:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Accounting → Journal, select New entry, and set the Date to the day the balance was carried over.') }}</li>
            <li>{{ __('On the first line, choose the foreign account — USD Chequing, say — and type its balance under Debit (USD), for example 10,000.00. Check the Exchange rate; at 1.35 the line shows 13,500.00 as its home equivalent.') }}</li>
            <li>{{ __('On the second line, choose Opening Balance Equity and type the same home amount, 13,500.00, under Credit.') }}</li>
            <li>{{ __('Select Post entry. The account now holds 10,000.00 USD, carried at 13,500.00 CAD, and period-end revaluation restates exactly those 10,000.00 USD.') }}</li>
        </ol>

        <x-docs.callout type="note" heading="{{ __('The foreign amount stays with the line') }}">
            {{ __('Each line keeps its foreign amount and rate. The entry’s page shows them under the account, editing the entry shows them as saved, and saving it unchanged leaves them exactly as they were. Rounding each converted line to the cent can leave an entry that balances in the foreign currency a cent out in home currency; when it does, the cent goes onto the largest converted line, as on a foreign document. A journal entry template or recurring schedule holds home amounts only, so a line from one on a foreign account works its foreign amount out at the entry date’s rate — check it before you post.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('To write off part of a foreign invoice with a journal entry, credit the currency’s receivable account in that currency at the invoice’s own rate, the one beside Home equivalent on the invoice, so the receivable comes off at the value it was booked at. The customer’s balance in their currency drops by the amount written off, and Close settled balance on the invoice can then close it. A payable works the same way against a bill.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('One person edits a record at a time') }}">
            {{ __('If a teammate already has an account, customer, vendor, or transfer open for editing, you see who is editing instead of the form, and anyone whose role can take over edit locks (Full Access, or the Owner) can take over. See') }}
            <a class="underline" href="{{ route('docs.settings') }}" wire:navigate>{{ __('Settings → Edit locks') }}</a>
            {{ __('for how a lock is held and released.') }}
        </x-docs.callout>

        {{-- ──────────────────────── Exchange rates ──────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Set an exchange rate') }}</flux:heading>
        <flux:text>
            {{ __('Rates are expressed as home-currency units per one foreign unit — so a USD rate of 1.35 means one US dollar is worth 1.35 Canadian dollars. Daily rates are fetched automatically each morning, but you can enter a rate by hand for a specific date, and your manual rate always wins over the fetched one.') }}
        </flux:text>

        <flux:text>
            {{ __('When the app needs a rate for a date, it looks in this order: your manual rate for that date (or the most recent one before it), then the daily fetched rate on or before that date, then a one-time fetch for that exact date. Fetched rates come from a free European Central Bank feed (Frankfurter), which publishes on weekdays only and serves the last published rate on weekends and holidays. If you self-host, the morning fetch is one of the scheduled jobs your operator sets up — see') }}
            <a class="underline" href="{{ route('docs.self-hosting') }}" wire:navigate>{{ __('Self-hosting') }}</a>{{ __('.') }}
        </flux:text>

        <p><strong>{{ __('To enter a rate by hand:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('On Settings → Currencies, find the Exchange rates section.') }}</li>
            <li>{{ __('Choose the Currency, enter the Rate, and pick the Date it applies to (it defaults to today).') }}</li>
            <li>{{ __('Select Save rate.') }}</li>
        </ol>
        <flux:text>
            {{ __('Each rate you save (and each one the app fetches) shows up in the rate list below the form: one row per date, newest first, with a column for each of your foreign currencies. About a week shows at a glance; scroll down the list for older days, and select Show older rates at its foot for rates from before then. A rate you entered carries a Manual badge, and a fetched rate has no badge. Every foreign transaction converts at a rate saved on it. Its form has an Exchange rate box filled in with the rate in force on its date, and you can type another instead (see Use your bank’s rate on a payment and Change the rate on a document below). Once a transaction is posted, its rate never moves by itself, even if the rate changes the next day.') }}
        </flux:text>

        <flux:text>
            {{ __('A manual rate applies from its date until you enter a newer one, and only to transactions entered after you save it. Saving a rate re-works nothing already saved: an invoice, bill, or payment keeps the rate saved on it. To take a manual rate back, select Remove beside it in the rate list and confirm. Only your own manual rates have the button — fetched rates are shared by every organization on the server, so they stay — and once the rate is gone the next one in line applies: an older manual rate if you have one, otherwise the fetched rate. A manual rate from before the dates the list covers is listed at its end, under Older manual rates, so you can always find it.') }}
        </flux:text>

        <x-docs.callout type="tip" heading="{{ __('No rate for that exact date?') }}">
            {{ __('A date with no rate of its own — a weekend, a market holiday, or a date still in the future — simply uses the most recent rate on or before it: your latest manual rate if you have one, otherwise the latest fetched rate. You are not asked to confirm it. Because a manual rate always comes first, an older manual rate keeps winning over newer fetched rates until you enter a more recent one. The app stops only when there is no rate at all on or before the date and the one-time fetch comes back empty too — for example, on a self-hosted server with automatic rates switched off. Then a form’s Exchange rate box comes up empty, and the transaction saves once you type a rate. A transaction saved without a form, such as one created through the API or from a recurring template, is refused when it posts with the message “No exchange rate available for USD→CAD on or before <date>.”, and a revaluation reports “Missing a closing rate — enter a manual rate for that date first.” For those, enter a manual rate for that date under Exchange rates and try again.') }}
            {{ __('The same happens when the rate service can’t be reached.') }}
        </x-docs.callout>

        {{-- ──────────────────────── Foreign documents ──────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Foreign documents') }}</flux:heading>
        <flux:text>
            {{ __('A sales or purchase document takes its currency from the customer or vendor — invoices, credit memos, sales receipts, and customer payments follow the customer; bills, vendor credits, and bill payments follow the vendor. A cheque, expense, or deposit takes the currency of the bank or credit-card account it is paid from or deposited into. There is no currency picker on any of these forms: when you invoice Stateside Imports or enter a bill from a US vendor, the amounts you type are simply in their currency.') }} {{ __('A bank account in a foreign currency only takes a sales receipt in that currency.') }}
        </flux:text>

        <flux:text>
            {{ __('Posting converts the document to your home currency at the rate in its Exchange rate box — the rate in force on the document date unless you typed another — saves that rate on the document, and posts the journal entry in home amounts with the foreign figures kept as a memo. On a posted foreign invoice or bill, the Total row carries the currency code and a Home equivalent row underneath shows the home-currency value and the document’s rate — for example, “Home equivalent (CAD @ 1.35)”. A foreign credit memo, vendor credit, sales receipt, cheque, expense or deposit shows its Exchange rate and Home value on its page.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/multi-currency/foreign-invoice.png') }}"
            alt="{{ __('A posted invoice to Stateside Imports (USD) showing the totals block, with USD beside the Total and a Home equivalent (CAD @ rate) row beneath it') }}"
            caption="{{ __('A posted USD invoice. The Total is in the customer’s currency; the Home equivalent row shows the CAD value and the rate locked onto the invoice when it posted.') }}"
        />

        <flux:text>
            {{ __('A printed or emailed foreign invoice shows only the customer’s currency while money is still owing. Once it is paid in full, a grey Recorded in line under Balance Due adds the home-currency total it was posted at, for example Recorded in CAD, in both invoice layouts.') }}
        </flux:text>

        <x-docs.callout type="note">
            {{ __('A foreign invoice debits the receivable control account for that currency (in home amounts) and credits revenue, with sales tax broken out; a foreign bill credits the matching payable control account and debits the expense. A cheque or expense from a foreign account credits that account and debits the expense lines; a deposit into a foreign account debits it and credits each line’s source. Because each currency has its own control accounts, you can always see what is owed to and by you in each currency.') }}
        </x-docs.callout>

        <x-docs.callout type="note" heading="{{ __('Why a foreign entry may carry a rounding adjustment') }}">
            {{ __('Posting converts a foreign document to home cents in pieces. The receivable, payable, or bank side is converted from the document total, while the other side is converted one journal line at a time — one line per income or expense account (split further by class and location) plus one per sales-tax account — each rounded to the nearest cent on its own. Those separately rounded lines can add up to a little more or less than the converted total. The app moves the difference onto the largest line so the entry balances exactly — the general ledger only accepts entries whose debits and credits match to the penny. It is a rounding plug, not an error. It is usually a cent, but an entry with many lines can need a few cents, because each line can round by up to half a cent.') }}
        </x-docs.callout>

        <x-docs.callout type="note" heading="{{ __('Foreign receipts go straight to the bank') }}">
            {{ __('Undeposited Funds is a home-currency clearing account, so a deposit into a foreign bank account cannot batch receipts from it. When a foreign customer pays, choose the foreign bank account directly in Deposit to on the receipt instead of Undeposited Funds.') }}
        </x-docs.callout>

        <x-docs.callout type="tip">
            {{ __('Every amount field on a foreign invoice or bill doubles as a quick calculator with + − × ÷. Start typing math — for example 1050+52.50 or 1000*1.35 — and a tape pops up showing each operation. Press Enter (or click away) to commit the final value into the field. You’ll find the same calculator on the money fields of most transaction forms — journal entries, cheques, deposits, transfers, payments, and the like — but not on every amount box in the app: some, such as a donation’s Amount or a customer’s opening Amount owed, take a plain number only.') }}
        </x-docs.callout>

        <flux:heading size="md" class="mt-6">{{ __('Opening balances in a foreign currency') }}</flux:heading>
        <flux:text>
            {{ __('What a foreign customer or vendor already owed when you started using LineLedger is entered in their own currency. In the Opening Balances workspace, the row for a foreign contact carries a currency badge, you type the balance in that currency, and the footer totals everything as “Entered (home currency)”. The opening document locks its exchange rate exactly like a normal invoice or bill. See') }}
            <a class="underline" href="{{ route('docs.opening-balances') }}" wire:navigate>{{ __('Opening balances') }}</a>{{ __('.') }}
        </flux:text>
        <flux:text>
            {{ __('A foreign bank or credit-card account’s opening balance is a journal entry in its own currency, as described under Journal entries on a foreign account above. The workspace’s draft trial balance can hold a target for the account, but it never posts one: the trial balance has the home-currency value and not the balance in the account’s currency.') }}
        </flux:text>

        {{-- ──────────────────────── Realized gain/loss ──────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Realized gains and losses') }}</flux:heading>
        <flux:text>
            {{ __('Exchange rates move between the day you book a foreign invoice or bill and the day it is paid. When you settle it at a different rate than it was booked at, the difference in home-currency terms is a realized exchange gain or loss, and the app posts it for you to the Exchange Gain or Loss account.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('How the gain or loss arises') }}">
            {{ __('Say you invoice Stateside Imports 1,000 USD when the rate is 1.35 — you book 1,350 CAD of receivable. They pay 1,000 USD when the rate is 1.30, worth 1,300 CAD. The app applies the payment, posts the 50 CAD shortfall to Exchange Gain or Loss as a loss, and clears the receivable to exactly zero. A favourable move produces a gain instead.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('Paying a foreign vendor bill works the same way in reverse: the payable is cleared at each bill’s locked rate, the bank is credited at the payment’s own rate, and the difference lands in Exchange Gain or Loss. A cross-currency transfer between two of your own accounts books its spread there too. A sales receipt never produces a gain or loss, because the sale and the cash settle at the same moment.') }}
        </flux:text>

        <flux:text>
            {{ __('A payment that arrived before its invoice or bill works the same way once you apply it, or once Auto-apply customer credits on invoice post does: the receivable or payable comes off at the document’s rate, and the difference posts to Exchange Gain or Loss in the payment’s own entry. Auto-apply leaves a payment dated in a closed period on the customer’s account, unless it has the same rate as the invoice. When you pay an invoice or bill in parts, the last payment clears it to the cent.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('Settling a foreign balance by cheque') }}">
            {{ __('A cheque line coded to a control account — Accounts Receivable (USD) when you refund a US customer’s credit balance, say — asks for the customer or vendor whose balance it settles, prefilled from the payee when the payee holds that role, and it carries no sales tax, because the balance already includes the tax the original invoice or bill recorded. The name is required when you post, not when you save a draft.') }}
        </x-docs.callout>

        <flux:heading size="md" class="mt-6">{{ __('Refund a foreign credit memo') }}</flux:heading>
        <flux:text>
            {{ __('Refund to client on a foreign credit memo pays the credit back in the credit memo’s own currency. By cheque, the draft is drawn on a bank account in that currency and opens with its own Exchange rate box. By credit card, choose a bank account in that currency or in your home currency and check the Exchange rate: type the rate your bank used if it differs. Undeposited Funds is not offered, because a deposit only takes home-currency receipts. The receivable is cleared at the rate the credit memo was booked at, and the difference lands in Exchange Gain or Loss.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Use your bank’s rate on a payment') }}</flux:heading>
        <flux:text>
            {{ __('Your bank seldom converts at the published rate. Receive payment and Pay bills show an Exchange rate box whenever the customer or vendor is in a foreign currency. It comes filled in with the rate on file for the payment date, and the note beside it says where that rate came from — fetched automatically, or entered by hand in Settings — and what the payment is worth in your home currency at the rate in the box.') }}
        </flux:text>

        <p><strong>{{ __('To record a payment at your bank’s rate:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Receive payment or Pay bills, choose the customer or vendor, and enter the Date and the amount.') }}</li>
            <li>{{ __('In Exchange rate, type the rate your bank used: home-currency units per one foreign unit, such as 1.35. If your statement shows only the two amounts, divide the home amount by the foreign one.') }}</li>
            <li>{{ __('Select Save & post. The bank side posts at your rate, the invoice or bill is cleared at the rate it was booked at, and the difference posts to Exchange Gain or Loss.') }}</li>
        </ol>

        <flux:text>
            {{ __('The rate you type is saved on that payment only. It adds or changes no rate under Settings → Currencies, and no other transaction uses it. A filled-in rate follows the Date if you change it; a rate you typed stays put. When nothing is on file for the date, the box comes up empty and asks for a rate. Pay multiple suppliers has no rate box: its payments take the rate on file, and you can edit one afterward. The API takes the same rate as fx_rate on a receipt or a bill payment.') }}
        </flux:text>

        <flux:text>
            {{ __('To correct the rate on a payment that is already posted, open the payment and select Edit. The box shows the rate saved on the payment, and the note shows the rate on file for its date, with Use the rate on file to take that one instead. If the saved rate is the rate on file for the payment date, changing the Date brings the rate on file for the new date, as on a new payment; a rate you typed stays put. Save, and the payment is reposted in place: the bank side and the exchange gain or loss are worked out again, while the invoice or bill keeps its own rate.') }}
        </flux:text>

        <flux:text>
            {{ __('The difference shows in three places. The payment’s page lists its Exchange rate, its Home value, and the Exchange gain or Exchange loss it posted. On a foreign invoice, each row under Payments reads “Paid at 1.35” with that payment’s gain or loss on the invoice, to set against the invoice’s own rate in the Home equivalent row. A foreign bill’s Payments applied table says the same under each payment number, below a line giving the rate the bill was booked at.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Change the rate on a document') }}</flux:heading>
        <flux:text>
            {{ __('Invoices, bills, credit memos, vendor credits, sales receipts, cheques, expenses and deposits in a foreign currency have the same Exchange rate box, below their lines. It comes filled in with the rate on file for the document date, says where that rate came from, and shows what the document is worth in your home currency at the rate in the box. To convert the document at another rate, type it in the box. The rate is saved on that document only and changes no rate under Settings → Currencies.') }}
        </flux:text>

        <flux:text>
            {{ __('A filled-in rate follows the Date: change the date and the box takes the rate on file for the new date, which you can still type over. A rate you typed stays put, and the note beside it offers Use the rate on file. When you edit a posted document, the box shows its saved rate. If that is the rate on file for the document date, it follows a new Date the same way; any other saved rate stays until you type another or select Use the rate on file. Save, and the document is reposted in place at the rate in the box.') }}
        </flux:text>

        <flux:text>
            {{ __('Some rates can’t change because other entries depend on them. Payments applied to an invoice or bill clear it at its rate, so while posted payments are applied, its box is read-only and says why: remove the invoice or bill from those payments first. A sales receipt or customer payment held in a deposit is read-only the same way until you take it off the deposit.') }}
            {{ __('So is a credit memo’s rate while a posted refund has paid some of it back.') }}
        </flux:text>

        <flux:text>
            {{ __('The API takes the same rate as fx_rate on invoices, sales receipts, bills, credit memos, cheques and deposits. Left out of an update, the saved rate is kept, even when the date changes.') }}
        </flux:text>

        <x-docs.callout type="tip" heading="{{ __('Saved a rate in Settings and nothing changed?') }}">
            {{ __('A rate under Settings → Currencies is only read when a form fills in its Exchange rate box, or when a transaction saved without a rate posts. A transaction already saved keeps its rate, so a manual rate entered afterward, even for the same date, leaves it as it was. To change what a saved transaction converts at, edit it and type the rate in its Exchange rate box, or select Use the rate on file.') }}
        </x-docs.callout>

        {{-- ──────────────────────── Revaluation ──────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Period-end revaluation') }}</flux:heading>
        <flux:text>
            {{ __('Balances still open at period end — foreign bank and credit-card accounts, plus foreign AR and AP — are worth more or less in home currency as rates move, even though no payment has happened. Revaluation, also called the Home Currency Adjustment, restates those open balances at the closing rate so your period-end statements are accurate.') }}
        </flux:text>

        <p><strong>{{ __('To run a revaluation:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('On Settings → Currencies, find the Period-end revaluation section.') }}</li>
            <li>{{ __('Set the As of date — the end of the period you are closing. It defaults to the last day of the current month.') }}</li>
            <li>{{ __('Select Run revaluation.') }}</li>
        </ol>

        <x-docs.callout type="note">
            {{ __('Revaluation restates open foreign balances at the closing rate and posts the difference as an unrealized gain or loss to the Unrealized Gain or Loss account, in a journal entry titled “Home currency adjustment” for the As of date. A second entry dated the next day reverses it automatically, so the adjustment never compounds into the new period or double-counts with the realized gain or loss booked when the balance eventually settles. If every balance already matches the closing rates, nothing posts and the page tells you so. A given date can only be revalued once.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('Revaluation also clears what settled balances left behind: home-currency cents still on a foreign bank or credit-card account, or on one customer’s or vendor’s balance, that is at zero in its own currency. These go to Exchange Gain or Loss in the same entry and are not reversed. A customer or vendor who still had an invoice or bill to settle on the As of date is estimated like any other open balance, even if it has been settled since. An amount recorded without its foreign amount, such as a cheque in home currency, is left as it is, because it may be a real balance. Only a journal entry that took off part of what a settled customer or vendor had left doesn’t stand in the way: the rest is cleared.') }}
        </flux:text>

        <flux:text>
            {{ __('If the As of date is in a closed period, the page says so. Someone allowed to change a closed period can confirm and run it anyway, as on any other form.') }}
        </flux:text>

        <flux:text>
            {{ __('Each run is listed in the history table below the form: the As of date, the rates it used (one badge per currency), and the number of the entry it created. The closing rate for each currency is found the same way as any other rate — your latest manual rate on or before the As of date, otherwise the latest fetched rate on or before it — and the app asks for one only when it finds none. So a run for a date that hasn’t arrived yet (the default As of date, the last day of the current month, usually hasn’t) quietly uses the most recent rate on file, typically today’s, and an older manual rate beats a newer fetched one. Because a date can only be revalued once, wait until the period has ended, or enter the closing rate for the As of date under Exchange rates first, and check the Rates used badges afterward.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/multi-currency/revaluation-history.png') }}"
            alt="{{ __('The Period-end revaluation section on Settings → Currencies with the As of date, the Run revaluation button, and a history table listing a completed run with its As of date, a USD rate badge under Rates used, and the journal entry number') }}"
            caption="{{ __('The Period-end revaluation section after a run. Each row records the As of date, the closing rates used, and the entry posted; the reversal is dated the next day.') }}"
        />

        {{-- ──────────────────────── Related areas ──────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Related areas') }}</flux:heading>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Settings → Currencies — enable currencies, manage rates, and run revaluation.') }}</li>
            <li><a class="underline" href="{{ route('docs.customers') }}" wire:navigate>{{ __('Customers') }}</a> {{ __('and') }} <a class="underline" href="{{ route('docs.vendors') }}" wire:navigate>{{ __('Vendors') }}</a> {{ __('— set the one currency each contact transacts in.') }}</li>
            <li><a class="underline" href="{{ route('docs.accounting') }}" wire:navigate>{{ __('Accounting') }}</a> {{ __('— the Chart of Accounts, where foreign bank and credit-card accounts live.') }}</li>
            <li><a class="underline" href="{{ route('docs.banking') }}" wire:navigate>{{ __('Banking') }}</a> {{ __('— cross-currency transfers, deposits, and cheques.') }}</li>
            <li><a class="underline" href="{{ route('docs.opening-balances') }}" wire:navigate>{{ __('Opening balances') }}</a> {{ __('— what foreign customers and vendors owed before you started.') }}</li>
            <li><a class="underline" href="{{ route('docs.reports') }}" wire:navigate>{{ __('Reports') }}</a> {{ __('— every report reads home amounts, and a report group can only combine organizations that share a home currency.') }}</li>
        </ul>
    </x-pages::docs.layout>
</section>
