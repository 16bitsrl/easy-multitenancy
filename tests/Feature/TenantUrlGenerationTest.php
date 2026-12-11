<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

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

it('clears the tenant of the request on octane request boundaries', function () {
    $generated = null;
    // Response phase: the tenant was left, the request's one is still used.
    Event::listen(RequestHandled::class, function () use (&$generated) {
        $this->app['events']->dispatch('Laravel\Octane\Events\RequestReceived');
        $generated = route('dashboard', [], false);
    });

    $this->get('/acme/dashboard')->assertOk();

    expect($generated)->toBe('/?to=%2Fdashboard');
});

it('links a tenant passed positionally from inside another tenant', function () {
    $this->createTenant('globex');
    Tenant::identify('globex');

    expect(route('dashboard', 'acme', false))->toBe('/acme/dashboard')
        ->and(route('dashboard', ['acme'], false))->toBe('/acme/dashboard')
        ->and(route('legacy', ['acme', 5], false))->toBe('/acme/legacy/5')
        // Parameters that leave the tenant out get the current one.
        ->and(route('legacy', [5], false))->toBe('/globex/legacy/5')
        ->and(route('legacy', ['item' => 5], false))->toBe('/globex/legacy/5')
        ->and(route('posts.by-title', ['first'], false))->toBe('/globex/posts-by-title/first');
});

it('keeps a URL default the app set itself after a tenant request', function () {
    URL::defaults(['locale' => 'it', 'tenant' => 'kept']);

    $this->get('/acme/dashboard')->assertOk();

    expect(URL::getDefaultParameters())->toMatchArray(['locale' => 'it', 'tenant' => 'kept']);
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

// Neon V2: as before, Ziggy and the app read the tenant there.
it('gives the tenant as the URL default of the tenant parameter, in a request of a tenant and once identified', function () {
    $seen = null;
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/defaults', function () use (&$seen) {
        $seen = URL::getDefaultParameters();

        return 'ok';
    });
    app('router')->getRoutes()->refreshNameLookups();

    $this->get('/acme/defaults')->assertOk();

    expect($seen)->toHaveKey('tenant', 'acme')
        ->and(URL::getDefaultParameters())->not->toHaveKey('tenant');

    Tenant::identify('acme');

    expect(URL::getDefaultParameters())->toHaveKey('tenant', 'acme');
});
