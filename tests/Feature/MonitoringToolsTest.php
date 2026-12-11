<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Traits\ChecksRouteExclusions;
use Illuminate\Support\Facades\DB;

function excludedByDefault(string $uri): bool
{
    $checker = new class () {
        use ChecksRouteExclusions;

        public function check(string $uri): bool
        {
            return $this->shouldExcludeRoute(null, null, $uri);
        }
    };

    return $checker->check($uri);
}

it('keeps the dashboard of Pulse central, like those of Horizon and Telescope', function () {
    expect(excludedByDefault('pulse'))->toBeTrue()
        ->and(excludedByDefault('pulse/anything'))->toBeTrue()
        ->and(excludedByDefault('horizon/dashboard'))->toBeTrue()
        ->and(excludedByDefault('pulses'))->toBeFalse();
});

it('records the entries of Pulse in the central database from the requests of tenants', function () {
    config()->set('pulse.storage.database.connection', null);
    $central = DB::getDefaultConnection();
    $this->createTenant('acme');

    Tenant::identify('acme');

    expect(DB::getDefaultConnection())->not->toBe($central)
        ->and(config('pulse.storage.database.connection'))->toBe($central);

    Tenant::forget();
});

// Only the mail configuration is put back between tenants
// (context.restored_config): what the package sets in a tenant is undone by
// the package itself, as for the queue connections.
it('gives Pulse back the connection of the app when the tenant is left', function () {
    config()->set('pulse.storage.database.connection', null);
    $central = DB::getDefaultConnection();
    $this->createTenant('acme');
    $this->createTenant('globex');
    Tenant::forget();

    Tenant::identify('acme');
    Tenant::identify('globex');

    expect(config('pulse.storage.database.connection'))->toBe($central);

    Tenant::forget();

    expect(config('pulse.storage.database.connection'))->toBeNull();

    Tenant::identify('acme');

    expect(config('pulse.storage.database.connection'))->toBe($central);

    Tenant::forget();
});

it('leaves the connection the app gave to Pulse', function () {
    config()->set('pulse.storage.database.connection', 'pulse');
    $this->createTenant('acme');

    Tenant::identify('acme');

    expect(config('pulse.storage.database.connection'))->toBe('pulse');

    Tenant::forget();
});

it('leaves the configuration alone when Pulse is not installed', function () {
    config()->set('pulse', null);
    $this->createTenant('acme');

    Tenant::identify('acme');

    expect(config('pulse'))->toBeNull();

    Tenant::forget();
});

// Neon S5: Pulse's dashboard at the path of PULSE_PATH.
it('keeps the dashboard of Pulse central at the path Pulse is given', function () {
    config()->set('pulse.path', 'admin/pulse');

    expect(excludedByDefault('admin/pulse'))->toBeTrue()
        ->and(excludedByDefault('admin/pulse/servers'))->toBeTrue()
        ->and(excludedByDefault('admin/users'))->toBeFalse();
});
