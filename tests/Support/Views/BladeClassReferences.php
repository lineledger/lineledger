<?php

namespace Tests\Support\Views;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use Livewire\Compiler\Parser\SingleFileParser;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * The classes named in a view's PHP, read from what Livewire and Blade compile
 * it to: a page component's class, and every {{ }}, @php, directive and
 * component attribute. PHPStan doesn't read views, so a class used by its short
 * name without a `use` line only shows up when that line runs.
 */
final class BladeClassReferences
{
    /**
     * @return list<string> "line: Name" for every class that doesn't exist
     */
    public static function missing(string $path): array
    {
        $source = (string) file_get_contents($path);
        $missing = [];

        foreach (self::compiled($path, $source) as $php) {
            foreach (self::classNames($php) as $name) {
                if (! class_exists($name) && ! interface_exists($name) && ! trait_exists($name)) {
                    $missing[$name] = self::lineOf($name, $source).': '.$name;
                }
            }
        }

        return array_values($missing);
    }

    /** @return list<string> The PHP that runs for this view. */
    private static function compiled(string $path, string $source): array
    {
        // A page component: a class, and a template that gets the class's `use` lines.
        if (preg_match('/^\s*<\?php\b.*?\bnew\b[^;{]*\bclass\b/s', $source) === 1) {
            $component = SingleFileParser::parse(app('livewire.compiler'), $path);

            return [
                $component->generateClassContents(),
                Blade::compileString($component->generateViewContents()),
                Blade::compileString((string) $component->generatePlaceholderContents()),
            ];
        }

        return [Blade::compileString($source)];
    }

    /** @return list<string> Every class, interface, trait or enum the code names, in full. */
    private static function classNames(string $php): array
    {
        $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($php) ?? [];
        $statements = (new NodeTraverser(new NameResolver))->traverse($statements);

        // An imported name that nothing uses does no harm, and a function,
        // constant or namespace isn't a class.
        $skipped = [];
        foreach ((new NodeFinder)->find($statements, fn (Node $node): bool => $node instanceof Node\Stmt\Use_
            || $node instanceof Node\Stmt\GroupUse || $node instanceof Node\Stmt\Namespace_
            || $node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\ConstFetch) as $node) {
            $names = match (true) {
                $node instanceof Node\Stmt\GroupUse => [$node->prefix, ...array_map(fn ($use) => $use->name, $node->uses)],
                $node instanceof Node\Stmt\Use_ => array_map(fn ($use) => $use->name, $node->uses),
                default => [$node->name],
            };

            foreach ($names as $name) {
                if ($name instanceof Node\Name) {
                    $skipped[spl_object_id($name)] = true;
                }
            }
        }

        $names = [];
        foreach ((new NodeFinder)->findInstanceOf($statements, Node\Name::class) as $name) {
            if (! isset($skipped[spl_object_id($name)]) && ! $name->isSpecialClassName()) {
                $names[] = $name->toString();
            }
        }

        return array_values(array_unique($names));
    }

    /** The compiled code has other line numbers, so look the name up in the file. */
    private static function lineOf(string $name, string $source): int
    {
        foreach (explode("\n", $source) as $index => $line) {
            if (! str_starts_with(ltrim($line), 'use ')
                && preg_match('/(?<![\w$>])'.preg_quote(Str::afterLast($name, '\\'), '/').'\b/', $line) === 1) {
                return $index + 1;
            }
        }

        return 0;
    }
}
