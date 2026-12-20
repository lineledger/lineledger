<?php

/*
|--------------------------------------------------------------------------
| Whatever the app keeps for "the request" has a decision for batches
|--------------------------------------------------------------------------
| Everywhere else a request is a process, so something held for the request
| (a container instance bound by middleware, a scoped memo, a static) dies
| with it. POST /api/v1/batch runs up to fifty requests in one process:
| whatever such a holder keeps from one operation is there for the next,
| unless BatchRunner resets it.
|
| This test finds every holder of that kind under app/ and fails on one with
| no decision below. Adding a holder means adding a line here, with the reason:
|
|   reset     BatchRunner forgets it before every operation. The entry names
|             the text in BatchRunner.php that does it, and the test checks
|             the text is there.
|   flushed   It empties itself at the end of every operation, by its own
|             doing (say how).
|   survives  It is meant to outlive an operation, or holds nothing that
|             belongs to one (say why).
|
| What is scanned: `->scoped(` and `->singleton(` registrations, `->instance(`
| bindings, static properties, static variables in methods, and once().
| What is not: a memo in a property of an object that something long-lived
| holds. A new singleton is listed so that question gets asked of it.
*/

const BATCH_REQUEST_STATE_DECISIONS = [
    // ---- Bound for the request by the API middleware ------------------------
    "instance 'current_company'" => ['reset', "'current_company'", 'The organization every tenant query is scoped to. An operation starts with none bound and its own key binds it again.'],
    "instance 'current_api_key'" => ['reset', "'current_api_key'", 'The key the audit trail and the idempotency claims name. An operation authenticates itself.'],
    'instance ApiViewer::BINDING' => ['reset', 'ApiViewer::BINDING', 'The permissions of the key\'s creator, which decide what figures a response may show.'],

    // ---- What BatchRunner itself binds while putting the batch back ---------
    'instance $binding (app/Support/Api/Batch/BatchRunner.php)' => ['survives', 'BatchRunner restoring the three bindings above to what the batch had.'],
    "instance 'request'" => ['survives', 'BatchRunner handing the batch its own request back; the kernel binds each operation\'s.'],
    'instance Route::class' => ['survives', 'BatchRunner handing the batch its own route back; the router binds each operation\'s.'],

    // ---- Scoped: one per request, as the container sees it -------------------
    'scoped PermissionResolver::class' => ['reset', 'PermissionResolver::class', 'Memoises memberships and permissions. An operation that changes a role must be seen by the next.'],
    'scoped PayrollDetail::REVERSED_SOURCES' => ['reset', 'PayrollDetail::forget()', 'Memoises the source type of reversed entries for the request.'],
    'scoped WebhookEventRecorder::class' => ['survives', 'A batch is one unit of work: the events of every operation wait here, merged per record, and are sent once the batch has answered. Forgetting it between operations would drop the events held so far. Its memo of who is listening is keyed by organization and dropped when an endpoint changes (BatchWebhooksTest).'],

    'scoped OrganizationTurn::class' => ['survives', 'Stands back while an API write is in progress. Its count of work standing aside is raised and lowered in a try/finally, and only a web form leaves it a check to run.'],
    'scoped LinesBeforeEdit::class' => ['survives', 'The items on the lines of a posted document, by document, noted again by every save of it before it is posted again.'],
    'scoped SuggestedNumbers::class' => ['survives', 'Filled by a web form only: the API never suggests a number.'],

    // ---- Singletons: one for the process -------------------------------------
    'singleton CompanyAccess::class' => ['survives', 'Answers from the organization it is asked about; keeps nothing between calls.'],
    'singleton StripeClient::class' => ['survives', 'An HTTP client configured from the environment; nothing of a request.'],
    'singleton HostResolver::class' => ['survives', 'Looks a host name up for the outbound address guard; no properties, nothing of a request.'],
    'singleton FifoCostingService::class' => ['survives', 'No properties: every figure is read from the database when asked.'],
    'singleton InventoryCostingFactory::class' => ['survives', 'Picks one of the two costing services; holds nothing else.'],
    'singleton LoginResponseContract::class' => ['survives', 'A Fortify response class for the web sign-in pages; the API never resolves it.'],
    'singleton LogoutResponseContract::class' => ['survives', 'A Fortify response class for the web sign-in pages; the API never resolves it.'],
    'singleton PasskeyLoginResponseContract::class' => ['survives', 'A Fortify response class for the web sign-in pages; the API never resolves it.'],
    'singleton RegisterResponseContract::class' => ['survives', 'A Fortify response class for the web sign-in pages; the API never resolves it.'],
    'singleton TwoFactorLoginResponseContract::class' => ['survives', 'A Fortify response class for the web sign-in pages; the API never resolves it.'],
    'singleton VerifyEmailResponseContract::class' => ['survives', 'A Fortify response class for the web sign-in pages; the API never resolves it.'],
    'singleton SuccessfulPasswordResetLinkRequestResponse::class' => ['survives', 'A Fortify response class for the web sign-in pages; the API never resolves it.'],
    'singleton FailedPasswordResetLinkRequestResponse::class' => ['survives', 'A Fortify response class for the web sign-in pages; the API never resolves it.'],

    // ---- Statics: counters that are back at zero when their call returns ------
    'static AuditMute::$depth' => ['survives', 'Raised and lowered around one callback in a try/finally.'],
    'static ReconciliationLockBypass::$depth' => ['survives', 'Raised and lowered around one callback in a try/finally.'],
    'static JournalPoster::$readOnlyAllowed' => ['survives', 'Raised and lowered around one callback in a try/finally.'],
    'static TransactionDeleter::$running' => ['survives', 'Raised and lowered around one deletion in a try/finally.'],
    'static InvoicePaymentLineSync::$running' => ['survives', 'Raised and lowered around one sync in a try/finally.'],
    'static DocumentNumbers::$scopes' => ['survives', 'A stack pushed and popped around one document\'s rendering in a try/finally.'],
    'static OrganizationWriteLock::$current' => ['survives', 'Set and put back around one request in a try/finally. Every operation that writes gets an instance of its own, so each takes the lock for itself and checks its own record; the batch\'s, put back in between, opens no transaction (OrganizationWriteLockTest).'],
    'static OrganizationTurn::$watched' => ['survives', 'The database connections that already make an organization\'s row before a transaction, held weakly: nothing of a request.'],
    'static WebhookDeliveries::$handingOut' => ['survives', 'Which organizations are being handed deliveries right now: set and cleared around one hand-out in a try/finally.'],
    'static PeriodLockOverride::$companyId' => ['survives', 'Set and put back around one confirmed web action in a try/finally; the API never opens one.'],
    'static PeriodLockOverride::$crossed' => ['survives', 'Set and put back with $companyId, in the same try/finally.'],

    // ---- Statics: caches of what the code itself says -------------------------
    'static MethodPermissionGate::$declarations' => ['survives', 'Attributes read off Livewire component classes: the same for every request.'],
    'static ComponentActivities::$index' => ['survives', 'An index of Livewire components built from the source tree.'],
    'static RowTransformer::$registryPositions' => ['survives', 'The order of tables in the backup registry: a property of the code.'],
    'static RowTransformer::$morphTables' => ['survives', 'Which table each model class uses: a property of the code.'],
    'static BackupTableRegistry $models (in a method)' => ['survives', 'Model classes by table: a property of the code.'],
    'once CompanyName' => ['survives', 'Reserved organization names, from the route list: the same for every request.'],
    'static WebhookEvents::$resources' => ['survives', 'The resources that send webhook events, read off the API models and their traits: a property of the code.'],
    'static OutboundUrlGuard $binary (in a method)' => ['survives', 'The cloud metadata addresses in binary form, from a constant: a property of the code.'],

    // ---- Test-only -------------------------------------------------------------
    'static IdempotencyClaims::$unstamped' => ['survives', 'Filled only under test, where tests/Pest.php reads it after each test: operations must add to it, not clear it.'],
];

