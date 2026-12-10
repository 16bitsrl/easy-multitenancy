<?php

use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

it('identifies the tenant from the url prefix', function () {
    $this->createTenant('acme');

    $this->get('/acme/dashboard')
        ->assertOk()
        ->assertSee('tenant:acme');
});

it('returns 404 for an unknown tenant', function () {
    $this->get('/acme/dashboard')->assertNotFound();
});

it('keeps routes excluded by name unprefixed and without a tenant', function () {
    $this->get('/landing')
        ->assertOk()
        ->assertSee('central:none');
});

it('dispatches TenantIdentified when resolving a tenant route', function () {
    $this->createTenant('acme');

    Event::fake([TenantIdentified::class]);

    $this->get('/acme/dashboard')->assertOk();

    Event::assertDispatched(TenantIdentified::class, fn ($event) => $event->tenant === 'acme');
    Event::assertDispatchedTimes(TenantIdentified::class, 1);
});

it('isolates two tenants across separate requests', function () {
    $this->createTenant('acme');
    $this->createTenant('contoso');

    $this->get('/acme/dashboard')->assertSee('tenant:acme');
    expect(Tenant::current())->toBeNull();

    $this->get('/contoso/dashboard')->assertSee('tenant:contoso');
    expect(Tenant::current())->toBeNull();
});

it('does not treat malformed path segments as tenants', function () {
    $route = app('router')->getRoutes()->getByName('dashboard');

    expect($route->wheres)->toHaveKey('tenant');
    $this->get('/Not_A_Tenant/dashboard')->assertNotFound();
});

it('serves a route whose parameter names were read before it was prefixed', function () {
    $this->createTenant('acme');

    $this->get('/acme/early-names/5')->assertOk()->assertSee('item:5 tenant:acme');
});

it('serves a route declared with the tenant segment and the tenant middleware from a group', function () {
    $this->createTenant('acme');

    expect(app('router')->getRoutes()->getByName('grouped')->uri())->toBe('{tenant}/grouped');

    $this->get('/acme/grouped')->assertOk()->assertSee('grouped:acme');

    Tenant::identify('acme');
    expect(route('grouped', [], false))->toBe('/acme/grouped');
    Tenant::forget();

    expect(route('grouped', [], false))->toBe('/?to=%2Fgrouped');

    // Recognized from the route cache as well.
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $this->get('/acme/grouped')->assertOk()->assertSee('grouped:acme');
    expect(route('grouped', [], false))->toBe('/?to=%2Fgrouped');
});

it('refuses a page of another tenant while a tenant is active', function () {
    // Livewire replays the middleware of the page in its update request,
    // inside the tenant of that request: a page of another tenant is refused
    // there, whatever Livewire checks itself.
    $this->createTenant('acme');
    $this->createTenant('globex');
    Tenant::identify('acme');

    // A full URL: url() would put a path in the active tenant.
    $this->get('http://localhost/globex/dashboard')->assertNotFound();
    expect(Tenant::current())->toBe('acme');

    // The page of the active tenant is served, without the tenant argument.
    $this->get('/acme/posts/42')->assertOk()->assertSee('post:42');
    expect(Tenant::current())->toBe('acme');
});

it('leaves the URL defaults of the app alone in a request inside the active tenant', function () {
    $this->createTenant('acme');
    Tenant::identify('acme');
    URL::defaults(['tenant' => 'team-7']);

    $this->get('/acme/dashboard')->assertOk();

    expect(URL::getDefaultParameters()['tenant'] ?? null)->toBe('team-7');
});
