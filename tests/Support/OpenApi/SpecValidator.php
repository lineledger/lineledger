<?php

namespace Tests\Support\OpenApi;

use App\Http\Controllers\Api\V1\OpenApiController;
use Illuminate\Http\Request;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\RoutedServerRequestValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use League\OpenAPIValidation\Schema\Exception\SchemaMismatch;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Checks /api/v1 traffic against the spec as it is served (OpenApiController's
 * output, x-ops inlined), so tests prove the document clients read rather than
 * the raw YAML.
 *
 * Two validators: requests against the spec as written, and responses against
 * a copy in which every object schema that lists its properties is closed
 * (additionalProperties: false unless it says otherwise), so a field the API
 * returns but the spec doesn't document fails a test instead of drifting.
 * Members of an allOf stay open: closing one would reject its siblings' fields.
 */
final class SpecValidator
{
    private static ?self $instance = null;

    private static ?string $loadedFingerprint = null;

    /** @var array<string, string> normalised path (`/invoices/{}`) => spec path */
    private array $paths = [];

    private function __construct(
        private readonly RoutedServerRequestValidator $requests,
        private readonly ResponseValidator $responses,
        array $spec,
    ) {
        foreach (array_keys($spec['paths']) as $path) {
            $this->paths[self::normalise($path)] = $path;
        }
    }

    /**
     * The validator for the current spec, built once per process and rebuilt
     * when the YAML changes underneath a long-running test process.
     */
    public static function instance(): self
    {
        $fingerprint = (string) filemtime(resource_path('api/openapi.yaml'));

        if (self::$instance === null || self::$loadedFingerprint !== $fingerprint) {
            self::$instance = self::fromSpec(self::servedSpec());
            self::$loadedFingerprint = $fingerprint;
        }

        return self::$instance;
    }

    /**
     * @return array<string, mixed>
     */
    public static function servedSpec(): array
    {
        return (new OpenApiController)()->getData(true);
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public static function fromSpec(array $spec): self
    {
        $closed = $spec;
        $closed['components']['schemas'] = self::close($closed['components']['schemas'] ?? []);
        $closed['components']['responses'] = self::close($closed['components']['responses'] ?? []);
        $closed['paths'] = self::closeResponsesIn($closed['paths']);

        return new self(
            (new ValidatorBuilder)->fromJson(self::encode($spec))->getRoutedRequestValidator(),
            (new ValidatorBuilder)->fromJson(self::encode($closed))->getResponseValidator(),
            $spec,
        );
    }

    /**
     * The spec path item a route URI (`api/v1/invoices/{invoice}`) documents,
     * matched with parameter names normalised away.
     */
    public function specPathFor(string $routeUri): ?string
    {
        $path = '/'.ltrim(substr($routeUri, strlen('api/v1')), '/');

        return $this->paths[self::normalise($path)] ?? null;
    }

    /**
     * Validate one exchange. The request body is checked only when the API
     * accepted it (2xx): negative tests send bad input on purpose. The
     * response is always checked.
     *
     * @return list<string> human-readable violations, empty when it conforms
     */
    public function validate(Request $request, Response $response): array
    {
        $route = $request->route();
        $uri = $route?->uri();

        if ($uri === null || ! str_starts_with($uri, 'api/v1/') || $uri === 'api/v1/openapi.json') {
            return [];
        }

        $method = strtolower($request->getMethod());
        $method = $method === 'put' ? 'patch' : $method;
        $label = strtoupper($request->getMethod()).' /'.$uri.' → '.$response->getStatusCode();

        $path = $this->specPathFor($uri);
        if ($path === null) {
            return ["{$label}: no path item in the spec for /{$uri}"];
        }

        $operation = new OperationAddress($path, $method);
        $factory = new Psr17Factory;
        $psr = new PsrHttpFactory($factory, $factory, $factory, $factory);
        $violations = [];

        if ($response->isSuccessful()) {
            try {
                $this->requests->validate($operation, $psr->createRequest($request));
            } catch (Throwable $e) {
                $violations[] = "{$label} request: ".self::describe($e);
            }
        }

        if (! $response instanceof StreamedResponse) {
            try {
                $this->responses->validate($operation, $psr->createResponse(self::withoutEmptyBody($response)));
            } catch (Throwable $e) {
                $violations[] = "{$label} response: ".self::describe($e);
            }
        }

        return $violations;
    }

    /**
     * Validate a value (an example) against a schema fragment of the served
     * spec, e.g. `#/components/schemas/Invoice`. Uses the closed copy, so an
     * example can't carry a field the schema doesn't document.
     *
     * @return list<string>
     */
    public static function validateValue(array $spec, array $schema, mixed $value, string $where): array
    {
        $copy = $spec;
        $copy['components']['schemas'] = self::close($copy['components']['schemas'] ?? []);
        $copy['paths'] = ['/__example' => ['post' => [
            'security' => [],
            'requestBody' => ['content' => ['application/json' => ['schema' => self::close(['s' => $schema])['s']]]],
            'responses' => ['204' => ['description' => 'none']],
        ]]];

        static $cache = [];
        $key = md5(self::encode($copy));
        $validator = $cache[$key] ??= (new ValidatorBuilder)->fromJson(self::encode($copy))->getRoutedRequestValidator();

        $factory = new Psr17Factory;
        $request = $factory->createServerRequest('POST', '/__example')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream(self::encode($value)));

        try {
            $validator->validate(new OperationAddress('/__example', 'post'), $request);
        } catch (Throwable $e) {
            return ["{$where}: ".self::describe($e)];
        }

        return [];
    }

