<?php

use App\Actions\Banking\SaveCheque;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use App\Services\Posting\ChequePoster;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

/*
 * Downloads that print a status or a transaction type, each with a voided
 * cheque in the range, in both languages. "Void" is a status here, so French
 * says "Annulé" and not the button's "Annuler".
 */

beforeEach(function () {
    $this->user = User::factory()->create(['email_verified_at' => now()]);
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->vendor = Contact::create(['display_name' => 'Crossroads Services', 'is_vendor' => true]);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    foreach (['CHQ-KEPT' => 12500, 'CHQ-VOID' => 40000] as $number => $cents) {
        $cheque = app(SaveCheque::class)->handle([
            'bank_account_id' => $bank->id,
            'cheque_no' => $number,
            'cheque_date' => '2026-08-04',
            'payee_contact_id' => $this->vendor->id,
            'payee_name' => null,
            'memo' => $number,
            'lines' => [['account_id' => $expense->id, 'description' => 'Services', 'amount_cents' => $cents]],
        ]);
        app(ChequePoster::class)->post($cheque);
    }

    app(ChequePoster::class)->void($cheque->fresh(), CarbonImmutable::parse('2026-08-05'));
});

afterEach(function () {
    app()->forgetInstance('current_company');
    Locales::apply('en');
});

/**
 * The rows of a download, without its heading rows.
 *
 * @return list<list<string>>
 */
function frenchMessagesDownload(Testable $page, string $method): array
{
    $effect = $page->call($method)->effects['download'];
    $content = (string) base64_decode((string) $effect['content']);

    if (str_ends_with($effect['name'], '.csv')) {
        $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim($content)));

        return array_slice($rows, 1);
    }

    $path = tempnam(sys_get_temp_dir(), 'export');
    file_put_contents($path, $content);

    try {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_map(fn (mixed $cell): string => $cell instanceof DateTimeInterface
                    ? $cell->format('Y-m-d') : (string) $cell, $row->toArray());
            }
        }

        $reader->close();

        return $rows;
    } finally {
        @unlink($path);
    }
}

dataset('export languages', [
    'English' => ['en', 'Cheque', 'Void', 'Voided'],
    'French' => ['fr', 'Chèque', 'Annulé', 'Annulé'],
]);

it('exports the vendor activity report with a voided cheque', function (string $locale, string $type, string $void) {
    Locales::apply($locale);
    $this->user->update(['locale' => $locale]);

    foreach (['exportCsv', 'exportXlsx'] as $method) {
        $rows = collect(frenchMessagesDownload(
            Livewire::withQueryParams(['start' => '2026-01-01', 'end' => '2026-12-31'])
                ->test('pages::reports.vendor-activity', ['company' => $this->company]),
            $method,
        ));

        $voided = $rows->first(fn (array $row): bool => in_array('CHQ-VOID', $row, true));
        $kept = $rows->first(fn (array $row): bool => in_array('CHQ-KEPT', $row, true));

        expect($voided[2])->toBe($type, $method)
            ->and($voided[8])->toBe($void, $method)
            ->and($kept[2])->toBe($type, $method)
            ->and($kept[8] ?? '')->toBe('', $method);
    }
})->with('export languages');

it('exports the journal entries with a voided cheque', function (string $locale, string $type, string $void, string $voided) {
    Locales::apply($locale);
    $this->user->update(['locale' => $locale]);

    foreach (['exportCsv', 'exportXlsx'] as $method) {
        $rows = collect(frenchMessagesDownload(
            Livewire::withQueryParams(['start' => '2026-01-01', 'end' => '2026-12-31'])
                ->test('pages::journal.index', ['company' => $this->company]),
            $method,
        ));

        // The cheque's own entry, not the one that reversed it.
        $row = $rows->first(fn (array $row): bool => ($row[0] ?? '') === '2026-08-04' && str_contains($row[5] ?? '', 'CHQ-VOID'));

        expect($row[2])->toBe($type, $method)
            ->and($row[11])->toBe($voided, $method);
    }
})->with('export languages');

it('exports the transactions report by type with a voided cheque', function (string $locale, string $type) {
    Locales::apply($locale);
    $this->user->update(['locale' => $locale]);

    foreach (['exportCsv', 'exportXlsx'] as $method) {
        $rows = frenchMessagesDownload(
            Livewire::withQueryParams(['start' => '2026-01-01', 'end' => '2026-12-31'])
                ->test('pages::reports.transactions', ['company' => $this->company])
                ->set('groupBy', 'source'),
            $method,
        );

        $voided = collect($rows)->filter(fn (array $row): bool => ($row[1] ?? '') === '2026-08-04'
            && str_contains($row[5] ?? '', 'CHQ-VOID'));

        expect($voided)->toHaveCount(1, $method)
            ->and($voided->first()[0])->toBe($type, $method);
    }
})->with('export languages');
