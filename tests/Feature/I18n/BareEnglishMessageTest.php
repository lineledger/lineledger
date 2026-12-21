<?php

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

/*
 * A refusal, a toast or a form error is read by the person using the app, so
 * its text goes through __() (and lang/fr.json has the French). This scan finds
 * the ones written as a bare English string: the message of a thrown exception,
 * Flux::toast(), addError(), ValidationException::withMessages() and abort().
 *
 * Exceptions that report a programming mistake (LogicException and the like)
 * and 404s, whose page has its own words, are left out by class. Code that only
 * an operator, a log or an API client reads is left out by path, below.
 */

/** Nobody using the app reads these. */
const BARE_ENGLISH_EXEMPT_PATHS = [
    // Printed in a terminal or written to the log.
    'app/Console/',
    'app/Actions/Companies/PurgeCompany.php',
    'app/Jobs/GenerateRecurringDocumentsForCompany.php',
    'app/Services/Restore/OlderBundleCorrections.php',
    'app/Exceptions/Payroll/MissingPayrollConstantsException.php', // userMessage() is what a person reads
    'app/Services/Backup/',
    'app/Services/Proof/',
    'app/Services/Restore/AttachmentImporter.php',
    'app/Services/Restore/BundleExtractor.php',
    'app/Services/Restore/CompanyImporter.php',
    'app/Services/Restore/JsonlTableReader.php',
    'app/Support/Storage/',
    'app/Services/AttachmentService.php',

    // Answers to a program: the REST API, the AI tools, webhooks from others.
    'app/Http/Controllers/Api/',
    'app/Http/Controllers/Inbound/',
    'app/Http/Controllers/Stripe/WebhookController.php',
    'app/Http/Middleware/AuthenticateApiKey.php',
    'app/Http/Middleware/BindMcpCompany.php',
    'app/Http/Requests/Api/',
    'app/Mcp/',
    'app/Support/Api/',
];

/** A mistake in the code, not something the person did. */
const BARE_ENGLISH_EXEMPT_EXCEPTIONS = [
    'DomainException', 'InvalidArgumentException', 'LogicException', 'NotFoundHttpException',
];

/** The English words an expression would print, or null when it has none. */
function bareEnglishText(?Node $expression): ?string
{
    $isProse = fn (string $text): bool => preg_match('/[A-Za-z]{2,} [A-Za-z…]{2,}|^[A-Z][a-z]+[.!]$/u', $text) === 1;

    return match (true) {
        $expression instanceof Node\Scalar\String_ => $isProse($expression->value) ? $expression->value : null,
        $expression instanceof Node\Scalar\InterpolatedString => ($text = implode('', array_map(
            fn (Node $part): string => $part instanceof Node\InterpolatedStringPart ? $part->value : '…',
            $expression->parts,
        ))) !== '' && $isProse($text) ? $text : null,
        $expression instanceof Node\Expr\BinaryOp\Concat => bareEnglishText($expression->left) ?? bareEnglishText($expression->right),
        $expression instanceof Node\Expr\Ternary => bareEnglishText($expression->if) ?? bareEnglishText($expression->else),
        $expression instanceof Node\Expr\BinaryOp\Coalesce => bareEnglishText($expression->right),
        $expression instanceof Node\Expr\Match_ => collect($expression->arms)
            ->map(fn (Node\MatchArm $arm): ?string => bareEnglishText($arm->body))->filter()->first(),
        $expression instanceof Node\Expr\Array_ => collect($expression->items)
            ->map(fn (?Node\ArrayItem $item): ?string => bareEnglishText($item?->value))->filter()->first(),
        $expression instanceof Node\Expr\FuncCall && $expression->name instanceof Node\Name
            && $expression->name->toString() === 'sprintf' => bareEnglishText($expression->args[0]->value ?? null),
        default => null,
    };
}

