<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Every cache store is the tenant's, not only the default one: an app may
 * read a store by name (Cache::store('file')), and the rate limiter may use
 * another store. Long-running processes (queue workers, Octane) keep the
 * stores they resolved across tenants.
 */

function createCacheTables(string $connection): void
{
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
}

beforeEach(function () {
    config()->set('cache.stores.file.path', $this->tenantPath.'/cache');

    createCacheTables('testing');

    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
        Tenant::identify($tenant);
        createCacheTables(config('easy-multitenancy.database.connection'));
        Tenant::forget();
    }
});

it('isolates tenants in a file store that is not the default one', function () {
    config()->set('cache.default', 'array');

    Cache::store('file')->put('secret', 'central secret');

    Tenant::identify('acme');
    expect(Cache::store('file')->get('secret'))->toBeNull();
    Cache::store('file')->put('secret', 'acme secret');
    Tenant::forget();

    Tenant::identify('globex');
    expect(Cache::store('file')->get('secret'))->toBeNull();
    Tenant::forget();

    expect(Cache::store('file')->get('secret'))->toBe('central secret');

    Tenant::identify('acme');
    expect(Cache::store('file')->get('secret'))->toBe('acme secret');
});

it('isolates tenants in a database store that is not the default one', function () {
    config()->set('cache.default', 'file');

    // One long-running process: acme, then globex, then acme again.
    Tenant::identify('acme');
    Cache::store('database')->put('secret', 'acme secret');
    Tenant::forget();

    Tenant::identify('globex');
    expect(Cache::store('database')->get('secret'))->toBeNull();
    Cache::store('database')->put('report', 'globex report');
    Tenant::forget();

    Tenant::identify('acme');
    expect(Cache::store('database')->get('report'))->toBeNull()
        ->and(Cache::store('database')->get('secret'))->toBe('acme secret');
    Tenant::forget();

    foreach (['acme' => 'secret', 'globex' => 'report'] as $tenant => $key) {
        $pdo = new PDO('sqlite:'.Tenant::getDatabasePath($tenant));

        expect($pdo->query('select key from cache')->fetchAll(PDO::FETCH_COLUMN))
            ->toBe([config('cache.prefix').$tenant.'_'.$key]);
    }
});

it('keeps a database store with another name in the tenant database', function () {
    config()->set('cache.stores.shared', ['driver' => 'database', 'table' => 'cache', 'connection' => null]);
    config()->set('cache.default', 'shared');

    Tenant::identify('acme');
    Cache::put('greeting', 'hello from acme');
    expect(DB::table('cache')->count())->toBe(1);
    Tenant::forget();

    expect(DB::connection('testing')->table('cache')->count())->toBe(0);

    Tenant::identify('globex');
    expect(Cache::get('greeting'))->toBeNull();
    Cache::flush();
    Tenant::forget();

    Tenant::identify('acme');
    expect(Cache::get('greeting'))->toBe('hello from acme');
});

