<?php

namespace App\Support\Webhooks;

use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Support\Api\ApiTombstones;

/**
 * The events a webhook endpoint can be sent: `<resource>.created`,
 * `<resource>.updated` and `<resource>.deleted` for every resource the REST API
 * serves, named as the API names them (`invoices.updated`,
 * `sales-orders.created`, `customers.deleted`).
 *
 * Nothing is listed here by hand. The resources are the models in
 * {@see ApiTombstones::MODELS} that use {@see HasRowVersion} (which reports
 * creates and updates) and {@see RecordsApiTombstones} (deletes), so a model
 * that joins the API later sends events with no change to the webhook code.
 */
final class WebhookEvents
{
    public const string CREATED = 'created';

    public const string UPDATED = 'updated';

    public const string DELETED = 'deleted';

    /** @var list<string> */
    public const array KINDS = [self::CREATED, self::UPDATED, self::DELETED];

    /** The test event a person sends to check an endpoint. Not subscribed to. */
    public const string PING = 'ping';

    /** Subscribing to this is subscribing to everything. */
    public const string ALL = '*';

    /**
     * Resources that never produce events: the webhook tables themselves. An
     * endpoint is an API resource like any other, but telling an endpoint about
     * its own changes would only feed it its own deliveries.
     *
     * @var list<string>
     */
    public const array SILENT = ['webhook-endpoints'];

    /** @var list<string>|null */
    private static ?array $resources = null;

    /**
     * Every resource that sends events, in alphabetical order.
     *
     * @return list<string>
     */
    public static function resources(): array
    {
        if (self::$resources !== null) {
            return self::$resources;
        }

        $resources = [];

        foreach (ApiTombstones::MODELS as $model => [$resource]) {
            $traits = class_uses_recursive($model);

            if (! isset($traits[HasRowVersion::class], $traits[RecordsApiTombstones::class])) {
                continue;
            }

            // A contact is served as one resource per role.
            array_push($resources, ...($resource === null ? array_values(ApiTombstones::CONTACT_ROLES) : [$resource]));
        }

        $resources = array_values(array_diff(array_unique($resources), self::SILENT));
        sort($resources);

        return self::$resources = $resources;
    }

    /**
     * Whether an endpoint may subscribe to this: `*`, every event of one
     * resource (`invoices.*`), or one event (`invoices.updated`).
     */
    public static function isSubscribable(mixed $pattern): bool
    {
        if (! is_string($pattern)) {
            return false;
        }

        if ($pattern === self::ALL) {
            return true;
        }

        [$resource, $kind] = array_pad(explode('.', $pattern, 2), 2, '');

        return in_array($resource, self::resources(), true)
            && ($kind === self::ALL || in_array($kind, self::KINDS, true));
    }

    /**
     * Whether a subscription list covers an event.
     *
     * @param  list<string>  $subscribed
     */
    public static function matches(array $subscribed, string $type): bool
    {
        if ($type === self::PING) {
            return true;
        }

        $resource = explode('.', $type, 2)[0];

        return in_array(self::ALL, $subscribed, true)
            || in_array($type, $subscribed, true)
            || in_array($resource.'.'.self::ALL, $subscribed, true);
    }

    /**
     * Whether everything in one subscription list is already in another: false
     * when the second list adds something. `*` is only covered by `*`, since it
     * takes in resources a later version adds.
     *
     * @param  list<string>  $subscribed
     * @param  list<string>  $events
     */
    public static function covers(array $subscribed, array $events): bool
    {
        foreach ($events as $event) {
            [$resource, $kind] = array_pad(explode('.', $event, 2), 2, '');

            $parts = match (true) {
                $event === self::ALL => [self::ALL],
                $kind === self::ALL => array_map(fn (string $one): string => $resource.'.'.$one, self::KINDS),
                default => [$event],
            };

            foreach ($parts as $part) {
                if (! self::matches($subscribed, $part)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A subscription list as stored: de-duplicated, and just `*` when it
     * covers everything anyway.
     *
     * @param  array<int, mixed>|null  $events
     * @return list<string>
     */
    public static function normalise(?array $events): array
    {
        $events = array_values(array_unique(array_filter($events ?? [], self::isSubscribable(...))));

        return $events === [] || in_array(self::ALL, $events, true) ? [self::ALL] : $events;
    }
}
