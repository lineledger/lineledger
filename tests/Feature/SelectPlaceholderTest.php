<?php

use Illuminate\Support\Facades\File;

/*
 * flux:select's placeholder is a disabled option. Livewire deselects it while the
 * bound property is null, so the browser shows the first real option although nothing
 * is saved, and choosing the option already shown sends nothing (#536). Start the list
 * with <flux:select.option value=""> instead.
 */
it('gives no bound select a placeholder the browser skips', function () {
    $checked = 0;
    $offenders = [];

    foreach (File::allFiles(resource_path('views')) as $file) {
        preg_match_all('/<flux:select(?=\s)(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $file->getContents(), $tags);

        foreach ($tags[0] as $tag) {
            if (! str_contains($tag, 'wire:model')) {
                continue;
            }

            $checked++;

            if (preg_match('/\s:?placeholder=/', $tag) === 1) {
                $offenders[] = $file->getRelativePathname();
            }
        }
    }

    expect($checked)->toBeGreaterThan(100)
        ->and($offenders)->toBe([], 'Use an empty flux:select.option instead of placeholder: '.implode(', ', $offenders));
});
