<?php

use App\Support\Api\ProblemType;
use Tests\Support\OpenApi\SpecValidator;

/*
 * docs/api-v1.md's examples, held to the served spec with the contract
 * validator (closed schemas, so an example can't show a field the API doesn't
 * return):
 *
 * - every curl names a documented operation, and its inline `-d` body matches
 *   that operation's request schema;
 * - a ```json block right after a curl block is that call's success response;
 * - a ```json block after `<!-- openapi: METHOD /path request|response -->` is
 *   that operation's request body or success response;
 * - every problem object is a valid Problem whose type is a real ProblemType.
 *
 * Blocks with "…" in them are illustrative excerpts and are skipped.
 */

/**
 * @return list<array{line: int, lang: string, body: string, before: string}>
 */
function guideCodeBlocks(): array
{
    $text = (string) file_get_contents(base_path('docs/api-v1.md'));
    preg_match_all('/```(\w*)\n(.*?)```/s', $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

    $blocks = [];
    $end = 0;
    foreach ($matches as $match) {
        $offset = $match[0][1];
        $blocks[] = [
            'line' => substr_count(substr($text, 0, $offset), "\n") + 1,
            'lang' => $match[1][0],
            'body' => $match[2][0],
            'before' => substr($text, $end, $offset - $end),
        ];
        $end = $offset + strlen($match[0][0]);
    }

    return $blocks;
}

/**
 * Each curl in a bash block: method, /api/v1 path (no query) and inline body.
 *
 * @return list<array{method: string, path: string, body: string|null}>
 */
function guideCurlCalls(string $bash): array
{
    $joined = preg_replace('/\\\\\n\s*/', ' ', $bash);
    $calls = [];

    foreach (preg_split('/(?=\bcurl\b)/', (string) $joined) as $chunk) {
        if (! str_starts_with($chunk, 'curl') || ! preg_match('#https?://your-host/api/v1(/[^\s"\'?]*)#', $chunk, $url)) {
            continue;
        }

        $body = null;
        if (preg_match("/\s-d\s+'(.*?)'(?=[\s)|]|$)/s", $chunk, $single)) {
            $body = $single[1];
        } elseif (preg_match('/\s-d\s+"((?:\\\\.|[^"\\\\])*)"/s', $chunk, $double)) {
            // A double-quoted body: unescape the quotes, stand a number in for each shell variable.
            $body = preg_replace('/\$[A-Z_]+/', '1', str_replace('\\"', '"', $double[1]));
        }

        $method = preg_match('/\s-\w*X\s*([A-Z]+)/', $chunk, $x) ? $x[1] : ($body !== null ? 'POST' : 'GET');
        $calls[] = ['method' => $method, 'path' => preg_replace('/\$[A-Z_]+/', '1', $url[1]), 'body' => $body];
    }

    return $calls;
}

/**
 * The spec operation for a concrete path (`/invoices/901/post`).
 *
 * @param  array<string, mixed>  $spec
 * @return array<string, mixed>|null
 */
function guideOperation(array $spec, string $method, string $path): ?array
{
    $method = strtolower($method) === 'put' ? 'patch' : strtolower($method);

    foreach ($spec['paths'] as $specPath => $item) {
        $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($specPath, '#')).'$#';
        if (preg_match($pattern, $path) && isset($item[$method])) {
            return $item[$method];
        }
    }

    return null;
}

/**
 * @param  array<string, mixed>  $spec
 * @param  array<string, mixed>  $node
 * @return array<string, mixed>
 */
function guideResolve(array $spec, array $node): array
{
    while (isset($node['$ref'])) {
        $node = data_get($spec, str_replace('/', '.', substr($node['$ref'], 2)));
    }

    return $node;
}

/**
 * @param  array<string, mixed>  $spec
 * @param  array<string, mixed>  $operation
 * @return array<string, mixed>
 */
function guideRequestSchema(array $spec, array $operation): array
{
    return guideResolve($spec, $operation['requestBody'])['content']['application/json']['schema'];
}

