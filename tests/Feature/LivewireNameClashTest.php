<?php

/*
 * In the browser, $wire.name resolves to a public property before a method
 * of the same name, so wire:click="name(1)" fails with "$wire.name is not a
 * function" and the click does nothing. Server-side tests call the method
 * directly and never notice. The attachment list's description editor broke
 * this way (a $editDescription property beside an editDescription() method).
 */

it('never gives a Livewire component a public method named like one of its public properties', function () {
    $clashes = [];
    $views = resource_path('views');

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($views, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        $name = $file->getFilename();

        if (! str_starts_with($name, '⚡') || ! str_ends_with($name, '.blade.php')) {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($views) + 1);
        $dotted = str_replace(['/', '⚡', '.blade.php'], ['.', '', ''], $relative);
        $component = str_starts_with($dotted, 'pages.')
            ? 'pages::'.substr($dotted, strlen('pages.'))
            : (string) preg_replace('/^components\./', '', $dotted);

        $class = new ReflectionClass(app('livewire.factory')->resolveComponentClass($component));

        $properties = array_map(
            fn (ReflectionProperty $property): string => $property->getName(),
            $class->getProperties(ReflectionProperty::IS_PUBLIC),
        );

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (in_array($method->getName(), $properties, true)) {
                $clashes[] = $relative.': '.$method->getName();
            }
        }
    }

    expect($clashes)->toBe([]);
});