/** @return list<Node\Expr> The expressions in a call that hold its message. */
function bareEnglishMessageArguments(Node $node): array
{
    $argument = function (array $args, int $position, string $name): array {
        foreach ($args as $index => $arg) {
            if ($arg instanceof Node\Arg && ($arg->name?->toString() === $name || ($arg->name === null && $index === $position))) {
                return [$arg->value];
            }
        }

        return [];
    };

    if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name) {
        $class = $node->class->getLast();

        return (str_ends_with($class, 'Exception') || in_array($class, ['self', 'static'], true))
            && ! in_array($class, BARE_ENGLISH_EXEMPT_EXCEPTIONS, true)
                ? $argument($node->args, 0, 'message') : [];
    }

    if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
        return match ([$node->class->getLast(), $node->name->toString()]) {
            ['Flux', 'toast'] => [...$argument($node->args, 0, 'text'), ...$argument($node->args, 1, 'heading')],
            ['ValidationException', 'withMessages'] => $argument($node->args, 0, 'messages'),
            default => [],
        };
    }

    if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toString() === 'addError') {
        return $argument($node->args, 1, 'message');
    }

    if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
        return match ($node->name->toString()) {
            'abort' => $argument($node->args, 1, 'message'),
            'abort_if', 'abort_unless' => $argument($node->args, 2, 'message'),
            default => [],
        };
    }

    return [];
}

/** @return list<string> "line: text" for every bare English message in the source. */
function bareEnglishMessages(string $source, bool $isException = false): array
{
    $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];

    $found = [];

    foreach ((new NodeFinder)->find($ast, fn (Node $node): bool => $node instanceof Node\Expr) as $node) {
        // new self(…) is an exception only inside one.
        if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name
            && in_array($node->class->toString(), ['self', 'static'], true) && ! $isException) {
            continue;
        }

        foreach (bareEnglishMessageArguments($node) as $argument) {
            if (($text = bareEnglishText($argument)) !== null) {
                $found[] = $node->getStartLine().': '.$text;
            }
        }
    }

    return $found;
}

it('puts every message a person reads through the translator', function () {
    $offenders = [];

    foreach (Finder::create()->files()->in([app_path(), resource_path('views')])->name('*.php') as $file) {
        $path = substr($file->getPathname(), strlen(base_path()) + 1);

        if (collect(BARE_ENGLISH_EXEMPT_PATHS)->contains(fn (string $exempt): bool => str_starts_with($path, $exempt))) {
            continue;
        }

        $source = $file->getContents();

        // A page file is its PHP component first, then the Blade template.
        if (str_ends_with($path, '.blade.php')) {
            if (! str_starts_with($source, '<?php')) {
                continue;
            }

            $source = explode("\n?>", $source, 2)[0];
        }

        foreach (bareEnglishMessages($source, str_starts_with($path, 'app/Exceptions/')) as $message) {
            $offenders[] = $path.':'.$message;
        }
    }

    expect($offenders)->toBe([], "Wrap these in __() and add the French to lang/fr.json:\n".implode("\n", $offenders));
});

it('recognizes a bare message in each form it can take', function (string $code) {
    expect(bareEnglishMessages('<?php '.$code))->toHaveCount(1);
})->with([
    "throw new PostingValidationException('This bill is already posted.');",
    'throw new RuntimeException("Row {$n} is not valid.");',
    "throw new RuntimeException('Cheque '.\$no.' is already used.');",
    "throw new RuntimeException(sprintf('Row %d is missing a date.', \$n));",
    "Flux::toast(variant: 'success', text: 'Saved the invoice.');",
    "Flux::toast(variant: 'success', text: \$posted ? \$label.' has been posted.' : __('Draft saved.'));",
    "\$this->addError('lines', 'Add at least one line.');",
    "throw ValidationException::withMessages(['lines' => 'Add at least one line.']);",
    "abort_if(true, 403, 'Voided bills cannot be edited.');",
]);

it('accepts translated messages and programming errors', function (string $code) {
    expect(bareEnglishMessages('<?php '.$code))->toBe([]);
})->with([
    "throw new PostingValidationException(__('This bill is already posted.'));",
    "throw new LogicException('Load the line through withAmounts() first.');",
    "Flux::toast(variant: 'success', text: __('Draft saved.'));",
    "Flux::toast(variant: 'danger', text: \$e->getMessage());",
    "\$this->addError('lines', \$e->getMessage());",
    'abort(404);',
]);
