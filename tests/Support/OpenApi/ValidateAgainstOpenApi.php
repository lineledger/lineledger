<?php

namespace Tests\Support\OpenApi;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test-only middleware, prepended to the `api` group for every test under
 * tests/Feature/Api/V1 (see tests/Pest.php), so it sees every exchange,
 * including 401s, 429s and rendered errors.
 *
 * It records what doesn't match the spec and never throws: an exception here
 * would be rendered as a 500 and hide the real response. The afterEach hook
 * fails the test with what was recorded.
 */
final class ValidateAgainstOpenApi
{
    /** @var list<string> */
    private static array $violations = [];

    private static ?string $skipReason = null;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (self::$skipReason === null) {
            array_push(self::$violations, ...SpecValidator::instance()->validate($request, $response));
        }

        return $response;
    }

    /**
     * Turn validation off for the rest of the current test. Every caller is a
     * deliberate exception to the contract and says why.
     */
    public static function skip(string $reason): void
    {
        self::$skipReason = $reason;
    }

    public static function reset(): void
    {
        self::$violations = [];
        self::$skipReason = null;
    }

    /**
     * @return list<string>
     */
    public static function violations(): array
    {
        return self::$violations;
    }
}
