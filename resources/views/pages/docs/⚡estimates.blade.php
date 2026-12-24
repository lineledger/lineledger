<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documentation — Estimates')] class extends Component {}; ?>

<section class="w-full p-6">
    <x-pages::docs.layout
        :heading="__('Estimates')"
        :subheading="__('Send customers a price quote before any work is billed.')"
    >
        <flux:text>
            {{ __('An estimate is a quote — a proposed sale you send a customer before any money changes hands. Use it to put a price in front of someone and, once they say yes, turn it into the document that actually bills them. The examples below use our sample business, Demo Company Inc.') }}
        </flux:text>

        <flux:text>
            {{ __('Open Sales → Estimates from the sidebar to see the list — a non-profit organization sees the same group as Revenues. Each row shows the Date, the Estimate #, the Customer, the Expires date, the Total, and the current Status, newest first. Use the search box to find an estimate by number or customer name, and the status filter to show only Pending, Accepted, Rejected, Converted, or Expired estimates. Select the Estimate # to open it — on a narrow window, where the list shows as cards, select the card. An estimate you have emailed is marked Emailed.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/estimates/list.png') }}"
            alt="{{ __('The Estimates list showing one Pending quote for Riverside Cafe, with the search box and status filter above it') }}"
            caption="{{ __('The Estimates list. Search by estimate number or customer, or filter by status — including Expired, which the app works out from the expiry date.') }}"
        />

        <x-docs.callout type="note" heading="{{ __('Estimates never touch your books') }}">
            {{ __('An estimate is non-posting: creating, editing, accepting, or rejecting one does not create a journal entry, a receivable, or any inventory movement. Nothing hits your ledger until you convert the estimate into an invoice and post that invoice.') }}
        </x-docs.callout>

        <x-docs.callout type="note" heading="{{ __('Not seeing Estimates in the sidebar?') }}">
            {{ __('Estimates is a feature toggle, and whether it starts on depends on the industry you chose when you created the organization. The setup wizard’s Features step pre-ticks Estimates for Contractor / Construction, Manufacturing, and Professional services; for every other industry — including the default, General business — it starts off unless you tick it there. To change it later, open Settings → Organizations, select the organization, and flip the Estimates toggle in the Features section, then select Save. Turning it off only hides the sidebar entry — existing estimates are kept and reappear when you turn it back on.') }}
        </x-docs.callout>

        {{-- ───────────────────────── Create an estimate ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Create an estimate') }}</flux:heading>
        <flux:text>
            {{ __('Build an estimate the same way you build an invoice — the difference is that it only proposes a sale rather than recording one.') }}
        </flux:text>

        <p><strong>{{ __('To create an estimate:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Sales → Estimates, then select New estimate in the top-right corner.') }}</li>
            <li>{{ __('Choose the Customer. Start typing to search the list; if the name is not there yet, choose Add "…" as new customer and the customer record is created when you save. Picking a customer applies their default payment terms, and their Default tax codes (up to two) to any line that does not have one yet.') }}</li>
            <li>{{ __('The Estimate # (EST-000001 for your first one), the Date (today), and the Expires on date (30 days out) fill in automatically. Change any of them if you need to — a click anywhere in a date field opens the calendar.') }}</li>
            <li>{{ __('Optionally set Terms, a Sales rep, a Customer PO #, and Contract signed with (printed as “Contract with” next to the P.O. number), and add a Memo for your own reference — the memo shows on the estimate inside the app but is not printed. Sales rep only appears when the Employees feature is on, because reps are drawn from your employees.') }}</li>
            <li>{{ __('Add a Customer message if you want a note to appear on the printed estimate.') }}</li>
            <li>{{ __('On each line, choose the Account the sale belongs to — it is the one thing every line must have. Picking an Item first is a shortcut: it fills the Account, Description, Unit price, and Tax from the item’s defaults, and you can change any of them afterwards. Type a Description, set the Qty (it starts at 1) and the Unit price, and add a Service date, a Disc %, and Class or Location if you use them. The Amount calculates as you type. On a new organization the Tax, Service date, and Disc % columns are hidden: turn them on in the Fields menu described below.') }}</li>
            <li>{{ __('In the Tax cell, tick the tax codes that apply. A line takes up to two codes — for a province that charges GST and PST separately — and the totals under the grid show one row per tax code with its rate.') }}</li>
            <li>{{ __('Select Add line for more than one thing on the same quote — or press Tab from the last cell of the last line and a new line appears with the cursor already in it.') }}</li>
            <li>{{ __('Select Save estimate. The estimate opens so you can review it, send it, print it, or convert it. Save & send does the same and opens the send dialog, filled in; nothing is emailed until you select Send there.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/estimates/create.png') }}"
            alt="{{ __('A blank New estimate form: the Estimate #, Date and Expires on already filled in, the Customer still to choose, and one empty line in the grid') }}"
            caption="{{ __('The New estimate form. Account is required on every line; the Expires on date drives whether a pending estimate later shows as Expired.') }}"
        />

        <x-docs.callout type="note" heading="{{ __('Show only the fields you use') }}">
            {{ __('The Fields menu at the top right of the estimate form hides or shows Terms, Sales rep, Customer PO #, Contract signed with, Memo, and Customer message, and the Item, Qty, Service date, Discount, Tax, Account, Class, and Location columns. Columns does the same for the lines on the estimate’s page. Both use the same settings as invoices and credit memos, for everyone in the organization, so a change here shows there too, and hiding Item, Qty, or Tax also leaves it off the printed and emailed estimate. Hiding a field doesn’t clear what is in it. With Account hidden, a line without one uses the default sales account in Settings → Invoices, or else your first income account.') }}
        </x-docs.callout>

        <flux:text>
            {{ __('Subtotal and Discount items work here as on an invoice: a Subtotal adds up the lines above it, and a Discount takes a percentage or an amount off the line just above it (type 10% or 25.00 under Unit price). Payment items go on invoices only. See') }}
            <a class="underline" href="{{ route('docs.lists') }}" wire:navigate>{{ __('Subtotal, Discount and Payment items') }}</a>{{ __('.') }}
        </flux:text>

        <x-docs.callout type="tip" heading="{{ __('Unit price doubles as a calculator') }}">
            {{ __('Type an expression such as 120*8 or 1050+52.50 into the Unit price cell and a small tape shows each step; press Enter, or move to the next cell, to commit the result. It handles + − × ÷ with the usual precedence, and x, × and ÷ all work for multiply and divide. The Qty and Disc % cells take plain numbers.') }}
        </x-docs.callout>

        <x-docs.figure
            src="{{ asset('docs/screenshots/estimates/line-tax-codes.png') }}"
            alt="{{ __('A line’s Tax dropdown open with two tax codes ticked and the remaining codes greyed out, and two tax rows in the totals below the grid') }}"
            caption="{{ __('The Tax cell takes up to two codes per line. Once two are ticked the rest grey out, and each code gets its own row in the totals.') }}"
        />

        <flux:text>
            {{ __('A new estimate starts as Pending. You can come back and change it — open the estimate and choose Edit from the Actions menu — at any point until it has been converted. Escape takes you back to the previous page; if you have unsaved typing on the form it asks “Leave this page?” first. That behaviour is a per-user switch, Escape goes back, under Settings → Appearance.') }}
        </flux:text>

        <x-docs.callout type="note" heading="{{ __('One person edits an estimate at a time') }}">
            {{ __('If a teammate already has the estimate open for editing, you see who is editing instead of the form, and Accept, Reject, and the Convert actions wait until they are done. Anyone whose role can take over edit locks (Full Access, or the Owner) can take over.') }}
            <a class="underline" href="{{ route('docs.settings') }}" wire:navigate>{{ __('See Settings for how edit locks work.') }}</a>
        </x-docs.callout>

        <flux:heading size="md" class="mt-6">{{ __('Estimate numbers') }}</flux:heading>
        <flux:text>
            {{ __('The Estimate # is yours to change, on a new estimate or when editing an existing one. Each number must be unique within the organization — type one that is already in use and the form refuses to save and points at the field. The suggested number is always the next free one: the app takes the highest estimate number you have used, adds one, and skips past anything already taken. If you adopt your own format, such as Q-2026-001, the next new estimate continues that pattern instead of falling back to EST-.') }}
        </flux:text>

        {{-- ───────────────────────── Statuses ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Statuses') }}</flux:heading>
        <flux:text>
            {{ __('An estimate moves through Pending, Accepted, Rejected, and Converted as you and the customer work through it. Accepted and Rejected are set by the customer, through the link in an emailed estimate, or by you from the Actions menu; Converted is set for you when you convert the estimate.') }}
        </flux:text>

        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Pending — created and awaiting the customer’s decision. This is the starting status.') }}</li>
            <li>{{ __('Accepted — the customer has agreed to the quote.') }}</li>
            <li>{{ __('Rejected — the customer turned it down.') }}</li>
            <li>{{ __('Converted — you turned it into an invoice or a sales order; it is now locked.') }}</li>
        </ul>

        <x-docs.callout type="note" heading="{{ __('Expired is automatic') }}">
            {{ __('Expired is not a status you set. A Pending estimate shows as Expired on its own once the Expires on date has passed. An estimate you have already marked Accepted stays accepted even after that date. Leave Expires on blank and the estimate never expires.') }}
        </x-docs.callout>

        {{-- ───────────────────────── Email an estimate ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Email an estimate') }}</flux:heading>
        <flux:text>
            {{ __('Send the estimate to the customer from its own page. The email carries the PDF and a View estimate button that opens a page where they can read the estimate and accept or reject it, with no account or sign-in.') }}
        </flux:text>

        <p><strong>{{ __('To email an estimate:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open the estimate.') }}</li>
            <li>{{ __('Open the Actions menu in the top-right corner and choose Send by email.') }}</li>
            <li>{{ __('Check To, which starts from the customer’s email address. Separate several addresses with commas, and add CC or BCC if you need them — up to 10 addresses in all.') }} {{ __('Tick “CC my business email” to copy your organization’s email addresses, shown under the box.') }}</li>
            <li>{{ __('Change the Subject and Message if you like. The message starts from the customer’s own, on the Payment & billing tab of the customer form, or else from the one in Settings → Invoices.') }}</li>
            <li>{{ __('Select Send. The email is queued, and the estimate lists it under Emails with the date, the sender, and the recipients.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/estimates/send-dialog.png') }}"
            alt="{{ __('The Send estimate by email dialog with To, CC, BCC, Subject, and Message filled in') }}"
            caption="{{ __('The send dialog. Replies go to the address set under Settings → Invoices.') }}"
        />

        <flux:text>
            {{ __('When the customer answers online they give their name and can add a note. The estimate becomes Accepted or Rejected right away, and the answer appears under Emails with their name, the time, and the total they saw. Whoever sent the estimate is emailed the answer straight away; if they can no longer open estimates, the Owner is emailed instead. The customer can answer once, while the estimate is Pending; to change it after that, use the Actions menu.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/estimates/customer-page.png') }}"
            alt="{{ __('The customer’s page for an estimate, with the lines, the total, and the Accept estimate and Reject estimate buttons') }}"
            caption="{{ __('What the customer sees. If you change the estimate while they have it open, they are asked to reload before answering.') }}"
        />

        <x-docs.callout type="note" heading="{{ __('How long the link works') }}">
            {{ __('The link opens the estimate until the end of its Expires on date, or for 90 days when it has none. Move the date and links already sent follow it. Anyone with the link can open and answer the estimate, so send it only to people who may. Changing the estimate’s customer, or deleting it, turns its links off.') }}
        </x-docs.callout>

        {{-- ───────────────────── Accept or reject an estimate ──────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Accept or reject an estimate') }}</flux:heading>
        <flux:text>
            {{ __('A customer who answers through the link in an emailed estimate sets the status themselves. When they tell you another way, record their answer so the estimate’s status reflects where things stand. Either way only the status changes — nothing is posted to your books.') }}
        </flux:text>

        <p><strong>{{ __('To accept or reject an estimate:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open the estimate.') }}</li>
            <li>{{ __('Open the Actions menu in the top-right corner.') }}</li>
            <li>{{ __('Choose Accept to mark it Accepted straight away, or Reject and confirm to mark it Rejected.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/estimates/actions-menu.png') }}"
            alt="{{ __('A Pending estimate’s Actions menu open, showing Convert to sales order, Send by email, Print, Edit, Accept, Reject, and Delete') }}"
            caption="{{ __('The Actions menu on a Pending estimate: Convert to sales order, Send by email, Print, Edit, Accept, Reject, and Delete. On a narrow window, Convert to invoice moves in here too.') }}"
        />

        <x-docs.callout type="note">
            {{ __('Accept is offered only while the estimate is Pending; Reject is offered while it is Pending or Accepted. Accepting is optional — you can convert a still-Pending estimate straight to an invoice without marking it Accepted first. A Rejected estimate offers only Send by email, Print, Edit, and Delete. An Expired estimate cannot be converted, but it is still Pending underneath, so you can Accept it — it then shows as Accepted and can be converted — or edit it to push the Expires on date out.') }}
        </x-docs.callout>

        {{-- ───────────────────────── Convert to an invoice ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Convert an estimate to an invoice') }}</flux:heading>
        <flux:text>
            {{ __('When the customer says yes and you are ready to bill, convert the estimate. This is what finally moves the quote onto your books — by creating an invoice you can post.') }}
        </flux:text>

        <p><strong>{{ __('To convert an estimate to an invoice:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open the estimate you want to convert.') }}</li>
            <li>{{ __('Select Convert to invoice in the top-right corner and confirm.') }}</li>
            <li>{{ __('The app creates a Draft invoice and opens it for editing. It copies the customer, Terms, Sales rep, Customer PO #, Contract signed with, Memo, and Customer message, and every line — item, account, description, service date, quantity, unit price, discount, tax codes, and class or location. The invoice is dated today, its due date comes from the Terms, and the tax is recalculated at the tax codes’ current rates. The Expires on date is not carried over.') }}</li>
            <li>{{ __('Post the invoice when you are ready, or keep it as a draft to finish later.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/estimates/show.png') }}"
            alt="{{ __('An open Pending estimate for Riverside Cafe showing its status badge, the line items and totals, and the Convert to invoice button') }}"
            caption="{{ __('An open estimate. Convert to invoice creates a Draft invoice; the Actions menu also offers Convert to sales order. Once converted, the badge links to the document it became.') }}"
        />

        <flux:text>
            {{ __('An estimate can be converted only once, in one direction. Convert to a sales order instead — from the Actions menu — when the customer has committed but you will fulfill and bill over time; see') }}
            <a class="underline" href="{{ route('docs.sales-orders') }}" wire:navigate>{{ __('Sales orders') }}</a>{{ __('. Either way the estimate is marked Converted and linked to whatever it became, so the trail stays clear.') }}
        </flux:text>

        <x-docs.callout type="note">
            {{ __('Converting is one-way. The estimate stays Converted and cannot be converted a second time — not even if the invoice it became is later voided. Only if the invoice or sales order it became is deleted does the estimate show Converted document was deleted and offer Convert to invoice again, so you can bill the quote from scratch.') }}
        </x-docs.callout>

        {{-- ───────────────────────── Print an estimate ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Print an estimate') }}</flux:heading>
        <p><strong>{{ __('To print an estimate:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open the estimate.') }}</li>
            <li>{{ __('Open the Actions menu in the top-right corner and choose Print.') }}</li>
            <li>{{ __('The PDF opens in a new browser tab. Save it or print it from there.') }}</li>
        </ol>

        <flux:text>
            {{ __('The printed estimate carries an ESTIMATE title with the Date and Estimate #, Bill To and Ship To boxes filled from the customer’s billing and shipping addresses, and a strip showing Terms, Valid Until (the Expires on date), P.O. #, and Rep. The lines list the Description, Price Each, and Amount, followed by the Subtotal, one row per tax code with its rate, and the Total. A service date or line discount prints in small text under its line. The footer prints your GST/HST number, the Customer message, and the footer message.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/estimates/print.png') }}"
            alt="{{ __('The printed estimate PDF for Demo Company Inc. showing the ESTIMATE title, the Terms, Valid Until, P.O. # and Rep strip, the lines, per-tax-code totals, and the footer') }}"
            caption="{{ __('The printed estimate. Header, optional line columns, tax number, and footer message all come from Settings → Invoices.') }}"
        />

        <x-docs.callout type="note" heading="{{ __('Where the layout is set') }}">
            {{ __('The printed estimate shares its look with your invoices. Settings → Invoices controls the header — whether the document logo, name, legal name, address, phone, email, and website print — plus the optional Qty, Item, and Tax line columns, whether the tax registration number prints, and the footer message. Description, Price Each, and Amount always print. The logo itself is the Document logo on the organization’s edit page under Settings → Organizations, and the page size is the organization’s Paper size there: Letter in Canada and the United States unless you choose Legal or A4, and A4 elsewhere.') }}
        </x-docs.callout>

        <x-docs.callout type="note" heading="{{ __('What an estimate does not do') }}">
            {{ __('Estimates do not appear in the Customer portal — an emailed estimate has a page of its own — and are not available through the API. To get rid of an estimate, choose Delete from the Actions menu: it never touched your books, so it simply goes, and an invoice or sales order it became stays. Mark it Rejected instead if you would rather keep it on file with its history.') }}
        </x-docs.callout>
    </x-pages::docs.layout>
</section>
