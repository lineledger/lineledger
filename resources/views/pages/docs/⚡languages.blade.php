<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Documentation — Languages')] class extends Component {}; ?>

<section class="w-full p-6">
    <x-pages::docs.layout
        :heading="__('Languages')"
        :subheading="__('Work in English or French, and send each customer documents in their own language.')"
    >
        <flux:text>
            {{ __('LineLedger speaks English and French. The language is chosen in three separate places, and they do not affect one another: each person picks the language of the app they work in, each organization picks the language its documents go out in, and each customer can override that with a language of their own. A bookkeeper can work in English all day and still send a Montréal client invoices in French.') }}
        </flux:text>

        {{-- ───────────────────────── Your interface language ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Your interface language') }}</flux:heading>
        <flux:text>
            {{ __('The language of the app itself — menus, forms, on-screen reports, and this documentation — is a personal setting. It follows you into every organization you belong to and changes nothing for your teammates.') }}
        </flux:text>

        <p><strong>{{ __('To change your interface language:') }}</strong></p>
        <ol class="list-decimal ps-6 space-y-1">
            <li>{{ __('Open Settings → Profile.') }}</li>
            <li>{{ __('Choose English or Français under Interface language. Default follows the server’s default language, which is English unless the person running your LineLedger site has changed it.') }}</li>
            <li>{{ __('Select Save. The new language applies from the next page you open.') }}</li>
        </ol>

        <x-docs.figure
            src="{{ asset('docs/screenshots/languages/profile-language.png') }}"
            alt="{{ __('Settings → Profile with the Name and Email fields and Français chosen in the Interface language list, above the Save button') }}"
            caption="{{ __('Settings → Profile. The interface language is yours alone; it does not change what your customers receive.') }}"
        />

        <flux:text>
            {{ __('Before you sign in, the sign-in, registration, and password screens show an English · Français switcher below the form. Choosing a language there is remembered by that browser. Once you are signed in, your profile setting wins; if you have never set one, the browser’s choice applies, and failing that the server default.') }}
        </flux:text>

        {{-- ───────────────────────── Document language ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('An organization’s document language') }}</flux:heading>
        <flux:text>
            {{ __('Every organization has a Document language: the language of the invoices, estimates, statements, and other forms it prints and emails, of those emails themselves, and of its customer payment portal. The Owner, or anyone whose role can change organization settings, sets it on the organization’s edit page under Settings → Organizations, just above Paper size, Money format and Timezone.') }}
        </flux:text>
        <flux:text>
            {{ __('A new organization in Quebec starts in French. Anywhere else it starts in the language of the person who created it, so someone working in French who sets up an Ontario or UK organization gets French documents — check the setting after creating one. Organizations that existed before languages were added start in English.') }}
        </flux:text>
        <flux:text>
            {{ __('Reports you download, print or email as a PDF — the income statement, balance sheet, trial balance, agings, sales tax, payroll summaries and the rest — print in the document language too, whatever language you use LineLedger in, so a French organization’s financial statements come out in French. The report on screen stays in your own language. Combined reports across several organizations print in your own language, since each organization has its own.') }}
            {{ __('A pay statement you open from a pay run prints in the organization’s document language, whatever language you use LineLedger in. The one an employee opens is in the language of their portal.') }}
        </flux:text>
        <flux:text>
            {{ __('Amounts follow the organization’s Money format, set on the same page. Left on Automatic, each document uses the format of its own language: 1 234,56 $ in French and $1,234.56 in English, so a French invoice and an English one from the same organization each read the way their reader expects. Pick a format to use it on every document, whatever its language. It covers invoices and the other forms, statements, report PDFs and the amounts in customer emails. Screens keep 1,234.56, and cheques and slips printed on the official CRA and Revenu Québec forms keep those forms’ layout.') }}
            {{ __('You can type an amount either way: 1,234.56, 1234,56 and 1 234,56 are all the same amount. A comma followed by three digits is a thousands separator, so 1,234 is one thousand two hundred thirty-four.') }}
        </flux:text>

        {{-- ───────────────────────── Customer language ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('A customer’s language') }}</flux:heading>
        <flux:text>
            {{ __('A customer can have a Document language of their own, on the Payment & billing tab of the customer form. Leave it on Organization default and the customer gets the organization’s language; pick English or Français and that customer’s invoices, estimates, credit memos, sales orders, receipts, and statements print in it, the emails that carry them are written in it, and their portal opens in it.') }}
        </flux:text>
        <flux:text>
            {{ __('Vendors have no language setting, so bills, purchase orders, vendor credits, and bill payments print in the organization’s document language.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/languages/invoice-french.png') }}"
            alt="{{ __('An invoice PDF printed in French, headed FACTURE, with Facturer à, the dates, the totals labelled in French, and a total of 378,00 $') }}"
            caption="{{ __('The same invoice for a customer whose document language is Français. With Money format on Automatic, amounts are written the French way too (378,00 $); the figures, accounts, and numbers are identical.') }}"
        />

        <x-docs.callout type="note" heading="{{ __('Dates on French documents') }}">
            {{ __('A document in French prints its dates as year-month-day (2026-03-04), which reads the same way in both languages. A UK organization’s day-first dates (04/03/2026) are kept as they are in French too.') }}
        </x-docs.callout>

        {{-- ───────────────────────── Portals ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('The portals') }}</flux:heading>
        <flux:text>
            {{ __('The customer payment portal opens in the signed-in customer’s document language, or in the organization’s when the customer has none. Its pages carry the same English · Français switcher, so a customer can change it themselves; their choice is remembered by their browser and overrides the setting on their record. Adding ?lang=fr or ?lang=en to any portal address does the same thing.') }}
        </flux:text>

        <x-docs.figure
            src="{{ asset('docs/screenshots/languages/portal-switcher.png') }}"
            alt="{{ __('The customer portal sign-in screen in French, with the organization’s name at the top left and the English · Français switcher at the top right') }}"
            caption="{{ __('The customer portal in French. The switcher at the top right lets a customer change language for themselves.') }}"
        />

        <flux:text>
            {{ __('The employee portal has no switcher of its own. It follows a language already chosen in that browser, then the organization’s document language.') }}
        </flux:text>

        {{-- ───────────────────────── Email ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Email') }}</flux:heading>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('Emails to a customer — a sent invoice, a payment reminder, a statement — are written in that customer’s document language.') }}</li>
            <li>{{ __('Notifications to a person with an account use their interface language, or the server default if they have none.') }}</li>
            <li>{{ __('An invitation to join an organization is written in the invitee’s interface language when they already have an account, and in the organization’s document language when they do not.') }}</li>
            <li>{{ __('A report you email from the Reports area is written in the organization’s document language.') }}</li>
        </ul>

        {{-- ───────────────────────── Names ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Account and tax names') }}</flux:heading>
        <flux:text>
            {{ __('The accounts, tax codes, tax agencies, and payment methods a new organization starts with are stored in English and shown in your interface language: Chequing reads Compte de chèques and QST-QC reads TVQ for someone working in French, while a teammate working in English still sees Chequing. Names you add or rename yourself are shown as you typed them.') }}
        </flux:text>

        {{-- ───────────────────────── What stays in English ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('What stays in English') }}</flux:heading>
        <flux:text>
            {{ __('A few things print in English whatever language is chosen:') }}
        </flux:text>
        <ul class="list-disc ps-6 space-y-1">
            <li>{{ __('The official donation receipt.') }}</li>
            <li>{{ __('Slips printed on the government’s own form: the CRA’s T4 is bilingual, and the RL-1 slip and summary are in French, as Revenu Québec publishes them.') }}</li>
            <li>{{ __('Amounts on screen, which keep the 1,234.56 style in French too. Printed documents and customer emails follow the organization’s Money format instead.') }}</li>
            <li>{{ __('Most headings in Excel and CSV exports. The report PDFs are translated.') }}</li>
            <li>{{ __('The screenshots on these documentation pages, which were taken in English.') }}</li>
        </ul>
        <flux:text>
            {{ __('When something stops, such as a recurring invoice, the page that says why translates the reason for each person. A reason that quotes a name, a date or an amount, such as opening balances dated in a closed period, is written once instead, in the organization’s document language.') }}
        </flux:text>

        {{-- ───────────────────────── Related pages ───────────────────────── --}}
        <flux:heading size="lg" class="mt-8">{{ __('Related pages') }}</flux:heading>
        <ul class="list-disc ps-6 space-y-1">
            <li><a class="underline" href="{{ route('docs.settings') }}" wire:navigate>{{ __('Settings') }}</a> — {{ __('your profile and the organization’s edit page.') }}</li>
            <li><a class="underline" href="{{ route('docs.customers') }}" wire:navigate>{{ __('Customers') }}</a> — {{ __('the customer form and sending invoices and statements.') }}</li>
            <li><a class="underline" href="{{ route('docs.customer-portal') }}" wire:navigate>{{ __('Customer portal') }}</a> — {{ __('what customers see once they sign in.') }}</li>
        </ul>
    </x-pages::docs.layout>
</section>
