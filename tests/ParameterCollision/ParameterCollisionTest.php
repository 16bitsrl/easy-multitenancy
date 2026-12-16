<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

/*
 * Routes that already have a parameter named like the tenant one (Filament
 * panels with tenancy) keep it: the tenant segment takes another name there.
 */

beforeEach(function () {
    $this->createTenant('acme');
});

it('serves a route with its own tenant parameter inside the tenant', function () {
    $this->get('/acme/app/7/settings')->assertOk()->assertSee('team:7 tenant:acme');
    $this->get('/acme/app/7/members/3')->assertOk()->assertSee('team:7 member:3');
    $this->get('/acme/7/board')->assertOk()->assertSee('board:7 tenant:acme');
});

it('leaves the values of the route\'s own parameter unconstrained', function () {
    // Only the tenant segment takes the form of a tenant identifier.
    $this->get('/acme/app/Team_7/settings')->assertOk()->assertSee('team:Team_7 tenant:acme');
});

it('names the tenant segment apart from a parameter of the domain named like it', function () {
    expect(app('router')->getRoutes()->getByName('team.reports')->uri())->toBe('{_tenant}/reports');

    $this->get('http://team-7.teams.test/acme/reports')->assertOk()->assertSee('reports:team-7 tenant:acme');
});

it('keeps the routes with their own tenant parameter excluded by name or pattern out of tenants', function () {
    expect(app('router')->getRoutes()->getByName('team.webhooks')->uri())->toBe('{tenant}/webhooks')
        ->and(app('router')->getRoutes()->getByName('team.hooks.ping')->uri())->toBe('{tenant}/hooks/ping');

    $this->get('/team-7/webhooks')->assertOk()->assertSee('webhooks:team-7 tenant:none');
    $this->get('/team-7/hooks/ping')->assertOk()->assertSee('ping:team-7 tenant:none');

    // Never filled with the tenant: the parameter is the route's own.
    Tenant::identify('acme');

    expect(route('team.webhooks', ['tenant' => 'team-7'], false))->toBe('/team-7/webhooks')
        ->and(fn () => route('team.webhooks'))->toThrow(UrlGenerationException::class);
});

it('answers unknown paths of a tenant with a 404', function () {
    $this->get('/acme/nonexistent')->assertNotFound();
    $this->get('/acme/app/7')->assertNotFound();
    $this->get('/missing/app/7/settings')->assertNotFound();
});

it('compiles the routes for the route cache and serves them from it', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $this->get('/acme/app/7/settings')->assertOk()->assertSee('team:7 tenant:acme');
    $this->get('/acme/7/board')->assertOk()->assertSee('board:7 tenant:acme');
    $this->get('/acme/dashboard')->assertOk()->assertSee('tenant:acme');
    $this->get('/acme/nonexistent')->assertNotFound();
});

it('generates the URLs of a route with its own tenant parameter', function () {
    Tenant::identify('acme');

    expect(route('team.settings', ['tenant' => 7], false))->toBe('/acme/app/7/settings')
        ->and(route('team.members', ['tenant' => 7, 'member' => 3], false))->toBe('/acme/app/7/members/3')
        ->and(route('team.board', ['tenant' => 7], false))->toBe('/acme/7/board')
        // Another tenant, under the name of the tenant segment of these routes.
        ->and(route('team.settings', ['tenant' => 7, '_tenant' => 'globex'], false))->toBe('/globex/app/7/settings')
        // Other routes take the tenant under its usual name.
        ->and(route('dashboard', ['tenant' => 'globex'], false))->toBe('/globex/dashboard')
        ->and(route('dashboard', [], false))->toBe('/acme/dashboard');
});

it('never fills the own parameter of a route with the tenant', function () {
    Tenant::identify('acme');

    route('team.settings');
})->throws(UrlGenerationException::class);

it('keeps the URL default the app sets for its own tenant parameter, in the request and after it', function () {
    $generated = null;
    Event::listen(RequestHandled::class, function () use (&$generated) {
        $generated = [Tenant::current(), route('dashboard', [], false), route('team.settings', [], false)];
    });

    $this->get('/acme/app/team-7/links')
        ->assertOk()
        ->assertExactJson(['settings' => '/acme/app/team-7/settings', 'dashboard' => '/acme/dashboard']);

    expect($generated)->toBe(['acme', '/acme/dashboard', '/acme/app/team-7/settings']);

    // After the request the tenant is gone; the app's default stays, as without the package.
    expect(URL::getDefaultParameters()['tenant'] ?? null)->toBe('team-7')
        ->and(route('dashboard', [], false))->toBe('/team-7/dashboard');
});

it('links a route with its own tenant parameter from outside tenants', function () {
    expect(route('team.settings', ['tenant' => 7], false))->toBe('/?to=%2Fapp%2F7%2Fsettings');

    $this->post('/', ['tenant' => 'acme', 'to' => '/app/7/settings'])->assertRedirect('/acme/app/7/settings');
});

it('notes in tenant:upgrade-check the routes whose tenant segment takes another name', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    mkdir($this->tenantPath.'/app', 0755, true);

    // The actions receive their own "tenant" parameter: nothing to fix.
    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath.'/app']])
        ->expectsOutputToContain('{_tenant}/app/{tenant}/members/{member}')
        ->expectsOutputToContain('Nothing to upgrade')
        ->assertExitCode(0);
});
