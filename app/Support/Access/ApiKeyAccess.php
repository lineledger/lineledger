<?php

namespace App\Support\Access;

use App\Enums\ApiResource;
use App\Http\Middleware\EnsureApiAbility;
use App\Http\Middleware\EnsureApiPermission;
use App\Http\Middleware\EnsureWebhooksEnabled;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Services\Access\PermissionResolver;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * What an API key can actually do, worked out without making the call: the
 * two gates every /api/v1 request passes, applied to a route by name.
 *
 *  - The key's own scopes, as the route's `api.ability` middleware names them
 *    ({@see EnsureApiAbility}).
 *  - Its creator's permissions in the organization, as
 *    {@see ApiRoutePermissionMap} lists them for the route
 *    ({@see EnsureApiPermission}). A key with no recorded creator has none to
 *    apply, so its scopes are its only limit, except in a read-only
 *    organization, where every key can only read.
 *
 * Both are read from the registered routes, so GET /me reports a resource from
 * the day its routes exist and never promises a call the gates would refuse.
 */
final class ApiKeyAccess
{
    private const string ROUTE_PREFIX = 'api.v1.';

    /**
     * What is reported for each resource → the route that does it.
     *
     * @var array<string, string>
     */
    private const array OPERATIONS = [
        'read' => 'index',
        'create' => 'store',
        'update' => 'update',
        'delete' => 'destroy',
    ];

    /** @var array<string, array<string, bool>>|null */
    private ?array $resources = null;

    /** @var array<string, bool>|null */
    private ?array $reports = null;

    private function __construct(
        private readonly CompanyApiKey $key,
        private readonly ?PermissionSet $permissions,
        private readonly Router $router,
    ) {}

    public static function for(CompanyApiKey $key, Company $company): self
    {
        return new self($key, app(PermissionResolver::class)->forApiKey($key, $company), app(Router::class));
    }

    /**
     * Every API resource, by name, with whether the key may list and read it,
     * create one, update one and delete one. An operation the resource doesn't
     * have (writing a report) is false.
     *
     * @return array<string, array<string, bool>>
     */
    public function resources(): array
    {
        if ($this->resources !== null) {
            return $this->resources;
        }

        $access = [];

        foreach (ApiResource::cases() as $resource) {
            foreach (self::OPERATIONS as $operation => $verb) {
                $route = $this->router->getRoutes()->getByName(self::ROUTE_PREFIX."{$resource->value}.{$verb}");

                $access[$resource->value][$operation] = $route !== null && $this->passes($route);
            }
        }

        // Reports have no list of their own: each one is a route with its own
        // scope and permission, so "read" is whether any of them would answer.
        $access[ApiResource::Reports->value]['read'] = in_array(true, $this->reports(), true);

        return $this->resources = $access;
    }

    /**
     * Whether the key can create, update or delete anything at all, in any
     * resource. A key that can't is one that only reads, or can do nothing.
     */
    public function canWrite(): bool
    {
        return array_any(
            $this->resources(),
            fn (array $operations): bool => in_array(true, array_diff_key($operations, ['read' => true]), true),
        );
    }

    /**
     * Each report, by the last segment of its path, with whether the key may
     * read it.
     *
     * @return array<string, bool>
     */
    public function reports(): array
    {
        if ($this->reports !== null) {
            return $this->reports;
        }

        $prefix = self::ROUTE_PREFIX.ApiResource::Reports->value.'.';
        $this->reports = [];

        foreach ($this->router->getRoutes()->getRoutesByName() as $name => $route) {
            if (str_starts_with((string) $name, $prefix)) {
                $this->reports[substr((string) $name, strlen($prefix))] = $this->passes($route);
            }
        }

        return $this->reports;
    }

    /**
     * Whether a request to the route would get past both gates.
     */
    private function passes(Route $route): bool
    {
        $gate = EnsureApiAbility::class.':';

        foreach ($this->router->gatherRouteMiddleware($route) as $middleware) {
            // A resource the operator has turned off answers nobody.
            if ($middleware === EnsureWebhooksEnabled::class && ! config('webhooks.enabled')) {
                return false;
            }

            if (is_string($middleware) && str_starts_with($middleware, $gate) && ! EnsureApiAbility::permits($this->key, substr($middleware, strlen($gate)))) {
                return false;
            }
        }

        if ($this->permissions === null) {
            return true;
        }

        return array_all(
            ApiRoutePermissionMap::for($route->getName()) ?? [],
            fn (array $anyOf): bool => $this->permissions->allowsAny($anyOf),
        );
    }
}
