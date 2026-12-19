<?php

namespace App\Support\Api\Batch;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * The request one operation of a batch runs as: the batch's own request with
 * the operation's method, path, query, body and conditions in place of its own.
 *
 * It is built from the server parameters the web server handed PHP for the
 * batch call, never from a bare path. A request made from a path alone has
 * the host `localhost`, which a production install refuses as untrusted, and
 * cached routes read the host of every request they match (#180): each
 * operation would answer 400 where no test looks. Starting from the live
 * parameters also keeps the API key, the client's address, the scheme, the
 * proxy headers and Accept exactly as they arrived, so the operation is
 * authenticated, attributed and rendered like a call of its own.
 */
final class BatchOperationRequest
{
    /**
     * Request attribute holding the operation a request was built for. Only
     * make() sets it, and it holds an object, which nothing a client sends
     * (headers, query, body) can ever become: a caller cannot mark its own
     * request as an operation to slip past the request limit.
     */
    public const string ATTRIBUTE = 'api.batch.operation';

    /**
     * Server parameters that described the batch call itself: its body, its
     * conditions, an Idempotency-Key it was refused for, a method override
     * and the ways a web server spells the path. Each operation sets its own.
     */
    private const array OWN_TO_THE_BATCH = [
        'CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5',
        'HTTP_CONTENT_TYPE', 'HTTP_CONTENT_LENGTH', 'HTTP_CONTENT_MD5',
        'HTTP_CONTENT_ENCODING', 'HTTP_TRANSFER_ENCODING', 'HTTP_EXPECT',
        'HTTP_IDEMPOTENCY_KEY',
        'HTTP_IF_MATCH', 'HTTP_IF_NONE_MATCH', 'HTTP_IF_MODIFIED_SINCE', 'HTTP_IF_UNMODIFIED_SINCE', 'HTTP_IF_RANGE', 'HTTP_RANGE',
        'HTTP_X_HTTP_METHOD_OVERRIDE',
        'PATH_INFO', 'ORIG_PATH_INFO', 'PATH_TRANSLATED', 'UNENCODED_URL', 'IIS_WasUrlRewritten',
    ];

    /**
     * @param  Request  $batch  the batch request the kernel is handling
     * @param  string  $prefix  what the operation's path is relative to: `/api/v1`
     */
    public static function make(Request $batch, BatchOperation $operation, string $prefix): Request
    {
        // The way PHP fills $_GET from a query string, which past max_input_vars
        // stops with a warning rather than failing the request; so does this.
        $query = str_contains($operation->path, '?') ? substr($operation->path, strpos($operation->path, '?') + 1) : '';
        @parse_str($query, $parameters);

        $server = array_diff_key($batch->server->all(), array_flip(self::OWN_TO_THE_BATCH));
        $server['REQUEST_METHOD'] = $operation->method;
        $server['REQUEST_URI'] = $batch->getBaseUrl().$prefix.$operation->path;
        $server['QUERY_STRING'] = $query;

        if ($operation->content !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $server['CONTENT_LENGTH'] = (string) strlen($operation->content);
        }

        if ($operation->idempotencyKey !== null) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $operation->idempotencyKey;
        }

        if ($operation->ifMatch !== null) {
            $server['HTTP_IF_MATCH'] = $operation->ifMatch;
        }

        // The way Request::capture() builds the request PHP was started for.
        // The content is given as a string even when empty: left null, it
        // would be read from php://input, which is the batch's own body.
        $request = Request::createFromBase(new SymfonyRequest(
            query: $parameters,
            cookies: $batch->cookies->all(),
            server: $server,
            content: $operation->content ?? '',
        ));

        $request->attributes->set(self::ATTRIBUTE, $operation);

        return $request;
    }

    /**
     * Whether the request built for an operation is still where the batch is:
     * served by the same front controller, on a path under $prefix.
     *
     * Symfony works out a request's base URL from its address and the script's
     * name. Where the script isn't a prefix of the address, an address with
     * the script's name inside it is taken to end the base there, and what
     * follows becomes the path: such an operation would be routed as some
     * other URL altogether.
     */
    public static function staysWithin(Request $batch, Request $operation, string $prefix): bool
    {
        $path = $operation->getPathInfo();

        return $operation->getBaseUrl() === $batch->getBaseUrl()
            && ($path === $prefix || str_starts_with($path, $prefix.'/'));
    }

    /**
     * Whether the request is an operation BatchRunner is running, rather than
     * one a client sent.
     */
    public static function isOperation(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) instanceof BatchOperation;
    }
}