/**
 * Every holder of request state under app/, by the name its decision is
 * recorded under, with the files it was found in.
 *
 * @return array<string, list<string>>
 */
function batchRequestStateHolders(): array
{
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());
        $path = 'app/'.ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()))), '/');
        $class = preg_match('/^(?:final |abstract |readonly )*(?:class|trait|enum|interface)\s+(\w+)/m', $source, $match) === 1 ? $match[1] : basename($path, '.php');

        $registrations = [
            'scoped' => '/->scoped(?:If)?\(\s*([^,)\s]+)/',
            'singleton' => '/->singleton(?:If)?\(\s*([^,)\s]+)/',
            'instance' => '/->instance\(\s*([^,)\s]+)/',
        ];

        foreach ($registrations as $kind => $pattern) {
            preg_match_all($pattern, $source, $matches);

            foreach ($matches[1] as $name) {
                // self::NAME is this class's; a variable says nothing without its file.
                $name = (string) preg_replace('/^(self|static)::/', $class.'::', $name);
                $name .= str_starts_with($name, '$') ? " ({$path})" : '';

                $found["{$kind} {$name}"][] = $path;
            }
        }

        preg_match_all('/^\s*(?:public|protected|private)\s+static\s+(?:\??[\w\\\\|]+\s+)?\$(\w+)/m', $source, $matches);
        foreach ($matches[1] as $property) {
            $found["static {$class}::\${$property}"][] = $path;
        }

        preg_match_all('/^\s+static\s+\$(\w+)/m', $source, $matches);
        foreach ($matches[1] as $variable) {
            $found["static {$class} \${$variable} (in a method)"][] = $path;
        }

        if (preg_match('/\bonce\(/', $source) === 1) {
            $found["once {$class}"][] = $path;
        }
    }

    ksort($found);

    return array_map(fn (array $paths): array => array_values(array_unique($paths)), $found);
}

