<?php

namespace Bit16\EasyMultitenancy\Routing;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Redis\Limiters\DurationLimiter;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;

/**
 * The throttle middleware on Redis ($middleware->throttleWithRedis()) counts
 * on Redis keys of its own, without the prefix of the cache: give them the
 * tenant, as the cache keys of the normal throttle have it. User 1 of one
 * tenant is not user 1 of another, and one tenant's traffic must not block
 * the others.
 */
class TenantThrottleRequestsWithRedis extends ThrottleRequestsWithRedis
{
    protected function tooManyAttempts($key, $maxAttempts, $decaySeconds)
    {
        $limiter = $this->limiterFor($key, $maxAttempts, $decaySeconds);

        return tap($limiter->tooManyAttempts(), function () use ($key, $limiter) {
            [$this->decaysAt[$key], $this->remaining[$key]] = [$limiter->decaysAt, $limiter->remaining];
        });
    }

    protected function hit($key, $maxAttempts, $decaySeconds)
    {
        $limiter = $this->limiterFor($key, $maxAttempts, $decaySeconds);

        $acquired = $limiter->acquire();

        [$this->decaysAt[$key], $this->remaining[$key]] = [$limiter->decaysAt, $limiter->remaining];

        return $acquired;
    }

    protected function limiterFor(string $key, int $maxAttempts, int $decaySeconds): DurationLimiter
    {
        $tenant = Tenant::current();

        if ($tenant !== null && config('easy-multitenancy.cache.prefix_enabled', true)) {
            $key = $tenant.':'.$key;
        }

        return new DurationLimiter($this->getRedisConnection(), $key, $maxAttempts, $decaySeconds);
    }
}
