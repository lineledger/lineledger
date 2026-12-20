<?php

use Symfony\Component\Finder\Finder;
use Tests\Support\Views\BladeClassReferences;

/*
 * PHPStan doesn't read Blade, so a page that names a class without importing it
 * passes every check until someone reaches that line. This compiles every view
 * the way Livewire and Blade do and looks up each class the code names.
 */

it('names only classes that exist in every view', function () {
    $missing = [];
    $scanned = 0;

    foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php')->sortByName() as $file) {
        $scanned++;

        foreach (BladeClassReferences::missing($file->getPathname()) as $reference) {
            $missing[] = $file->getRelativePathname().':'.$reference;
        }
    }

    expect($scanned)->toBeGreaterThan(500)
        ->and($missing)->toBe([], "These views use a class without importing it:\n  ".implode("\n  ", $missing));
});

it('finds a class used without an import', function (string $view, array $expected) {
    $path = tempnam(sys_get_temp_dir(), 'view').'.blade.php';
    file_put_contents($path, $view);

    try {
        expect(BladeClassReferences::missing($path))->toBe($expected);
    } finally {
        @unlink($path);
        @unlink(substr($path, 0, -strlen('.blade.php')));
    }
})->with([
    'in a page component' => [<<<'BLADE'
        <?php

        use App\Models\Company;
        use Livewire\Component;

        new class extends Component
        {
            public Company $company;

            public function label(): string
            {
                return StatusCopy::void();
            }
        };
        ?>
        <div>{{ Company::count() }} {{ $this->label() }}</div>
        BLADE, ['12: StatusCopy']],
    'in a page component’s template' => [<<<'BLADE'
        <?php

        use Livewire\Component;

        new class extends Component {};
        ?>
        <div>{{ InvoiceStatus::Void->label() }}</div>
        BLADE, ['7: InvoiceStatus']],
    'in a directive, a @php block and a component attribute' => [<<<'BLADE'
        @if ($invoice instanceof Invoice)
            @php $money = new Money(0); @endphp
            <flux:badge :color="InvoiceStatus::Void->value">{{ $money }}</flux:badge>
        @endif
        BLADE, ['1: Invoice', '2: Money', '3: InvoiceStatus']],
    'under a name that does not exist' => [<<<'BLADE'
        {{ \App\Enums\InvoiceStat::Void->label() }}
        BLADE, ['1: App\Enums\InvoiceStat']],
    'not when it is imported, written in full or an alias Laravel provides' => [<<<'BLADE'
        @use(App\Enums\InvoiceStatus)
        {{ InvoiceStatus::Void->label() }} {{ \App\Enums\BillStatus::Void->label() }} {{ Str::upper('x') }} {{ PHP_EOL }}
        @php /* StatusCopy::void() */ $name = 'StatusCopy::void()'; @endphp
        BLADE, []],
]);
