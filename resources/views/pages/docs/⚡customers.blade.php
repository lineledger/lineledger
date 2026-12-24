<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documentation — Customers')] class extends Component {}; ?>

<section class="w-full p-6">
    <x-pages::docs.layout
        :heading="__('Customers')"
        :subheading="__('Add the people you bill, send invoices and statements, issue credit memos, and record payments.')"
    >
        <flux:text>
            {{ __('The Customers area is where you track everyone you sell to and the money they owe you. Each customer record links to a full history of invoices, credit memos, and payments, so you can always answer "what does this customer owe?" from one place. The examples below use our sample business, Demo Company Inc.') }}
        </flux:text>

        <flux:text>
            {{ __('Open Customers from the sidebar — it sits in the Sales group (called Revenues for a non-profit organization). Each row shows the customer’s Open balance: their balance in Accounts Receivable, the same figure AR Aging and their statement show. It nets their invoices against payments, credit memos, and any journal entries posted to Accounts Receivable, so it can be negative when they have credit on account — in the demo data, Acme Studios shows -126.00 after a goodwill credit memo. The name opens their statement report, the balance figure opens their customer statement (see Send a customer a statement below), and the row’s menu offers Edit, Statement…, Merge…, and Deactivate. Search by name or email, and switch on Show inactive to include customers you no longer do business with.') }} {{ __('The Open balance column shows only to someone whose role has View balance on customers, and opening a statement needs it too.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/list.png') }}"
            alt="{{ __('The Customers list showing four customers, their open balances, and a row menu open with Edit, Statement…, Merge…, and Deactivate') }}"
            caption="{{ __('The Customers list. Select an Open balance to generate a statement; the row menu holds Edit, Statement…, Merge…, and Deactivate. Toggle “Show inactive” to include customers you no longer do business with.') }}"
        />

        <flux:text>
            {{ __('Each customer can carry an Account no.: your own reference for them, such as their ID in your online store. Enter it on the Profile tab of the customer form. The Columns menu above the list switches the Account no., Email, and Phone columns on and off and remembers your choice (Account no. starts switched off). The list’s search box and global search both find a customer by their account number. A contact who is both a customer and a vendor has a single account number — the one the vendor form shows, which prefills the memo on payments to them. The number of a customer who is not a vendor never goes on a payment.') }}
        </flux:text>

        {{-- ───────────────────────── Add a customer ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Add a customer') }}</flux:heading>
        <flux:text>
            {{ __('Before you can invoice someone, they need a customer record. You only have to set this up once — every future invoice, statement, and payment reuses it. The form is split into six tabs: Profile, Address, Payment & billing, Tax info, Notes, and Attachments. Only the display name is required, so fill in the rest as you go.') }}
        </flux:text>

        <p><strong>{{ __('To add a customer:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Customers from the sidebar.') }}</li>
            <li>{{ __('Select New customer in the top-right corner.') }}</li>
            <li>{{ __('On the Profile tab, enter a Display name — this is what you will pick from lists everywhere else in the app. Add the Company name, the contact person’s name and Job title, their Email, and a Work phone or Mobile phone if you have them. Email is what the app uses when you send an invoice or a statement. The form warns you if the name matches a customer you already have.') }}</li>
            <li>{{ __('On the Address tab, fill in the Bill to address and, if goods go somewhere else, the Ship to address. Same as billing copies one to the other.') }}</li>
            <li>{{ __('On the Payment & billing tab, set Default terms (they auto-populate on new invoices), up to two Default tax codes (such as GST and QST), a Preferred payment method, and a Credit limit. Sub-customer of nests this customer as a job under another one. The two Email preferences switches decide whether LineLedger may email this customer at all — see Payment reminders below. Default message on invoice emails, under them, is the wording this customer’s invoice emails start from; leave it blank to use the one in Settings → Invoices. Default message on estimate emails does the same for estimates, when Estimates is on.') }}</li>
            <li>{{ __('Use the Tax info tab for the customer’s Business / Tax number, Notes for internal notes the customer never sees, and Attachments for contracts or other files (PDF, images, or Office docs up to 10 MB each).') }}</li>
            <li>{{ __('Select Save.') }}</li>
        </ol>

        <flux:text>
            {{ __('The Payment & billing tab also has a Document language. Leave it on Organization default, or pick English or Français to send this customer invoices, statements, emails, and portal pages in that language — see') }}
            <a class="underline" href="{{ route('docs.languages') }}" wire:navigate>{{ __('Languages') }}</a>{{ __('.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/customer-form.png') }}"
            alt="{{ __('The New customer dialog on its Profile tab, with the Profile, Address, Payment & billing, Tax info, Notes, and Attachments tabs across the top') }}"
            caption="{{ __('The New customer dialog opens on the Profile tab. Only a display name is required — everything on the other tabs is optional.') }}"
        />

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/customer-form-billing-tab.png') }}"
            alt="{{ __('The Payment & billing tab with default terms, default tax codes, preferred payment method, credit limit, Sub-customer of, the Email preferences switches and default invoice email message, and the Opening balance box') }}"
            caption="{{ __('The Payment & billing tab. Defaults set here flow onto every new invoice for this customer; the Opening balance box appears only while you are creating the customer.') }}"
        />

        <x-docs.callout type="tip">
            {{ __('Set a credit limit and the invoice form will warn you when a new invoice would push the customer over it. It is only a heads-up — you can still bill past the limit. When you stop doing business with a customer, mark them inactive: they disappear from selectors but their history stays intact. A customer entered by mistake, with nothing recorded against them, can then be deleted from the row’s menu. In a hurry? The Customer box on a new invoice lets you type a name to add a customer on the spot, and the payee picker on a cheque or expense offers “Create … as a new customer”, which opens this form with the name already filled in.') }}
        </x-docs.callout>

        <x-docs.callout type="note" heading="{{ __('One person edits a record at a time') }}">
            {{ __('If a teammate already has a customer open for editing, you see who is editing instead of the form, and anyone whose role can take over edit locks (Full Access, or the Owner) can take over. The same applies to every invoice, credit memo, and receipt described on this page, and to actions such as voiding, merging, or deactivating while someone is editing. See') }}
            <a class="underline" href="{{ route('docs.settings') }}" wire:navigate>{{ __('Settings → Edit locks') }}</a>
            {{ __('for how a lock is held and released.') }}
        </x-docs.callout>

        <flux:heading size="md" class="mt-6">{{ __('What they already owed you') }}</flux:heading>
        <flux:text>
            {{ __('If a customer owed you money before you started using LineLedger, enter it in the Opening balance box on the Payment & billing tab while you create them: the Amount owed and the As of date. Saving posts an opening invoice — it debits Accounts Receivable and credits Opening Balance Equity — so the amount shows on their statement and on AR Aging from day one. The box is only offered on a new customer. Once the Opening Balances workspace has been opened at least once, owners also see a tip in the box that links to it — the workspace edits these per customer and keeps them tied to your draft trial balance. See') }}
            <a class="underline" href="{{ route('docs.opening-balances') }}" wire:navigate>{{ __('Opening balances') }}</a>{{ __('.') }}
        </flux:text>

        <flux:heading size="md" class="mt-6">{{ __('Merge duplicate customers') }}</flux:heading>
        <flux:text>
            {{ __('If the same customer was entered twice — say “Acme Studios” and “Acme Studios Inc.” — merge them rather than deleting one. All invoices, payments, and other history move to the customer you keep, and the duplicate is deactivated and removed from the list.') }}
        </flux:text>

        <p><strong>{{ __('To merge two customers:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('On the Customers list, open the row menu of the duplicate you want to get rid of and choose Merge….') }}</li>
            <li>{{ __('In Merge into, pick the customer that should survive. The dialog summarizes what will move.') }}</li>
            <li>{{ __('Tick “I understand this cannot be undone.” and select Merge.') }}</li>
        </ol>

        <x-docs.callout type="warning">
            {{ __('Merging cannot be undone. Check the summary before you confirm, and note that a merge is refused while either customer is open for editing by someone else.') }}
        </x-docs.callout>

        <x-docs.callout type="note">
            {{ __('Looking for Class or Location on an invoice line? Those columns are off by default. Turn Classes and Locations on under Settings → Organizations once, and a Class and Location selector appears on every transaction line you create afterward — invoices, credit memos, bills, journal entries — so you can slice your reports by department, project, or storefront. On the invoice form they also become toggles in the Fields menu described below.') }}
        </x-docs.callout>

        {{-- ─────────────────── Create and send an invoice ─────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Create and send an invoice') }}</flux:heading>
        <flux:text>
            {{ __('An invoice is a bill you send a customer for products or services. Creating one records the sale, adds the amount to what the customer owes you, and — once posted — flows straight into your financial reports.') }}
        </flux:text>

        <p><strong>{{ __('To create an invoice:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Sales → Invoices from the sidebar, then select New invoice.') }}</li>
            <li>{{ __('Choose the Customer. The invoice number, date, and due date fill in automatically — adjust them if you need to. You can type your own number, but it must be unique within the organization, and the form tells you if it is already taken. A click anywhere in a date field opens the calendar.') }} {{ __('If someone else uses the suggested number before you save, your invoice gets the next free one.') }}</li>
            <li>{{ __('On the first line, pick an Item or an Account, type a Description, and enter the Quantity and Unit price. The line total calculates as you type. Picking an item fills the account, and fills the description from the item whenever the Description is still blank. On a line with no price yet it also fills the unit price and tax codes from the item; a line that already carries a price keeps its own price and tax when you tag it with an item.') }}</li>
            <li>{{ __('The line picks up its tax codes from the item, the account, or the customer’s Default tax codes. On a new organization the Tax, Service date, and Disc % columns are hidden: turn on Tax, Service date, or Discount in the Fields menu (see Optional invoice fields and columns below) to choose a tax code by hand, record a service date, or enter a per-line discount.') }}</li>
            <li>{{ __('Select Add line to bill for more than one thing on the same invoice.') }}</li>
            <li>{{ __('Select Post invoice to finalize it, or Save draft to keep working on it later.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/create-invoice-form.png') }}"
            alt="{{ __('The New invoice form showing the customer, dates, and a line-item grid') }}"
            caption="{{ __('The New invoice form. Use the Fields menu (top-right) to show or hide optional columns like service date, shipping, and tracking.') }}"
        />

        <x-docs.callout type="tip">
            {{ __('Every amount field on the invoice form doubles as a quick calculator with + − × ÷. Start typing math — for example 100*1.13 or 250/4 — and a tape pops up showing each operation. Press Enter (or click away) to commit the final value into the field. It works the same on credit memos, receipts, bills, cheques, and every other dollar cell in the app.') }}
        </x-docs.callout>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/calculator-tape.png') }}"
            alt="{{ __('A unit price field showing the in-place calculator tape for a multiplication, with each operation listed') }}"
            caption="{{ __('The amount-field calculator. Type an expression, review the tape, press Enter to commit.') }}"
        />

        <flux:text>
            {{ __('Three kinds of item shape an invoice instead of selling something. A Subtotal adds up the lines above it. A Discount takes a percentage or an amount off the line just above it: type 10% or 25.00 under Unit price. A Payment records money the customer has already paid, such as a deposit: type the amount under Unit price, and the totals show what was received and the balance due. Posting the invoice records that payment and applies it to the invoice. To set the items up, see') }}
            <a class="underline" href="{{ route('docs.lists') }}" wire:navigate>{{ __('Subtotal, Discount and Payment items') }}</a>{{ __('.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/special-lines.png') }}"
            alt="{{ __('A New invoice form with two ordinary lines, a Subtotal line, a 10% discount line and a Deposit payment line, and totals showing Payments received and Balance due') }}"
            caption="{{ __('Subtotal, Discount and Payment lines on an invoice. The discount comes off the subtotal above it; the deposit lowers the balance due, not the total.') }}"
        />

        <x-docs.callout type="note" heading="{{ __('Who can use a Payment line') }}">
            {{ __('A Payment line records a customer payment, so it follows the permissions on Receive payments, on a draft too: adding one needs Create, changing its item or amount needs Modify, and removing it needs Delete. Without Create, Payment items are not in the list. Without Modify, the payment line is read-only and the invoice’s customer, date and exchange rate must stay as they are; you can still change the rest. The Sales role has none of the three.') }}
        </x-docs.callout>

        <x-docs.callout type="note" heading="{{ __('In another currency') }}">
            {{ __('When the customer or vendor is in a foreign currency, the form adds an Exchange rate box below the lines, filled in with the rate on file for the date. Type another rate, such as the one on the supplier’s invoice, to use it on this document only. See') }}
            <a class="underline" href="{{ route('docs.multi-currency') }}" wire:navigate>{{ __('Multi-currency') }}</a>{{ __('.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('A draft stays out of your books, and you can open it and change it as often as you like. A draft you no longer need can be deleted from the Actions menu. Posting locks the amounts into your books and assigns the invoice its place on your reports and the customer’s statement.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('What posting does to your books') }}">
            {{ __('Posting an invoice debits Accounts Receivable for the total and credits your revenue accounts, with any sales tax broken out to its own account. If a line uses an inventory-tracked item, posting also reduces that item’s quantity on hand and books its cost to cost-of-goods-sold — so your profit is recorded the moment you sell.') }}
            {{ __('An invoice can also come to 0.00, for a free sample or work done for nothing. It is Paid at once, so it never shows as owing and has no payment schedule, and any stock on it still goes out at its cost.') }}
        </x-docs.callout>

        <p><strong>{{ __('To send or print an invoice:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open the invoice you want to send. Post it first if it is a draft: a draft can’t be sent or printed.') }}</li>
            <li>{{ __('Open the Actions menu in the top-right corner.') }}</li>
            <li>{{ __('Choose Send to client to email it — on an invoice raised for a membership member this reads Send to member — or choose Print to open a printable PDF copy in a new tab. The PDF prints on the organization’s Paper size, set under Settings → Organizations: Letter in Canada and the United States unless you choose Legal or A4, and A4 elsewhere.') }}</li>
            <li>{{ __('In the send dialog, confirm the To address, add any CC or BCC recipients, edit the message, and select Send.') }}</li>
        </ol>
        <flux:text>
            {{ __('Everyone on the To, CC, and BCC lines receives the same email — your message, the PDF, and the View & pay invoice button — so copy only people who should be able to open the invoice online. When What invoice emails contain, under Settings → Invoices, is set to PDF only, with no links, the email leaves the button out. Tick “CC my business email” to send a copy to your organization’s email addresses, shown under the box: the Email address and Additional email addresses on the organization’s page, or the reply-to address from Settings → Invoices when those are blank, or your own when all are. The Replies go to box shows where customer replies will land; it is read-only in the dialog and changes under Settings → Invoices. The Message starts from the customer’s own default message, set on the Payment & billing tab of the customer form, or from the one in Settings → Invoices when they have none, and you can edit it for this send. A posted invoice shows its status, a link to the journal entry it created, and a running Balance due as payments come in.') }} {{ __('To have the box ticked every time, and to copy those addresses on payment reminders and automatic invoice emails too, turn on CC my business email by default under Settings → Invoices.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/send-invoice-modal.png') }}"
            alt="{{ __('The Send invoice to client dialog with To, CC, and BCC fields, a “CC my business email” checkbox, and a message box') }}"
            caption="{{ __('The send dialog. To, CC, and BCC recipients all get the same email: the PDF attached and the View & pay invoice link.') }}"
        />

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/invoice-posted.png') }}"
            alt="{{ __('A partly paid invoice showing its Partial status, GL entry link, line items, its Payments list with Paid and Balance due, and the Actions menu open with Print, Send to client, Edit, Credit Memo, Void, and Delete') }}"
            caption="{{ __('A posted invoice. The “Receive payment” button records money against it; the GL entry link opens the journal entry it created; Actions holds Print, Send to client, Edit, Credit Memo, Void, and Delete.') }}"
        />

        <x-docs.callout type="note">
            {{ __('When an invoice mixes more than one tax code — say GST on some lines and a GST-plus-PST combination on others — the totals list each tax on its own line with its rate, instead of lumping everything into a single “Tax” amount. The posted invoice and its PDF then match exactly what each tax authority expects.') }}
        </x-docs.callout>

        <x-docs.callout type="warning">
            {{ __('A posted invoice is not edited the way a draft is. Choose Edit from the Actions menu, make your change, and select Save changes: the app re-posts the same journal entry in place, so your books and audit trail stay in step. It can no longer be saved back to a draft, and a change dated on or before your closing date is refused. Once receipts have been applied to an invoice, its total can’t go below what they applied: reduce the amount applied on the receipt first, or issue a credit memo for the difference. To cancel an invoice and keep it on file, choose Void: the app reverses the ledger entry (and any stock movement) and keeps the voided invoice for your audit trail. If it should never have been entered at all, choose Delete instead, described under Deleting a transaction in the Accounting guide.') }}
            {{ __('The customer can be changed to another one who uses the same currency, as long as no payment recorded separately is applied to the invoice: take it off those payments first. Payments you received on the invoice itself move with it.') }}
        </x-docs.callout>

        <x-docs.callout type="note" heading="{{ __('Imported books: a balance that was already settled') }}">
            {{ __('If you brought your books in from another system, an invoice can show a balance that a journal entry posted straight to Accounts Receivable already paid off. Choose Close settled balance from the invoice’s Actions menu to clear it without posting anything new. The Open Invoices report offers the same thing for many invoices at once as “Close ledger-settled”.') }}
            {{ __('If the credit that settled it is later made smaller or taken away (a credit memo is edited down, a payment or a journal entry is voided), the invoice opens again by as much as the ledger no longer covers. With several closed invoices, the newest opens first.') }}
        </x-docs.callout>

        <x-docs.callout type="tip" heading="{{ __('Reuse the same lines with a template') }}">
            {{ __('To bill the same lines again, select Save as template under the invoice form, give it a Template name, and select Save template. On a new invoice, pick it in the Template box: its lines are added to the form, and you can change them before you save. The box appears once you have an active template, unless Template is switched off in the Fields menu. Sales → Invoice templates lists them, and New template there builds one from scratch.') }}
        </x-docs.callout>

        {{-- ──────────────── Optional invoice fields and columns ─────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Optional invoice fields and columns') }}</flux:heading>
        <flux:text>
            {{ __('The invoice and credit memo forms ship with a lean default layout, but a long list of optional fields and line columns is one click away. Turn on only the ones Demo Company Inc. actually uses so the rest of the team is not staring at empty boxes.') }}
        </flux:text>

        <p><strong>{{ __('To change which fields and columns appear:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open a new or existing invoice.') }}</li>
            <li>{{ __('Open the Fields menu in the top-right corner.') }}</li>
            <li>{{ __('Toggle the header fields and line columns you want. Each change saves as you make it and sticks for the whole organization, so the next invoice anyone opens uses the new layout.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/field-visibility-settings.png') }}"
            alt="{{ __('The Fields menu on the New invoice form showing header-field toggles for terms, template, sales rep, customer PO, contract signed with, ship date, ship via, FOB, tracking, memo, and message, and line-column toggles including class and location') }}"
            caption="{{ __('The Fields menu on the invoice form controls which optional fields and line columns show up on every new invoice.') }}"
        />

        <flux:text>
            {{ __('The Fields menu is split into two groups. Header fields cover Terms, Template (on a new invoice only), Sales rep (when the organization tracks employees), Customer PO #, Contract signed with, Ship date, Ship via, FOB, Tracking #, Memo, and the message displayed on the invoice. Contract signed with prints as “Contract with” next to the P.O. number, and an invoice that already has one, such as one carried from an estimate or sales order, always shows the field. Line columns cover Item, Qty, Service date, Discount, Markup, Tax, Account, Class and Location (when the organization tracks them), and a whole-document discount. A per-line discount is entered as a percentage in the Disc % column, so turn the Discount column on when you need it. The credit memo form’s Fields menu is slimmer — Sales rep, Memo, and the message in the header; Item, Qty, Tax, Service date, and Account for the lines — and its Disc % column is always shown, since a credit memo is neither shipped nor due.') }}
        </flux:text>

        <flux:text>
            {{ __('On the invoice’s own page, the Columns menu beside Actions switches the Item, Account, Qty, Unit, Tax, and Service date columns on and off. It saves for the whole organization too, and hiding Item, Qty, Tax, or Service date there also leaves it off the PDF.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/invoice-extra-fields.png') }}"
            alt="{{ __('An invoice form with the optional fields enabled — sales rep, customer PO, contract signed with, ship date, ship via, FOB, tracking no, and a per-line discount column') }}"
            caption="{{ __('An invoice form with the optional fields turned on. Hide the ones you do not use to keep new invoices fast to fill in.') }}"
        />

        <x-docs.callout type="tip">
            {{ __('The Fields menu is the right place to declutter: hide any column the business never fills in, and new invoices stop showing it for everyone on the team. You can turn a column back on later without losing the data on past invoices. Four of these switches are shared with Settings → Invoices: Item, Qty, Tax, and Service date are the same settings as its Line columns section (Show Item column, Show Quantity column, Show Tax column, Show Service date column), and they also decide which columns print on the PDF — so hiding one of them here leaves it off the printed and emailed invoice too. Most of the rest of Settings → Invoices shapes the printed document: your logo, which organization details appear, the tax registration line and footer message, and Hide zero-quantity lines in that same Line columns section, which leaves lines with a quantity of 0 and no amount off the PDF. Three sections reach beyond the PDF: Defaults sets the sales account a line is coded to when it has none (an item’s own income account still wins), Emailing invoices sets the sender name, reply-to address, and default message the send dialog uses, and Payment instructions shows under How to pay when a customer views or pays an invoice online. The registration number in the Tax & footer section reaches further still: it is saved as your organization’s own tax number, which the T4, T4A, RL-1, and ROE filings use as your business number, so change it there only when the number itself has changed.') }}
        </x-docs.callout>

        {{-- ──────────────── Prices that include tax ─────────────── --}}
        <flux:heading size="md" class="mt-6">{{ __('Prices that include tax, and sales sent in by an online shop') }}</flux:heading>
        <flux:text>
            {{ __('Tick Amounts include tax, above the lines, when the prices you type already include tax. Each line\'s amount is then exactly its quantity times its price, the tax is taken out of that amount instead of added to it, and the invoice prints “Prices include tax.” for the customer. Ticking or clearing the box works every line out again. An invoice sent in by an online shop through the API can also carry the exact tax the shop charged on a line, and a discount that is an amount rather than a percentage. The form keeps both while you change other things: the amount shows under Disc % with a button to remove it, and typing a percentage replaces it. A line\'s tax is worked out from the rate again only when you change that line\'s quantity, price, discount or tax code; the invoice\'s own page marks such a tax “as charged”. Credit memos work the same way, and a credit memo started from an invoice keeps the invoice\'s setting, tax and discounts on the lines you leave as they are.') }}
        </flux:text>

        {{-- ───────────── A discount on the whole invoice ────────────── --}}
        <flux:heading size="md" class="mt-6">{{ __('A discount on the whole invoice') }}</flux:heading>
        <flux:text>
            {{ __('Type a percentage in Document discount, under the lines, to take it off the whole invoice. The discount is shared over every line by value, and the sales tax is worked out on what is left, because that is what the customer pays: 1,000.00 less 10% with 13% HST is 900.00 plus 117.00. A line with no tax takes its part of the discount too, and tax an online shop sent in as charged is never reduced. The discount posts to Sales Discounts. A credit memo started from the invoice has each line\'s part of the discount already taken off, so crediting every line gives back exactly what was charged. A line with a markup comes as a quantity of 1 at its final price, because a credit memo has no markup.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('Invoices saved before version 1.6.0') }}">
            {{ __('Earlier versions charged tax on the price before the document discount. Such an invoice keeps its tax and its total, even when you edit it, until you change its discount or tick Work out tax after the discount under its totals. Earlier versions also dropped a fraction of a cent from quantity times price, which is now rounded to the nearest cent. A document saved then keeps its amounts; only a line whose quantity or price you change is rounded.') }}
        </x-docs.callout>

        <x-docs.callout type="tip" heading="{{ __('When an older discounted invoice is already paid') }}">
            {{ __('Work out tax after the discount is refused on an invoice that is paid in full, because its total would drop below what was paid. It is refused in a closed period too. Give the tax back with a credit memo instead. On the first line, enter the amount of the discount with the invoice\'s tax. On a second line, enter the same amount with a quantity of -1 and no tax. What is left is the tax charged on the discount: 13.00 for 1,000.00 less 10% with 13% HST.') }}
        </x-docs.callout>

        {{-- ───────────────── Deposits and progress billing ───────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Deposits and progress billing') }}</flux:heading>
        <flux:text>
            {{ __('A single invoice can be collected in stages — a deposit up front, progress payments through a project, or a balance on completion. The payment schedule on an invoice lets you spell out those milestones so you and the customer both know what is due and when. It is available on any invoice that has not been voided, drafts included.') }}
        </flux:text>

        <p><strong>{{ __('To set up a payment schedule:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open the invoice and find the Payment schedule panel below the totals.') }}</li>
            <li>{{ __('Select Edit, then Add milestone for each stage you want to bill.') }}</li>
            <li>{{ __('Give each milestone a label such as “50% deposit”, choose Percentage or Fixed amount, enter the value, and set an optional due date.') }}</li>
            <li>{{ __('Select Save schedule. The milestones can add up to the full invoice but never more — an exact total folds any rounding into the last row.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/payment-schedule.png') }}"
            alt="{{ __('The Payment schedule panel in edit mode with milestone rows for a deposit and a balance') }}"
            caption="{{ __('The Payment schedule panel in edit mode. Each milestone is a percentage or a fixed amount, with an optional due date.') }}"
        />

        <flux:text>
            {{ __('Each milestone shows a status: Requested until it is covered, or Paid once enough payments have landed against the invoice. Paid is worked out automatically from the payments applied to the invoice — you never mark a milestone paid by hand. To drop a milestone, select Edit, remove its row with the trash button, and select Save schedule: the milestone is deleted outright.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('Milestones do not change your books') }}">
            {{ __('A payment schedule is a billing plan, not a ledger entry. It creates no journal entries and never splits Accounts Receivable — the invoice keeps one single balance owing. Record customer payments the usual way under Receive a payment, and the milestones update their status to match.') }}
        </x-docs.callout>

        {{-- ───────────────────────── Credit memos ────────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Credit memos') }}</flux:heading>
        <flux:text>
            {{ __('A credit memo reduces what a customer owes you — use one for a return, a billing correction, or a goodwill adjustment. It is the mirror image of an invoice.') }}
        </flux:text>

        <p><strong>{{ __('To create a credit memo:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Sales → Credit memos, then select New credit memo — or open the posted invoice you are crediting and choose Credit Memo from its Actions menu to start with its customer and lines, then change them to what you are crediting.') }}</li>
            <li>{{ __('Choose the Customer and add lines exactly as you would on an invoice — item or account, quantity, price, and tax. The credit memo number is editable and, like an invoice number, must be unique.') }}</li>
            <li>{{ __('Select Post credit memo.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/credit-memo-form.png') }}"
            alt="{{ __('The New credit memo form, which mirrors the invoice form') }}"
            caption="{{ __('The New credit memo form mirrors the invoice form.') }}"
        />

        <x-docs.callout type="note">
            {{ __('A credit memo lowers the customer’s balance: it credits Accounts Receivable and debits the revenue (or other) account on each line. The credit then sits on the customer’s account as a whole: it lowers their Open balance and shows on their statement, but it is not applied to any one invoice, and nothing applies it to their next payment for you. When you record a payment from them while they have open invoices, the Receive payment form shows the available credit and their net balance, for reference only.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('When the customer would rather have their money back than a credit on account, open the posted credit memo and select Refund to client. Choose By cheque to create a draft refund cheque you review and post — it debits Accounts Receivable and credits your bank — or By credit card to record the refund straight away. The card option books a negative customer receipt against Undeposited Funds, so you deposit it with your other card takings on a bank deposit. Either way the credit memo tracks how much has been refunded and shows a Partly refunded or Refunded badge, and you can drop a refund back off by voiding it. While a refund stands, the credit memo can’t be voided, edited below the amount refunded or moved to another customer, so void the refund first.') }}
            {{ __('A credit memo in a foreign currency is refunded in that currency, straight from a bank account. See') }}
            <a class="underline" href="{{ route('docs.multi-currency') }}" wire:navigate>{{ __('Multi-currency') }}</a>{{ __('.') }}
        </flux:text>

        {{-- ────────────────────── Receive a payment ──────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Receive a payment') }}</flux:heading>
        <flux:text>
            {{ __('When a customer pays, record a receipt to clear the invoice from their balance and move the money into your bank.') }}
        </flux:text>

        <p><strong>{{ __('To record a payment:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Sales → Receipts and select Receive payment — or open a posted invoice and select Receive payment, which fills in the customer and sets the Amount to that invoice’s balance due.') }}</li>
            <li>{{ __('Choose the Customer. Their open invoices appear in the Apply to invoices table, each with an Apply amount.') }}</li>
            <li>{{ __('Enter the Amount and the Date. The amount is spread across the customer’s open invoices oldest due date first — even when you started from an invoice, an older open invoice is paid first — so check the Apply column and type into an Apply cell to decide the split yourself.') }}</li>
            <li>{{ __('In Deposit to, choose the bank account the money went into (or Undeposited Funds if you are grouping it for a later bank deposit).') }}</li>
            <li>{{ __('Select Save & post.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/receipt-form.png') }}"
            alt="{{ __('The Receive payment form with customer, amount, deposit-to account, and the open invoices table with an Apply column') }}"
            caption="{{ __('The Receive payment form. “Quick pick from a recent invoice” fills in just the customer and loads their open invoices — you still enter the Amount; the Apply column shows how the payment is split.') }}"
        />

        <x-docs.callout type="note">
            {{ __('Recording a receipt debits the bank or undeposited-funds account and credits Accounts Receivable, clearing the invoices it is applied to. Card payments your customers make through the Customer portal arrive here automatically.') }} {{ __('Once a payment is on a deposit, you can’t void it or change its amount or its Deposit to account until you take it off the deposit.') }}
        </x-docs.callout>

        <x-docs.callout type="tip" heading="{{ __('Importing bank statements?') }}">
            {{ __('You can record the payment from the bank line itself, and one you have already recorded is matched to it. See') }}
            <a class="underline" href="{{ route('docs.banking') }}#matching-invoice-payments" wire:navigate>{{ __('Matching a customer’s invoice payment') }}</a>{{ __('.') }}
        </x-docs.callout>

        <x-docs.callout type="tip" heading="{{ __('Credits and partial payments') }}">
            {{ __('If the customer has credit on account — a credit memo or an earlier overpayment — a green panel on the form shows the available credit and what they actually owe once it is taken off. Any part of a receipt you do not apply to an invoice is kept as customer credit, and the form says so before you post. Once you have typed into an Apply cell, or when you reopen a saved receipt, changing the Amount no longer moves money between invoices, so a payment cannot be silently pulled off the invoice it was meant for.') }} {{ __('To have new invoices use up unapplied payments as they post, switch on Auto-apply customer credits on invoice post under Settings → Organizations. It doesn’t apply credit memos.') }}
        </x-docs.callout>

        {{-- ─────────────────────── Refund an overpayment ────────────────────── --}}
        <flux:heading size="md" class="mt-6">{{ __('Refund an overpayment') }}</flux:heading>
        <flux:text>
            {{ __('Sometimes a customer pays the same invoice twice — by card, then again by cheque — and you hand one payment back. No goods or services are being credited, so this needs no credit memo: the second payment is an overpayment, kept as credit on their account, and you refund that credit.') }}
        </flux:text>

        <p><strong>{{ __('To refund an overpayment:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open the invoice. Under Payments it lists the payments applied to it; under Overpayment (customer credit) it lists the customer’s payments that no invoice took, and the credit remaining.') }}</li>
            <li>{{ __('Select Refund to client. When more than one payment holds credit, choose one under From payment — the newest is picked for you.') }}</li>
            <li>{{ __('Choose By credit card for a refund made through the card terminal, or By cheque to write one. Check the Amount and the Date, then select Record refund or Create draft cheque.') }}</li>
        </ol>

        <flux:text>
            {{ __('A card refund books a negative receipt to Undeposited Funds: it debits Accounts Receivable and credits Undeposited Funds. Put it on a bank deposit with your other card takings and it nets out of the batch; when refunds outweigh the receipts, the deposit total is negative and the deposit takes the money out of the bank, as the card processor does on your statement. A cheque refund is a draft cheque that debits Accounts Receivable and credits your bank — review, print and post it. The invoice itself doesn’t change: it stays paid by its original payment, and the refund is listed under the payment whose credit it used. You can also refund from the payment’s own page, which shows its unapplied credit.') }}
        </flux:text>

        <x-docs.callout type="note">
            {{ __('While a refund stands, its payment can’t be voided or moved to another customer, and the refunded credit can’t be applied to an invoice — remove the refund first. Remove a refund from the invoice or the payment: a card refund is voided, a draft refund cheque deleted. A card refund already on a deposit has to come off the deposit first. Refunds of foreign-currency payments aren’t supported yet, and a refund of a payment taken through Stripe is only recorded here — issue it in your Stripe dashboard too.') }}
        </x-docs.callout>

        {{-- ─────────────────── Send a customer a statement ───────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Send a customer a statement') }}</flux:heading>
        <flux:text>
            {{ __('A statement is the customer’s view of their account with Demo Company Inc. — the classic “here is what you owe” letter. LineLedger builds it straight from the ledger, so it always ties to AR Aging. The Customer statement page previews it on screen like any report; what you see there is exactly what the PDF and the email carry.') }}
        </flux:text>

        <p><strong>{{ __('To preview, download, or email a statement:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('On the Customers list, select the customer’s Open balance, or choose Statement… from their row menu. (The Statement… button on the customer’s AR statement report opens the same page.)') }}</li>
            <li>{{ __('Pick the Statement type. Open invoices lists each unpaid invoice with its due date and balance, plus an aging summary. Account activity lists every charge and payment over the period, with a running balance.') }}</li>
            <li>{{ __('Choose the Period, or set Start and End. For Open invoices the period starts out as All — every invoice still open on the End date. Narrow it and the invoices dated inside the range are listed, with everything still open from before the Start date gathered into one Balance forward row. Account activity starts at the fiscal year to date.') }}</li>
            <li>{{ __('Use Columns to choose what the statement shows. Date, the invoice or document number, and the balance always print; Memo, Due Date, Original Amount, P.O. #, Terms, Amount Paid, and Days Past Due are yours to switch on or off for Open invoices, and Type, P.O. #, and Memo for Account activity. P.O. # is the customer’s purchase-order number from each invoice.') }}</li>
            <li>{{ __('Select View PDF to open it in a new tab, or Download to save it. Like an invoice, it prints in the customer’s document language and on the organization’s paper size (Settings → Organizations).') }}</li>
            <li>{{ __('To email it, select Email…, confirm the To address (separate several with commas), add a CC if you like, tick “CC my business email” to keep a copy, edit the Message, and select Send.') }}</li>
        </ol>

        <x-docs.callout type="tip" heading="{{ __('Make your columns the default') }}">
            {{ __('Column choices apply to the statement in front of you. When the selection differs from the organization default, a Save as default columns button appears — select it and every statement of that type starts with those columns, including the PDF and the emailed copy. Saving the default takes the same access as Settings → Invoices. The sales rep is never offered: it is internal, and stays off everything the customer receives.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('The emailed statement carries the PDF and a one-click link to the live statement in the') }}
            <a class="underline" href="{{ route('docs.customer-portal') }}" wire:navigate>{{ __('Customer portal') }}</a>{{ __('. Replies go to the address set under Settings → Invoices — the email form shows it. Sending a statement by hand works even for a customer whose automated invoice emails are turned off, and does not change that setting.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('Why the statement always matches the aging report') }}">
            {{ __('An Open invoices statement’s rows always add up to the customer’s balance in Accounts Receivable. Invoices from before the Start date are carried in the Balance forward row, and if the ledger balance differs from the open invoices — because of a credit memo, an unapplied payment, or a journal entry posted to Accounts Receivable — one extra row, Credits on account or Other balance, absorbs the difference, so the total due equals the aging total.') }}
        </x-docs.callout>

        {{-- ────────────────────── Payment reminders ─────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Payment reminders') }}</flux:heading>
        <flux:text>
            {{ __('LineLedger can chase overdue invoices for you. A built-in four-step ladder emails the customer a friendly nudge three days before the due date, then follow-ups one, seven, and fourteen days after it — each one a little firmer. When a recurring schedule posts an invoice after its due date, the follow-ups count from the day it was posted. Once a customer is opted in, reminders run on their own every morning, so collections keep moving without anyone remembering to send them.') }}
        </flux:text>
        <flux:text>
            {{ __('Automated reminders are off for every customer until you turn them on. Open the customer, go to the Payment & billing tab, and switch on Send payment reminders under Email preferences. The neighbouring switch, Email invoices to this customer, is separate — it covers invoices generated by a recurring schedule. LineLedger never emails a customer unless one of these is on; sending an invoice or a statement by hand always works regardless.') }}
        </flux:text>
        <flux:text>
            {{ __('After that, a reminder only goes out when it makes sense: the invoice is still open with a balance owing, reminders are switched on for that invoice, and the customer has an email address on file. Every reminder quotes what is still owed on the invoice after payments and after any credit on the customer’s account, which counts against the oldest invoices first. A customer whose credit covers everything gets no reminder.') }}
        </flux:text>

        <p><strong>{{ __('To work today’s reminders by hand:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Sales → Invoices and select Reminders — the bell button at the top of the list.') }}</li>
            <li>{{ __('Review the invoices that are due for a reminder today. Switch on Show reminders-off customers to also see the ones the morning run will skip.') }}</li>
            <li>{{ __('Select Send now to email a reminder immediately, Skip to stop reminders for that one invoice, or Turn off reminders to stop the automated ones for everything that customer owes.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/customers/reminders-worklist.png') }}"
            alt="{{ __('The Payment reminders worklist listing invoices due for a reminder with Send now, Skip, and Turn off reminders actions') }}"
            caption="{{ __('The Payment reminders worklist. Opted-in reminders also send automatically each morning — this page is for working them by hand.') }}"
        />

        <x-docs.callout type="tip">
            {{ __('Skip turns reminders off for that one invoice for good: it gets no more reminders and drops off this worklist, even with Show reminders-off customers on, so Send now is no longer available for it — and there is no switch to turn them back on. Turn off reminders turns the automated ones off for that customer across every invoice. It writes the same switch as the customer form, so while someone else has that customer open for editing it is refused with an error message. After Turn off reminders, the customer’s invoices still appear when you switch on Show reminders-off customers, and Send now still works for them — it is an explicit, one-off send that leaves the customer’s preference untouched.') }}
        </x-docs.callout>

        {{-- ──────────────────────── Related reports ──────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Reports tied to this area') }}</flux:heading>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('AR Aging — open balances bucketed by how overdue they are.') }}</li>
            <li>{{ __('Open Invoices — every unpaid invoice and its balance, with “Close ledger-settled” for imported books.') }}</li>
            <li>{{ __('Contact statement — every transaction with a single customer over a date range, with Statement… and Edit customer buttons at the top.') }}</li>
            <li>{{ __('Sales by Customer and Sales by Rep — revenue per customer or per sales rep over a period, net of credit memos; select a rep to drill down to the invoices behind the total.') }}</li>
            <li>{{ __('Sales Tax — tax collected on customer invoices, ready for filing.') }}</li>
        </ul>
        <flux:text>
            {{ __('All of these are described under') }}
            <a class="underline" href="{{ route('docs.reports') }}" wire:navigate>{{ __('Reports') }}</a>{{ __('.') }}
        </flux:text>
    </x-pages::docs.layout>
</section>