/**
 * @param  array<string, mixed>  $spec
 * @param  array<string, mixed>  $operation
 * @return array<string, mixed>
 */
function guideResponseSchema(array $spec, array $operation): array
{
    $status = isset($operation['responses']['201']) ? '201' : '200';

    return guideResolve($spec, $operation['responses'][$status])['content']['application/json']['schema'];
}

beforeEach(function () {
    $this->spec = SpecValidator::servedSpec();
    $this->blocks = guideCodeBlocks();
});

it('documents every operation the guide calls, and every inline body matches its request schema', function () {
    $checked = 0;

    foreach ($this->blocks as $block) {
        if ($block['lang'] !== 'bash') {
            continue;
        }

        foreach (guideCurlCalls($block['body']) as $call) {
            $label = "docs/api-v1.md:{$block['line']} {$call['method']} {$call['path']}";
            $operation = guideOperation($this->spec, $call['method'], $call['path']);

            expect($operation)->not->toBeNull("{$label} is not an operation in the spec");

            if ($call['body'] === null || str_contains($call['body'], '…')) {
                continue;
            }

            $value = json_decode($call['body'], true);
            expect(json_last_error())->toBe(JSON_ERROR_NONE, "{$label}: the -d body is not JSON");
            expect(SpecValidator::validateValue($this->spec, guideRequestSchema($this->spec, $operation), $value, $label))->toBe([]);
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThanOrEqual(6);
});

it('matches each response and tagged request example to its operation', function () {
    $checked = 0;
    $lastCalls = [];

    foreach ($this->blocks as $block) {
        if ($block['lang'] === 'bash') {
            $lastCalls = guideCurlCalls($block['body']);

            continue;
        }

        $tagged = preg_match('/<!--\s*openapi:\s*([A-Z]+)\s+(\S+)\s+(request|response)\s*-->\s*$/', $block['before'], $tag) === 1;
        $previous = trim($block['before']) === '' && $lastCalls !== [] ? $lastCalls[array_key_last($lastCalls)] : null;
        $lastCalls = [];

        if ($block['lang'] !== 'json' || str_contains($block['body'], '…') || (! $tagged && $previous === null)) {
            continue;
        }

        [$method, $path, $kind] = $tagged ? [$tag[1], $tag[2], $tag[3]] : [$previous['method'], $previous['path'], 'response'];

        $label = "docs/api-v1.md:{$block['line']} {$method} {$path} {$kind}";
        $operation = guideOperation($this->spec, $method, $path);
        expect($operation)->not->toBeNull("{$label} is not an operation in the spec");

        $value = json_decode($block['body'], true);
        expect(json_last_error())->toBe(JSON_ERROR_NONE, "{$label}: not JSON");

        $schema = $kind === 'request' ? guideRequestSchema($this->spec, $operation) : guideResponseSchema($this->spec, $operation);
        expect(SpecValidator::validateValue($this->spec, $schema, $value, $label))->toBe([]);
        $checked++;
    }

    expect($checked)->toBeGreaterThanOrEqual(2);
});

it('shows only real problem types, each a valid Problem', function () {
    $checked = 0;

    foreach ($this->blocks as $block) {
        if ($block['lang'] !== 'json' || ! str_contains($block['body'], '/docs/api/problems/') || str_contains($block['body'], '…')) {
            continue;
        }

        $label = "docs/api-v1.md:{$block['line']}";
        $problem = json_decode($block['body'], true);
        expect(json_last_error())->toBe(JSON_ERROR_NONE, "{$label}: not JSON");

        $type = ProblemType::tryFrom((string) basename((string) $problem['type']));

        expect($type)->not->toBeNull("{$label}: unknown problem type {$problem['type']}")
            ->and($problem['status'])->toBe($type->status(), "{$label}: status")
            ->and($problem['message'])->toBe($problem['detail'], "{$label}: message and detail differ")
            ->and(SpecValidator::validateValue($this->spec, ['$ref' => '#/components/schemas/Problem'], $problem, $label))->toBe([]);
        $checked++;
    }

    expect($checked)->toBeGreaterThanOrEqual(4);
});