it('has a decision for every holder of request state in the app', function () {
    $undecided = [];

    foreach (batchRequestStateHolders() as $name => $paths) {
        if (! array_key_exists($name, BATCH_REQUEST_STATE_DECISIONS)) {
            $undecided[] = "{$name}  (".implode(', ', $paths).')';
        }
    }

    expect($undecided)->toBe([], "POST /api/v1/batch runs many requests in one process. Decide what each of these does between operations, and record it in BATCH_REQUEST_STATE_DECISIONS (reset it in BatchRunner::forgetRequestState(), or say why it may survive):\n- ".implode("\n- ", $undecided));
});

it('records no decision for a holder that is gone', function () {
    expect(array_values(array_diff(array_keys(BATCH_REQUEST_STATE_DECISIONS), array_keys(batchRequestStateHolders()))))->toBe([]);
});

it('gives every decision a kind and a reason, and backs every reset with what BatchRunner does', function () {
    $runner = (string) file_get_contents(app_path('Support/Api/Batch/BatchRunner.php'));

    // What forgetRequestState() does, down to the end of the method.
    preg_match('/private function forgetRequestState\(\): void\s*\{(.*?)\n    \}/s', $runner, $forget);
    $forgotten = ($forget[1] ?? '').(preg_match('/private const array REQUEST_BINDINGS = (.*?);/s', $runner, $bindings) === 1 ? $bindings[1] : '');

    foreach (BATCH_REQUEST_STATE_DECISIONS as $name => $decision) {
        expect($decision[0])->toBeIn(['reset', 'flushed', 'survives'], $name)
            ->and(trim((string) end($decision)))->not->toBe('', "{$name} needs its reason");

        if ($decision[0] === 'reset') {
            expect($decision)->toHaveCount(3, "{$name}: a reset names the text in BatchRunner that does it")
                ->and(str_contains($forgotten, $decision[1]))->toBeTrue("{$name} is recorded as reset, but BatchRunner::forgetRequestState() has no `{$decision[1]}`");
        }
    }
});

it('finds a holder that has no decision', function () {
    // The scan itself, on the holders it must not miss.
    $holders = batchRequestStateHolders();

    expect($holders)->toHaveKeys([
        "instance 'current_company'",
        'instance ApiViewer::BINDING',
        'scoped PermissionResolver::class',
        'scoped PayrollDetail::REVERSED_SOURCES',
        'static PeriodLockOverride::$companyId',
        'static BackupTableRegistry $models (in a method)',
        'once CompanyName',
    ])
        ->and($holders["instance 'current_api_key'"])->toBe(['app/Http/Middleware/AuthenticateApiKey.php'])
        ->and(count($holders["instance 'current_company'"]))->toBeGreaterThan(10);
});
