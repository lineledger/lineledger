<?php

namespace Tests\Support\Security;

use App\Concerns\BelongsToCompany;
use App\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use PhpToken;
use ReflectionMethod;

/**
 * Finds the queries in a PHP source that CompanyScope doesn't cover and that name
 * nothing to limit them to one organization.
 *
 * A query is a fluent chain that starts at a model or at DB::table(). It is looked
 * at when no scope applies to it:
 *
 *  - a model that holds an organization's records without BelongsToCompany: the
 *    journal and document lines, the applications, the memberships, …
 *  - DB::table() on any table but the platform's own (PLATFORM_TABLES), and SQL
 *    written out in DB::select() and the like
 *  - a model with the trait, once the chain drops the scope
 *
 * It is limited when the chain itself says whose rows it reads:
 *
 *  - a where on company_id, on id or on a …_id column, or whereKey(), find() or
 *    whereBelongsTo(): the organization, or a record that belongs to one
 *  - whereHas() or whereRelation() on a relation CompanyScope covers
 *  - one of the model's own query scopes, when it is given such a column
 *  - one of LIMITING_HELPERS, called on the chain or inside its tap()
 *
 * A condition inside when() doesn't count, because it isn't always there, and
 * neither does one an orWhere() beside it can step around. The scan is lexical: it
 * doesn't check whose id is passed (LivewireTenantKeyGuardTest looks at the ids a
 * browser can set), and it doesn't follow a query kept in a variable and limited
 * later on. Limit it where it starts, or add it to the reviewed list with a reason.
 */
final class UnlimitedQueries
{
    /** Tables that hold the platform's records, not an organization's. */
    private const PLATFORM_TABLES = [
        'cache', 'cache_locks', 'companies', 'desktop_recovery_codes', 'failed_jobs', 'job_batches', 'jobs', 'legal_acceptances', 'login_devices',
        'migrations', 'oauth_access_tokens', 'oauth_auth_codes', 'oauth_clients', 'oauth_device_codes', 'oauth_refresh_tokens',
        'passkeys', 'password_reset_tokens', 'sessions', 'site_settings', 'sso_sessions', 'support_tickets',
        'support_ticket_messages', 'two_factor_remembered_devices', 'user_identities', 'users',
    ];

    /** SecurityLog::scopeForOrganization() and ReportCalculator::onOwnEntries(), in lower case. */
    private const LIMITING_HELPERS = ['fororganization', 'onownentries'];

    /** Static calls that write one new row, or don't query. */
    private const NOT_QUERIES = [
        'create', 'forcecreate', 'make', 'insert', 'insertgetid', 'insertorignore', 'factory', 'withoutevents', 'observe',
        'saving', 'saved', 'creating', 'created', 'updating', 'updated', 'deleting', 'deleted',
    ];

    /** DB calls that take SQL as a string, which the scan doesn't read. */
    private const RAW_SQL = ['affectingstatement', 'cursor', 'delete', 'scalar', 'select', 'selectone', 'selectresultsets', 'statement', 'unprepared', 'update'];

    /** Calls that run the query. What comes after them works on rows already read. */
    private const RUNS = [
        'all', 'avg', 'chunk', 'chunkbyid', 'count', 'cursor', 'cursorpaginate', 'delete', 'each', 'eachbyid', 'exists', 'first',
        'firstorfail', 'get', 'lazy', 'lazybyid', 'max', 'min', 'paginate', 'pluck', 'simplepaginate', 'sole', 'sum', 'update', 'value',
    ];

    /** @var array<string, array{class: class-string<Model>, table: string, scoped: bool}>|null */
    private static ?array $models = null;

    /**
     * @param  string|null  $self  the model the source declares, which self:: and static:: stand for
     * @return list<array{line: int, on: string, query: string}>
     */
    public static function in(string $source, ?string $self = null): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($source), fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $found = [];

        foreach ($tokens as $i => $token) {
            if (($tokens[$i + 1] ?? null)?->is(T_DOUBLE_COLON) !== true
                || ($tokens[$i + 2] ?? null)?->is(T_STRING) !== true
                || ($tokens[$i + 3] ?? null)?->text !== '(') {
                continue;
            }

            [$calls, $end] = self::chain($tokens, $i + 2);
            $name = in_array($token->text, ['self', 'static'], true) ? (string) $self : class_basename($token->text);
            $on = self::unscoped($name, $calls);

            if ($on !== null && ! self::limited($calls, self::models()[$name]['class'] ?? null)) {
                $found[] = ['line' => $token->line, 'on' => $on, 'query' => self::text(array_slice($tokens, $i, $end - $i + 1))];
            }
        }

