<?php

use Illuminate\Support\Facades\Log;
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

it('gives the tenant to links rendered on the server without the SSR gateway of the package, and warns', function () {
    Log::spy();

    $this->get('/acme/ssr-page')
        ->assertOk()
        ->assertSee('<a href="/acme/login">Login</a>', false)
        ->assertSee('{"url":"\\/acme\\/login"}', false)
        ->assertDontSee('__em_tenant__', false);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'server-side rendering'))->once();
});

it('tells the tenant to a page whose body mentions the meta tag', function () {
    $this->get('/acme/mentions-meta')
        ->assertOk()
        ->assertSee('<head><meta name="easy-multitenancy-tenant" content="acme">', false);
});
