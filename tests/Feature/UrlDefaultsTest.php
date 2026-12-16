<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;

/*
 * Regression: response-phase URL generation (e.g. Livewire's auto-injected
 * update endpoint, or debug middleware) runs after IdentifyTenant has forgotten
 * the tenant. The generator keeps the tenant of the request for them, without
 * touching the URL defaults, which are the app's.
 */

it('keeps generating tenant route urls after the tenant context is forgotten', function () {
    $this->createTenant('acme');

    // Mirror what IdentifyTenant does over a request: identify the tenant,
    // keep it for the response phase, then forget it as the response unwinds.
    Tenant::identify('acme');
    app('url')->useRequestTenant('acme');
    Tenant::forget();

    expect(Tenant::current())->toBeNull()
        ->and(route('dashboard', [], false))->toBe('/acme/dashboard');
});

it('generates the tenant urls of the response phase through the identify middleware', function () {
    $this->createTenant('acme');

    // Response phase, as when Livewire injects its assets on RequestHandled:
    // the request is still in its tenant (left once it is terminated).
    $generated = null;
    Event::listen(RequestHandled::class, function () use (&$generated) {
        $generated = [Tenant::current(), route('dashboard', [], false)];
    });

    $this->get('/acme/dashboard')->assertOk();

    expect($generated)->toBe(['acme', '/acme/dashboard'])
        ->and(Tenant::current())->toBeNull();
});
