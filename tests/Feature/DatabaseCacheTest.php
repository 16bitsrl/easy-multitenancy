<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The "database" cache store, Laravel's default. Long-running processes
 * (queue workers, Octane) resolve the cache repository and the rate limiter
 * once and keep them across tenants: they must follow the current tenant.
 */

beforeEach(function () {
    config()->set('cache.default', 'database');

    $createCacheTables = function (string $connection) {
        Schema::connection($connection)->create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });
        Schema::connection($connection)->create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
    };

    $createCacheTables('testing');

    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
        Tenant::identify($tenant);
        $createCacheTables(config('easy-multitenancy.database.connection'));
        Tenant::forget();
    }
});

it('isolates tenants in a cache repository resolved before them', function () {
    $cache = app(Repository::class);

    Tenant::identify('acme');
    $cache->put('greeting', 'hello from acme');
    Tenant::forget();

    Tenant::identify('globex');
    expect($cache->get('greeting'))->toBeNull()
        ->and(Cache::get('greeting'))->toBeNull();
    Tenant::forget();

    expect($cache->get('greeting'))->toBeNull();

    Tenant::identify('acme');
    expect($cache->get('greeting'))->toBe('hello from acme')
        ->and(Cache::get('greeting'))->toBe('hello from acme');
});

it('isolates tenants in the rate limiter', function () {
    $limiter = app(RateLimiter::class);

    Tenant::identify('acme');
    $limiter->hit('send-report');
    $limiter->hit('send-report');
    Tenant::forget();

    Tenant::identify('globex');
    expect($limiter->attempts('send-report'))->toBe(0);
});

it('isolates tenants in cache locks, such as those of unique jobs', function (bool $prefixed) {
    // Without key prefixes only the database keeps the tenants apart.
    config()->set('easy-multitenancy.cache.prefix_enabled', $prefixed);
    $cache = app(Repository::class);

    Tenant::identify('acme');
    expect($cache->lock('report', 60)->get())->toBeTrue()
        ->and(DB::table('cache_locks')->count())->toBe(1);
    Tenant::forget();

    Tenant::identify('globex');
    expect($cache->lock('report', 60)->get())->toBeTrue()
        ->and(DB::table('cache_locks')->count())->toBe(1);
    Tenant::forget();

    expect(DB::connection('testing')->table('cache_locks')->count())->toBe(0);
})->with(['prefixed keys' => true, 'unprefixed keys' => false]);

it('keeps the tenant cache in the tenant database', function () {
    Tenant::identify('acme');
    Cache::put('greeting', 'hello');

    expect(DB::table('cache')->count())->toBe(1)
        ->and(DB::connection('testing')->table('cache')->count())->toBe(0);
});
