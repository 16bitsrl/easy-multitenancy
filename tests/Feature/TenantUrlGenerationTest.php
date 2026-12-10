<?php

use Bit16\EasyMultitenancy\Facades\Tenant;

beforeEach(function () {
    $this->createTenant('acme');
});

it('generates tenant and central urls correctly from a tenant request', function () {
    $links = $this->get('/acme/links')->assertOk()->json();

    expect($links)
        ->dashboard->toBe('/acme/dashboard')
        ->pricing_route->toBe('/pricing')
        ->pricing_url->toBe('http://localhost/pricing')
        ->mailto->toBe('mailto:hello@example.com')
        ->fragment->toBe('#top')
        ->lookalike->toBe('http://localhost/acme/acme-docs/intro')
        ->already_prefixed->toBe('http://localhost/acme/dashboard')
        ->root_with_query->toBe('http://localhost/acme?tab=1')
        ->root_with_fragment->toBe('http://localhost/acme#top');
});

it('does not carry the tenant url default over to later requests', function () {
    $this->get('/acme/dashboard')->assertOk();

    expect(Tenant::current())->toBeNull();
    expect(route('dashboard', [], false))->toBe('/?to=%2Fdashboard');
});

it('clears the tenant url default on octane request boundaries', function () {
    Tenant::identify('acme');
    URL::defaults(['tenant' => 'acme']);

    $this->app['events']->dispatch('Laravel\Octane\Events\RequestReceived');

    expect(route('dashboard', [], false))->toBe('/?to=%2Fdashboard');
});

it('keeps tenant-prefixed group routes working once routes are cached', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $this->get('/acme/admin/review')->assertOk()->assertSee('review:acme');
    $this->get('/acme/dashboard')->assertOk()->assertSee('tenant:acme');
    $this->get('/pricing')->assertOk()->assertSee('pricing:none');
});

it('generates URLs from cached routes when the URL generator was resolved before they were loaded', function () {
    $router = app('router');
    $compiled = $router->getRoutes()->compile();

    // As at boot, before the route cache is loaded: no routes yet, and a
    // provider resolving the URL generator (a Filament panel calling url()).
    (fn () => $this->routes = new \Illuminate\Routing\RouteCollection())->call($router);
    app()->offsetUnset('routes');
    app()->forgetInstance('url');
    \Illuminate\Support\Facades\URL::clearResolvedInstance('url');
    url('images/logo.svg');

    $router->setCompiledRoutes($compiled);

    $this->get('/acme/links')->assertOk()->assertJsonPath('dashboard', '/acme/dashboard');
});
