<?php

namespace App\Http\Middleware;

use App\Concerns\HasRowVersion;
use App\Support\Api\Preconditions;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Conditional writes: with `If-Match: "<row_version>"` (the record's ETag)
 * an update, delete or action runs only if the record hasn't changed since
 * it was read; otherwise 412 precondition-failed, with the current ETag, and
 * nothing is written. `*` matches any version. Without the header nothing
 * changes. The check is repeated inside the write's transaction
 * (Preconditions::recheck() from ApiController::posting()).
 *
 * Runs after api.idempotency, so the replay of a conditional write that
 * succeeded isn't refused because the version has since moved on.
 */
class CheckIfMatch
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->headers->get('If-Match');

        if ($header === null) {
            return $next($request);
        }

        $record = $this->record($request);

        if ($record === null) {
            return $next($request);
        }

        $accepted = Preconditions::parse($header);
        $current = (int) $record->getAttribute('row_version');

        if (! Preconditions::matches($accepted, $current)) {
            $failed = Preconditions::failed($current);

            return ProblemResponse::make(ProblemType::PreconditionFailed, $failed->getMessage(), headers: $failed->getHeaders(), request: $request);
        }

        $request->attributes->set(Preconditions::EXPECTED, [$record, $accepted]);

        return $next($request);
    }

    /**
     * The route's bound record that carries a row_version.
     */
    private function record(Request $request): ?Model
    {
        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof Model && in_array(HasRowVersion::class, class_uses_recursive($parameter), true)) {
                return $parameter;
            }
        }

        return null;
    }
}
