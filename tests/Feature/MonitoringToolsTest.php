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