    private static function describe(Throwable $e): string
    {
        $messages = [];
        $pointer = null;

        for ($cursor = $e; $cursor !== null; $cursor = $cursor->getPrevious()) {
            $messages[] = $cursor->getMessage();

            if ($pointer === null && $cursor instanceof SchemaMismatch) {
                $chain = $cursor->dataBreadCrumb()?->buildChain() ?? [];
                $pointer = '/'.implode('/', array_map('strval', $chain));
            }
        }

        return ($pointer !== null ? "at {$pointer}: " : '').implode(' ← ', array_unique($messages));
    }

    /**
     * Laravel's `response()->json(null, 204)` sends `{}`; a 204 has no content,
     * which is what the spec says, so validate it as empty.
     */
    private static function withoutEmptyBody(Response $response): Response
    {
        if ($response->getStatusCode() === 204) {
            $copy = clone $response;
            $copy->setContent('');

            return $copy;
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $paths
     * @return array<string, mixed>
     */
    private static function closeResponsesIn(array $paths): array
    {
        foreach ($paths as &$item) {
            foreach ($item as $method => &$operation) {
                if (! is_array($operation) || ! isset($operation['responses'])) {
                    continue;
                }
                $operation['responses'] = self::close($operation['responses']);
            }
            unset($operation);
        }
        unset($item);

        return $paths;
    }

    /**
     * Close every object schema below $node that lists properties and doesn't
     * say whether others are allowed. Members of an allOf are left open.
     */
    private static function close(mixed $node, ?string $parentKey = null): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        foreach ($node as $key => $value) {
            if (in_array($key, ['example', 'examples', 'enum', 'const', 'default'], true)) {
                continue;
            }
            $node[$key] = self::close($value, is_string($key) ? $key : $parentKey);
        }

        $isAllOfMember = $parentKey === 'allOf';

        if (! $isAllOfMember && isset($node['properties']) && is_array($node['properties']) && ! array_key_exists('additionalProperties', $node)) {
            $node['additionalProperties'] = false;
        }

        return $node;
    }

    private static function normalise(string $path): string
    {
        return (string) preg_replace('/\{[^}]+\}/', '{}', $path);
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