it('keeps a database store with its own connection and prefix in the tenant database', function (bool $prefixed) {
    config()->set('cache.default', 'file');
    config()->set('cache.stores.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'cache', 'prefix' => 'app_']);
    config()->set('easy-multitenancy.cache.prefix_enabled', $prefixed);

    Tenant::identify('acme');
    Cache::store('database')->put('secret', 'acme secret');
    Tenant::forget();

    expect(DB::connection('testing')->table('cache')->count())->toBe(0);

    Tenant::identify('globex');
    expect(Cache::store('database')->get('secret'))->toBeNull();
    Tenant::forget();

    $pdo = new PDO('sqlite:'.Tenant::getDatabasePath('acme'));

    expect($pdo->query('select key from cache')->fetchAll(PDO::FETCH_COLUMN))
        ->toBe([$prefixed ? 'app_acme_secret' : 'app_secret']);
})->with(['prefixed keys' => true, 'unprefixed keys' => false]);

it('keeps the locks of a file store with its own lock folder apart for each tenant', function () {
    config()->set('cache.stores.file', ['driver' => 'file', 'path' => $this->tenantPath.'/cache', 'lock_path' => $this->tenantPath.'/locks']);

    Tenant::identify('acme');
    expect(Cache::store('file')->lock('report', 60)->get())->toBeTrue();
    Tenant::forget();

    expect(Cache::store('file')->lock('report', 60)->get())->toBeTrue();

    Tenant::identify('globex');
    expect(Cache::store('file')->lock('report', 60)->get())->toBeTrue();
    Tenant::forget();

    Tenant::identify('acme');
    expect(Cache::store('file')->lock('report', 60)->get())->toBeFalse();
    Tenant::forget();

    expect(is_dir($this->tenantPath.'/locks/tenants/acme'))->toBeTrue()
        ->and(is_dir($this->tenantPath.'/cache/tenants/acme'))->toBeFalse();
});

it('never clears central file cache entries when a tenant named like a cache folder clears its own', function () {
    config()->set('cache.default', 'file');
    $this->createTenant('de');

    // The file store keeps a key in a folder named after the first two
    // characters of its hash: find a key in the folder "de".
    for ($i = 0; ! str_starts_with(sha1($key = 'key-'.$i), 'de'); $i++);

    Cache::put($key, 'central value');

    Tenant::identify('de');
    Cache::flush();
    Tenant::forget();

    expect(Cache::get($key))->toBe('central value');
});

it('keeps tenant locks in the tenant database when a lock connection is configured', function (bool $prefixed) {
    config()->set('cache.default', 'database');
    config()->set('cache.stores.database.lock_connection', 'testing');
    config()->set('easy-multitenancy.cache.prefix_enabled', $prefixed);

    Tenant::identify('acme');
    expect(Cache::lock('report', 60)->get())->toBeTrue()
        ->and(DB::table('cache_locks')->count())->toBe(1);
    Tenant::forget();

    Tenant::identify('globex');
    expect(Cache::lock('report', 60)->get())->toBeTrue();
    Tenant::forget();

    expect(DB::connection('testing')->table('cache_locks')->count())->toBe(0);
})->with(['prefixed keys' => true, 'unprefixed keys' => false]);

it('isolates tenants in an array store kept by the rate limiter and a resolved repository', function () {
    config()->set('cache.default', 'array');
    $limiter = app(RateLimiter::class);
    $cache = app(Repository::class);

    Tenant::identify('acme');
    $limiter->hit('login:1');
    $cache->put('greeting', 'hello from acme');
    Tenant::forget();

    Tenant::identify('globex');
    expect($limiter->attempts('login:1'))->toBe(0)
        ->and($cache->get('greeting'))->toBeNull();
});

it('gives each context its own array store, kept when the context comes back', function () {
    config()->set('cache.default', 'array');
    $limiter = app(RateLimiter::class);

    $limiter->hit('picker');

    Tenant::identify('acme');
    $limiter->hit('login:1');
    Cache::put('greeting', 'hello from acme');
    expect(Cache::lock('report', 60)->get())->toBeTrue();
    Tenant::forget();

    expect($limiter->attempts('picker'))->toBe(1)
        ->and($limiter->attempts('login:1'))->toBe(0)
        ->and(Cache::get('greeting'))->toBeNull();

    Tenant::identify('globex');
    expect($limiter->attempts('login:1'))->toBe(0)
        ->and(Cache::lock('report', 60)->get())->toBeTrue();
    Tenant::forget();

    Tenant::identify('acme');
    expect($limiter->attempts('login:1'))->toBe(1)
        ->and(Cache::get('greeting'))->toBe('hello from acme')
        ->and(Cache::lock('report', 60)->get())->toBeFalse();
});

it('isolates tenants in the rate limiter on a store that is not the default one', function () {
    config()->set('cache.default', 'array');
    config()->set('cache.limiter', 'file');
    $limiter = app(RateLimiter::class);

    Tenant::identify('acme');
    $limiter->hit('login:1');
    Tenant::forget();

    Tenant::identify('globex');
    expect($limiter->attempts('login:1'))->toBe(0);
});

it('isolates tenants in memoized cache values', function () {
    config()->set('cache.default', 'file');

    Tenant::identify('acme');
    Cache::put('plan', 'acme plan');
    expect(Cache::memo()->get('plan'))->toBe('acme plan');
    Tenant::forget();

    Tenant::identify('globex');
    expect(Cache::memo()->get('plan'))->toBeNull();
});
