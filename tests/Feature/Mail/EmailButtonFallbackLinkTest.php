<?php

use App\Enums\CustomerStatementType;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Notifications\Portal\EmployeePortalLoginLinkNotification;
use App\Notifications\Sales\CustomerStatementNotification;
use App\Notifications\Sales\EstimateSharedNotification;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Notifications\Sales\InvoiceSharedNotification;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->company = Company::factory()->create(['name' => 'Acme Books']);
    app()->instance('current_company', $this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('shows the address under the button as a link, and alone in the plain-text part', function (string $email, string $locale) {
    // Underscores and an ampersand: both are easy to mangle on the way through Markdown.
    $url = 'https://pay.test/a_b_c?one=1&two=_2_';
    $this->company->forceFill(['locale' => $locale])->save();
    $contact = Contact::factory()->create(['is_customer' => true]);
    $invoice = fn () => Invoice::create(['contact_id' => $contact->id, 'invoice_no' => 'INV-1', 'invoice_date' => '2026-05-01', 'due_date' => '2026-05-31', 'total_cents' => 10000]);

    app()->setLocale($locale);
    $sent = deliveredEmail(match ($email) {
        'invoice' => new InvoiceSharedNotification($invoice(), $this->company, $url, 'Thanks.'),
        'reminder' => new InvoiceReminderNotification($invoice(), $this->company, $url, 'Reminder', 'Please pay.'),
        'estimate' => new EstimateSharedNotification(
            Estimate::create(['contact_id' => $contact->id, 'estimate_no' => 'EST-1', 'estimate_date' => '2026-05-01']),
            $this->company, $url, 'Estimate', 'Have a look.',
        ),
        'statement' => new CustomerStatementNotification($contact, $this->company, CustomerStatementType::cases()[0], '2026-01-01', '2026-05-31', $url, 'Your statement.'),
        'pay portal' => new EmployeePortalLoginLinkNotification($url, $this->company, 15),
    });

    $html = new DOMDocument;
    @$html->loadHTML('<?xml encoding="utf-8"?>'.$sent->getHtmlBody());
    $links = collect(iterator_to_array($html->getElementsByTagName('a')))->filter(fn ($a) => trim($a->textContent) === $url);

    expect($links)->toHaveCount(1)
        ->and($links->first()->getAttribute('href'))->toBe($url)
        ->and($html->textContent)->not->toContain('](')
        ->and($html->textContent)->toContain(__('If you’re having trouble clicking the ":actionText" button, copy and paste the URL below into your web browser:', ['actionText' => match ($email) {
            'invoice', 'reminder' => __('View & pay invoice'),
            'estimate' => __('View estimate'),
            'statement' => __('View statement online'),
            'pay portal' => __('View my pay'),
        }]))
        ->and(preg_split('/\R/', $sent->getTextBody()))->toContain($url)
        ->and($sent->getTextBody())->not->toContain('](');
})->with(['invoice', 'reminder', 'estimate', 'statement', 'pay portal'])->with(['en', 'fr']);

it('never puts Markdown in the subcopy slot, which the layout prints as it is', function () {
    $raw = collect(File::allFiles(resource_path('views/emails')))
        ->filter(fn ($file) => preg_match('/<x-slot:subcopy>(?!\s*<x-mail::)/', $file->getContents()) === 1)
        ->map(fn ($file) => $file->getRelativePathname());

    expect($raw->values()->all())->toBe([]);
});
