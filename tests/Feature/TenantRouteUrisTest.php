<?php

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;

/*
 * The URI of a tenant route without its tenant segment, as the package reads
 * it in several places.
 */

function tenantRouteCollection(array $routes): RouteCollection
{
    $collection = new RouteCollection();

    foreach ($routes as [$uri, $tenant]) {
        $collection->add(new Route(['POST'], $uri, [
            'uses' => BroadcastController::class.'@authenticate',
            'controller' => BroadcastController::class.'@authenticate',
            ...($tenant ? [TenantParameter::ACTION_KEY => 'tenant'] : ['central' => true]),
        ]));
    }

    return $collection;
}

it('sends to the tenant the authorizations of the tenant routes of BroadcastController without other parameters', function () {
    app('router')->setRoutes(tenantRouteCollection([
        ['{tenant}/api/broadcasting/auth', true],
        ['{tenant}/api/{version}/broadcasting/auth', true],
        ['central/broadcasting/auth', false],
    ]));

    expect(TenantBroadcaster::authorizationPaths())->toBe([
        '/broadcasting/auth',
        '/broadcasting/user-auth',
        '/api/broadcasting/auth',
    ]);
});
