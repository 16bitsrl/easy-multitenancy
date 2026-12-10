<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\View;

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
});

it('tells the tenant of the page to the generated routes in a meta tag', function () {
    $this->get('/acme/page')
        ->assertOk()
        ->assertSee('<head><meta name="easy-multitenancy-tenant" content="acme">', false);
});

it('keeps the view of a page it tells the tenant to, for the assertions of tests', function () {
    // Inertia's assertInertia() reads the page from the view data.
    View::addLocation(dirname(__DIR__).'/Fixtures/views');

    $this->get('/acme/view-page')
        ->assertOk()
        ->assertSee('<head><meta name="easy-multitenancy-tenant" content="acme">', false)
        ->assertViewIs('page')
        ->assertViewHas('title', 'Page');
});

it('adds no meta tag outside tenants, to responses other than pages, or to Inertia responses', function () {
    $this->get('/about')->assertOk()->assertDontSee('easy-multitenancy-tenant', false);
    $this->get('/acme/data')->assertOk()->assertExactJson(['page' => 'data']);
    $this->get('/acme/login')->assertOk()->assertSee('login')->assertDontSee('easy-multitenancy-tenant', false);
});

it('reloads an Inertia visit coming from a page of another tenant, which would keep that tenant in the browser', function () {
    $this->get('/globex/page?tab=1', ['X-Inertia' => 'true', 'Referer' => 'http://localhost/acme/page'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'http://localhost/globex/page?tab=1');

    // From a page outside tenants.
    $this->get('/globex/page', ['X-Inertia' => 'true', 'Referer' => 'http://localhost/about'])
        ->assertStatus(409);

    expect(Tenant::current())->toBeNull();
});

it('serves Inertia visits from a page of the same tenant, and other requests from anywhere', function () {
    $this->get('/acme/page', ['X-Inertia' => 'true', 'Referer' => 'http://localhost/acme/settings/profile'])->assertOk();
    $this->get('/acme/page', ['X-Inertia' => 'true', 'Referer' => 'http://localhost/acme'])->assertOk();
    $this->get('/acme/page', ['X-Inertia' => 'true'])->assertOk();
    $this->get('/acme/page', ['Referer' => 'http://localhost/globex/page'])->assertOk();
    $this->post('/acme/login', [], ['X-Inertia' => 'true', 'Referer' => 'http://localhost/globex/page'])->assertOk();
});

it('reloads an Inertia visit coming from the root of the site', function () {
    $this->get('/acme/page', ['X-Inertia' => 'true', 'Referer' => 'http://localhost'])->assertStatus(409);
    $this->get('/acme/page', ['X-Inertia' => 'true', 'Referer' => 'http://localhost/?to=x'])->assertStatus(409);
});
