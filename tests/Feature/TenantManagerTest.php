<?php

use Bit16\EasyMultitenancy\Exceptions\TenantNotFoundException;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\DB;

it('isolates data between tenants', function () {
    $this->createTenant('acme');
    $this->createTenant('contoso');

    Tenant::identify('acme');
    DB::table('posts')->insert(['title' => 'acme post']);
    expect(DB::table('posts')->count())->toBe(1);
    Tenant::forget();

    Tenant::identify('contoso');
    expect(DB::table('posts')->count())->toBe(0);
});

it('throws when identifying a non-existent tenant', function () {
    Tenant::identify('ghost');
})->throws(TenantNotFoundException::class);

it('reports existence based on the database file', function () {
    expect(Tenant::exists('acme'))->toBeFalse();

    $this->createTenant('acme');

    expect(Tenant::exists('acme'))->toBeTrue();
});

it('lists all tenants from the database directory', function () {
    $this->createTenant('acme');
    $this->createTenant('contoso');

    expect(Tenant::all())->toEqualCanonicalizing(['acme', 'contoso']);
});

it('leaves database files with invalid names out of the tenant list', function () {
    $this->createTenant('acme');
    touch($this->tenantPath.'/Not_Valid.sqlite');

    expect(Tenant::all())->toBe(['acme']);
});

it('normalizes user-supplied tenant names', function () {
    expect(Tenant::sanitize('  ACME Corp '))->toBe('acme-corp');
    expect(Tenant::sanitize('Client-Name'))->toBe('client-name');
    expect(Tenant::sanitize('client_name--two'))->toBe('client-name-two');
    expect(Tenant::sanitize('-edge-'))->toBe('edge');
    expect(Tenant::sanitize('../../etc/passwd'))->toBe('etcpasswd');
});

it('throws when a tenant name is not valid after sanitization', function (string $name) {
    Tenant::sanitize($name);
})->with(['!!!', 'a', '--'])->throws(InvalidArgumentException::class);

it('accepts well-formed tenant names', function (string $name) {
    expect(Tenant::isValid($name))->toBeTrue();
})->with(['ab', 'acme', 'acme-corp', 'a1-b2-c3', str_repeat('a', 63)]);

it('rejects malformed tenant names', function (string $name) {
    expect(Tenant::isValid($name))->toBeFalse()
        ->and(Tenant::getDatabasePath($name))->toBeNull();
})->with(['a', '-', '-acme', 'acme-', 'acme--corp', 'Acme', 'acme corp', str_repeat('a', 64)]);

it('rejects tenant names with invalid characters', function () {
    expect(Tenant::getDatabasePath('../../etc/passwd'))->toBeNull();
    expect(Tenant::getDatabasePath('Foo Bar'))->toBeNull();
    expect(Tenant::getDatabasePath('acme'))->not->toBeNull();
});

it('restores the default connection after forget', function () {
    $original = config('database.default');

    $this->createTenant('acme');
    Tenant::identify('acme');
    expect(DB::getDefaultConnection())->toBe(config('easy-multitenancy.database.connection'));

    Tenant::forget();
    expect(DB::getDefaultConnection())->toBe($original);
    expect(Tenant::current())->toBeNull();
});

/*
 * Regression: switching tenants must NOT accumulate the cache prefix.
 * Before the snapshot/restore fix this produced `base_acme_contoso_`.
 */
it('does not accumulate the cache prefix across tenant switches', function () {
    $base = config('cache.prefix');

    $this->createTenant('acme');
    $this->createTenant('contoso');

    Tenant::identify('acme');
    Tenant::forget();
    Tenant::identify('contoso');

    expect(config('cache.prefix'))->toBe($base.'contoso_');
});

/*
 * Regression: the session cookie name must not accumulate either.
 */
it('does not accumulate the session cookie across tenant switches', function () {
    $base = config('session.cookie');

    $this->createTenant('acme');
    $this->createTenant('contoso');

    Tenant::identify('acme');
    Tenant::forget();
    Tenant::identify('contoso');

    expect(config('session.cookie'))->toBe($base.'_contoso');
});

/*
 * Regression: forget() must restore cache/session config to the pristine
 * state, otherwise long-running workers leak state between tenants.
 */
it('restores cache and session config after forget', function () {
    $baseCache = config('cache.prefix');
    $baseCookie = config('session.cookie');
    $baseDisk = config('filesystems.default');

    $this->createTenant('acme');

    Tenant::identify('acme');
    Tenant::forget();

    expect(config('cache.prefix'))->toBe($baseCache);
    expect(config('session.cookie'))->toBe($baseCookie);
    expect(config('filesystems.default'))->toBe($baseDisk);
});

it('never opens a direct connection to the tenant database, even with a direct block configured', function () {
    // Laravel 13 migrates through "<connection>::direct" when a connection has
    // a "direct" block, and caches it under that name, which purging the
    // tenant connection would not drop. The package drops the block, as it
    // drops the "url" one: it would point every tenant at another database.
    config()->set('database.connections.tenant', ['direct' => ['database' => '/tmp/elsewhere.sqlite']]);

    $this->createTenant('acme');
    Tenant::identify('acme');

    $migrating = app('migrator')->usingConnection(null, fn () => DB::connection()->getName());

    expect(config('database.connections.tenant'))->not->toHaveKey('direct')
        ->and($migrating)->toBe('tenant')
        // Laravel only opens direct connections for PostgreSQL: this part
        // guards the framework behaviour, not the package.
        ->and(array_keys(DB::getConnections()))->not->toContain('tenant::direct');
});
