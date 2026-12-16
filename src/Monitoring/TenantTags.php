<?php

namespace Bit16\EasyMultitenancy\Monitoring;

use Bit16\EasyMultitenancy\Facades\Tenant;

/**
 * The tag telling the tenant of the entries of Laravel Telescope and of the
 * jobs of Laravel Horizon: their other tags (users, models) have ids that
 * repeat from one tenant database to another.
 */
class TenantTags
{
    protected static bool $telescope = false;

    public static function of(string $tenant): string
    {
        return 'tenant:'.$tenant;
    }

    /**
     * @return array<int, string>
     */
    public static function current(): array
    {
        $tenant = Tenant::current();

        return $tenant === null ? [] : [static::of($tenant)];
    }

    /**
     * Tag what Telescope records in a tenant. Its tag callbacks are kept for
     * the process: added once.
     */
    public static function registerForTelescope(): void
    {
        if (static::$telescope || ! class_exists(\Laravel\Telescope\Telescope::class)) {
            return;
        }

        static::$telescope = true;

        \Laravel\Telescope\Telescope::tag(fn () => static::current());
    }

    /**
     * The tags of a job payload, for Horizon (which adds its own to them).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function addToPayload(array $payload): array
    {
        if (! class_exists(\Laravel\Horizon\Horizon::class) || ($tags = static::current()) === []) {
            return $payload;
        }

        $payload['tags'] = array_values(array_unique([...(array) ($payload['tags'] ?? []), ...$tags]));

        return $payload;
    }
}
