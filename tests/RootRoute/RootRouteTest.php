<?php

/*
 * Regression: registering the default central home must not evict an app root
 * route that was auto-prefixed to "{tenant}" (they share the "/" collection
 * slot until the index is rebuilt).
 */

it('keeps the app root route reachable under its tenant prefix', function () {
    $this->createTenant('acme');

    $this->get('/acme')
        ->assertOk()
        ->assertSee('app-root:acme');
});

it('still serves the default central home alongside a prefixed app root', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('Recent tenants');
});

it('keeps the prefixed root route when compiling for the route cache', function () {
    // compile() is what `route:cache` runs. It generates names for the unnamed
    // central "/" routes and re-adds them, which used to evict the prefixed app
    // root route from the collection and drop its name from the cached routes.
    $compiled = app('router')->getRoutes()->compile();

    expect($compiled['attributes'])->toHaveKey('home')
        ->and($compiled['attributes']['home']['uri'])->toBe('{tenant}');

    // The central home "/" still makes it into the compiled routes too.
    expect(collect($compiled['attributes'])->pluck('uri'))->toContain('/');

    // Name-based generation resolves the prefixed root route from the cache.
    expect(route('home', ['tenant' => 'acme'], false))->toBe('/acme');
});

it('serves central routes registered after the app root instead of treating them as a tenant', function () {
    $this->createTenant('acme');

    $this->get('/about')->assertOk()->assertSee('about:none');
    $this->get('/acme')->assertOk()->assertSee('app-root:acme');
});

it('keeps central routes ahead of the tenant root once routes are cached', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $this->get('/about')->assertOk()->assertSee('about:none');
});

it('keeps a central catch-all route after the tenant routes, where it was registered', function (bool $cached) {
    $this->createTenant('acme');

    if ($cached) {
        $router = app('router');
        $router->setCompiledRoutes($router->getRoutes()->compile());
    }

    $this->get('/acme')->assertOk()->assertSee('app-root:acme');
    $this->get('/acme/dashboard')->assertOk()->assertSee('tenant:acme');
    // Paths that cannot be a tenant still reach it.
    $this->get('/About_Us')->assertOk()->assertSee('central-page:About_Us');
})->with(['registered' => false, 'cached' => true]);

it('serves the app root named "home" as the root page of each tenant', function () {
    $this->createTenant('acme');

    $this->get('/acme')
        ->assertOk()
        ->assertSee('app-root:acme login=http://localhost/acme/login');

    expect(route('home', ['tenant' => 'acme'], false))->toBe('/acme');
});

it('sends users back to the tenant root after a redirect to "/"', function () {
    $this->createTenant('acme');

    $this->post('/acme/logout')->assertRedirect('/acme');
    $this->get('/acme')->assertOk();
});
