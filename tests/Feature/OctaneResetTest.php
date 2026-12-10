<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;

it('flushes the tenant context on octane request lifecycle events', function (string $event) {
    $this->createTenant('acme');
    Tenant::identify('acme');

    expect(Tenant::current())->toBe('acme');
    expect(DB::getDefaultConnection())->toBe(config('easy-multitenancy.database.connection'));

    $this->app['events']->dispatch($event);

    expect(Tenant::current())->toBeNull();
    expect(DB::getDefaultConnection())->toBe('testing');
})->with([
    'Laravel\Octane\Events\RequestReceived',
    'Laravel\Octane\Events\RequestTerminated',
    'Laravel\Octane\Events\TaskReceived',
    'Laravel\Octane\Events\TickReceived',
]);

it('flushes the tenant context of the request sandbox, not of the application booted by octane', function (string $event) {
    $this->createTenant('acme');

    // Octane serves each request with a clone of the booted application. With
    // cached routes the tenant manager is first resolved by the clone.
    $booted = $this->app;
    $booted->forgetInstance('tenant');
    Tenant::clearResolvedInstance('tenant');
    $sandbox = clone $booted;
    Container::setInstance($sandbox);
    Facade::setFacadeApplication($sandbox);

    try {
        Tenant::identify('acme');

        $sandbox['events']->dispatch($event, [(object) ['app' => $booted, 'sandbox' => $sandbox]]);

        expect($sandbox->make('tenant')->current())->toBeNull()
            ->and($sandbox['db']->getDefaultConnection())->toBe('testing');
    } finally {
        Container::setInstance($booted);
        Facade::setFacadeApplication($booted);
        Tenant::clearResolvedInstance('tenant');
    }
})->with([
    'Laravel\Octane\Events\RequestReceived',
    'Laravel\Octane\Events\RequestTerminated',
    'Laravel\Octane\Events\TaskReceived',
    'Laravel\Octane\Events\TickReceived',
]);
