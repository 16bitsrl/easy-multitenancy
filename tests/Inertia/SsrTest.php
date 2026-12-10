<?php

use Bit16\EasyMultitenancy\Inertia\TenantSsrGateway;
use Inertia\Inertia;
use Inertia\Ssr\Gateway;

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
    $this->fakeSsrServer();
});

it('renders tenant pages on the server with the links of their tenant', function () {
    $this->get('/acme/settings/profile')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="/acme/settings/profile">', false)
        ->assertSee('<div id="app" data-url="/acme/settings/profile">', false)
        ->assertSee('<a href="/acme/login">Login</a>', false)
        ->assertSee('<a href="/pricing">Pricing</a>', false)
        // The link of the page is active, as in the browser.
        ->assertSee('<a href="/acme/settings/profile" data-active="yes">Profile</a>', false);

    // Node never sees the tenant: one server renders every tenant, without
    // state kept between requests.
    expect($this->rendered[0]['url'])->toBe('/__em_tenant__/settings/profile');
});

it('renders each tenant with its own links, request after request', function () {
    $this->get('/acme/settings/profile')->assertSee('<a href="/acme/login">', false);
    $this->get('/globex/settings/profile')
        ->assertSee('<a href="/globex/login">', false)
        ->assertDontSee('acme', false);
});

it('keeps the page data of the browser on the URL of the tenant', function () {
    $this->get('/acme/settings/profile')
        ->assertSee('"url":"\/acme\/settings\/profile"', false);
});

it('renders the URLs of the tenant in props as the URL of the page, for the active state of links', function () {
    $this->get('/acme/settings/links')
        ->assertOk()
        ->assertSee('<p data-here="active" data-here-absolute="active">', false)
        // The browser gets the props as sent.
        ->assertSee('"here":"\/acme\/settings\/links"', false)
        ->assertSee('"hereAbsolute":"http:\/\/localhost\/acme\/settings\/links"', false);

    expect($this->rendered[0]['props']['here'])->toBe('/__em_tenant__/settings/links')
        ->and($this->rendered[0]['props']['hereAbsolute'])->toBe('http://localhost/__em_tenant__/settings/links');
});

it('leaves text looking like the tenant placeholder as it is', function () {
    $this->get('/acme/settings/links')
        ->assertOk()
        ->assertSee('>literal __em_tenant__ and /__em_tenant__/x in a prop</p>', false)
        ->assertSee('"text":"literal __em_tenant__ and \/__em_tenant__\/x in a prop"', false);

    $this->get('/central-links')
        ->assertOk()
        ->assertSee('<p data-here="active" data-here-absolute="active">literal __em_tenant__ and /__em_tenant__/x in a prop</p>', false);
});

it('renders pages outside tenants without the tenant placeholder', function () {
    $this->get('/welcome')
        ->assertOk()
        ->assertSee('<div id="app" data-url="/welcome">', false)
        ->assertSee('<a href="/login">Login</a>', false)
        ->assertDontSee('__em_tenant__', false);
});

it('keeps the gateway options of Inertia', function () {
    expect(app(Gateway::class))->toBeInstanceOf(TenantSsrGateway::class);

    Inertia::disableSsr();

    $this->get('/acme/settings/profile')->assertOk()->assertDontSee('data-url', false);
    expect($this->rendered)->toBe([]);
});