        return $found;
    }

    /**
     * What the chain reads outside CompanyScope, or null when the scope covers it
     * or it reads no organization's records. $name is a model, DB or a variable that
     * holds a class name.
     *
     * @param  list<array{name: string, args: list<PhpToken>}>  $calls
     */
    private static function unscoped(string $name, array $calls): ?string
    {
        $first = strtolower($calls[0]['name']);

        if (collect($calls)->contains(fn (array $call): bool => in_array(strtolower($call['name']), self::NOT_QUERIES, true))) {
            return null;
        }

        if ($name === 'DB' && in_array($first, self::RAW_SQL, true)) {
            return 'raw SQL';
        }

        if ($name === 'DB') {
            $table = $first === 'query'
                ? collect($calls)->first(fn (array $call): bool => strtolower($call['name']) === 'from')['args'][0] ?? null
                : ($first === 'table' ? $calls[0]['args'][0] ?? null : null);

            if ($table === null) {
                return null;
            }

            $literal = $table->is(T_CONSTANT_ENCAPSED_STRING) ? preg_replace('/\s+as\s+.*$/i', '', trim($table->text, '\'"')) : null;

            return in_array($literal, self::PLATFORM_TABLES, true) ? null : 'table '.($literal ?? $table->text);
        }

        $model = self::models()[$name] ?? null;

        if ($model === null ? ! str_starts_with($name, '$') : in_array($model['table'], self::PLATFORM_TABLES, true)) {
            return null;
        }

        if ($model !== null && self::isOwnMethod($model['class'], $calls[0]['name'])) {
            return null;
        }

        if ($model !== null && ! $model['scoped']) {
            return $name;
        }

        return collect($calls)->contains(fn (array $call): bool => self::dropsCompanyScope($call)) ? $name.' without its scope' : null;
    }

    /**
     * @param  array{name: string, args: list<PhpToken>}  $call
     */
    private static function dropsCompanyScope(array $call): bool
    {
        if (! in_array(strtolower($call['name']), ['withoutglobalscope', 'withoutglobalscopes', 'newquerywithoutscopes'], true)) {
            return false;
        }

        $named = collect($call['args'])->filter(fn (PhpToken $t): bool => $t->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]))
            ->map(fn (PhpToken $t): string => class_basename($t->text));

        return $named->isEmpty() || $named->contains(class_basename(CompanyScope::class)) || ! $named->contains(class_basename(SoftDeletingScope::class));
    }

    /**
     * @param  list<array{name: string, args: list<PhpToken>}>  $calls
     * @param  class-string<Model>|null  $model
     */
    private static function limited(array $calls, ?string $model): bool
    {
        $limited = false;

        foreach ($calls as $call) {
            $name = strtolower($call['name']);

            if (in_array($name, self::RUNS, true)) {
                break;
            }

            $either = str_starts_with($name, 'orwhere');
            $limits = self::limits($either ? substr($name, 2) : $name, $call['args'], $model);

            if ($either && ! $limits) {
                return false;
            }

            $limited = $limited || $limits;
        }

        return $limited;
    }

    /**
     * @param  list<PhpToken>  $args
     * @param  class-string<Model>|null  $model
     */
    private static function limits(string $name, array $args, ?string $model): bool
    {
        return match (true) {
            in_array($name, self::LIMITING_HELPERS, true) => true,
            $name === 'tap' => collect($args)->contains(fn (PhpToken $t): bool => $t->is(T_STRING) && in_array(strtolower($t->text), self::LIMITING_HELPERS, true)),
            in_array($name, ['wherekey', 'find', 'findorfail', 'findmany', 'findor', 'wherebelongsto'], true) => true,
            in_array($name, ['where', 'wherein', 'whereintegerinraw', 'firstwhere', 'firstorcreate', 'firstornew', 'updateorcreate'], true) => self::namesKey($args),
            in_array($name, ['wherehas', 'whererelation', 'withwherehas'], true) => $model !== null && self::relationIsScoped($model, $args),
            default => $model !== null && method_exists($model, 'scope'.$name) && self::isKey($args[0] ?? null),
        };
    }

    /** Whether a token is the name of a key column: company_id, id or a …_id. */
    private static function isKey(?PhpToken $token): bool
    {
        return $token?->is(T_CONSTANT_ENCAPSED_STRING) === true
            && preg_match('/(?:^|\.)(?:\w+_)?id$/', trim($token->text, '\'"')) === 1;
    }

    /**
     * Whether a where is on a key column. A column held in a variable is taken on
     * trust; a closure isn't looked into.
     *
     * @param  list<PhpToken>  $args
     */
    private static function namesKey(array $args): bool
    {
        if ($args === [] || $args[0]->is([T_FN, T_FUNCTION, T_STATIC])) {
            return false;
        }

        if ($args[0]->text === '[') {
            return collect($args)->contains(fn (PhpToken $t, int $i): bool => ($args[$i + 1] ?? null)?->is(T_DOUBLE_ARROW) === true && self::isKey($t));
        }

        $operator = ($args[1] ?? null)?->text === ',' && ($args[3] ?? null)?->text === ',' ? trim($args[2]->text, '\'"') : '=';

        return $operator === '=' && (self::isKey($args[0]) || ! $args[0]->is(T_CONSTANT_ENCAPSED_STRING) || ($args[1] ?? null)?->text === '.');
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<PhpToken>  $args
     */
    private static function relationIsScoped(string $model, array $args): bool
    {
        $name = isset($args[0]) && $args[0]->is(T_CONSTANT_ENCAPSED_STRING) ? explode('.', trim($args[0]->text, '\'"'))[0] : '';

        if (! method_exists($model, $name)) {
            return false;
        }

        $relation = Relation::noConstraints(fn () => (new $model)->{$name}());

        return in_array(BelongsToCompany::class, class_uses_recursive($relation->getRelated()), true)
            && ! in_array(CompanyScope::class, $relation->getQuery()->removedScopes(), true);
    }

    /**
     * The calls of the chain whose first method name is at $at, and the index of its
     * last token.
     *
     * @param  list<PhpToken>  $tokens
     * @return array{0: list<array{name: string, args: list<PhpToken>}>, 1: int}
     */
    private static function chain(array $tokens, int $at): array
    {
        $calls = [];

        while (true) {
            $depth = 0;
            $close = $at + 1;

            for (; isset($tokens[$close]); $close++) {
                if (in_array($tokens[$close]->text, ['(', '[', '{'], true) || $tokens[$close]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                    $depth++;
                } elseif (in_array($tokens[$close]->text, [')', ']', '}'], true) && --$depth === 0) {
                    break;
                }
            }

            $calls[] = ['name' => $tokens[$at]->text, 'args' => array_slice($tokens, $at + 2, $close - $at - 2)];

            if (($tokens[$close + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) !== true || ($tokens[$close + 3] ?? null)?->text !== '(') {
                return [$calls, $close];
            }

            $at = $close + 2;
        }
    }

    /** Whether a static call is a method the model declares itself, which the scan reads in the model. */
    private static function isOwnMethod(string $model, string $method): bool
    {
        return method_exists($model, $method) && str_starts_with((new ReflectionMethod($model, $method))->getDeclaringClass()->getName(), 'App\\');
    }

    /**
     * @return array<string, array{class: class-string<Model>, table: string, scoped: bool}>
     */
    private static function models(): array
    {
        if (self::$models !== null) {
            return self::$models;
        }

        self::$models = [];

        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, Model::class)) {
                self::$models[class_basename($class)] = [
                    'class' => $class,
                    'table' => (new $class)->getTable(),
                    'scoped' => in_array(BelongsToCompany::class, class_uses_recursive($class), true),
                ];
            }
        }

        return self::$models;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function text(array $tokens): string
    {
        $text = '';

        foreach ($tokens as $token) {
            $text .= (preg_match('/\w$/', $text) === 1 && preg_match('/^[\w$\\\\]/', $token->text) === 1 ? ' ' : '').$token->text;
        }

        return mb_strimwidth((string) preg_replace('/\s+/', ' ', $text), 0, 400, '…');
    }
}
