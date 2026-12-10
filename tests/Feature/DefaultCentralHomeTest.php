<?php

it('serves the default central home at / with the app name and tenant picker', function () {
    config()->set('app.name', 'Acme Suite');

    $this->get('/')
        ->assertOk()
        ->assertSee('Acme Suite')
        ->assertSee('Recent tenants')
        ->assertSee('No recently visited tenants.')
        ->assertSee('<html lang="en">', false)
        ->assertSee('name="tenant"', false);
});

it('renders the central home in the application locale', function () {
    app()->setLocale('it');

    $this->get('/')
        ->assertOk()
        ->assertSee('Tenant recenti')
        ->assertSee('Nessun tenant visitato di recente.')
        ->assertSee('<html lang="it">', false);

    $this->followingRedirects()
        ->post('/', ['tenant' => 'ghost'])
        ->assertSee('Tenant non trovato.');
});

it('redirects to the tenant root when the submitted tenant exists', function () {
    $this->createTenant('acme');

    $this->post('/', ['tenant' => 'acme'])->assertRedirect('/acme');
    $this->post('/', ['tenant' => 'ACME'])->assertRedirect('/acme'); // case-insensitive courtesy
});

it('shows a generic "tenant not found" for an invalid identifier', function () {
    $this->followingRedirects()
        ->post('/', ['tenant' => 'Acme Corp'])
        ->assertOk()
        ->assertSee('Tenant not found.');
});

it('shows a generic "tenant not found" for a non-existent tenant and keeps the input', function () {
    $this->followingRedirects()
        ->post('/', ['tenant' => 'ghost'])
        ->assertOk()
        ->assertSee('Tenant not found.')
        ->assertSee('value="ghost"', false);
});

it('lists only existing tenants from the recent-tenants cookie and ignores malformed entries', function () {
    $this->createTenant('acme');

    $this->withCookie('em_recent_tenants', json_encode([
        'acme' => 100,
        'deleted' => 200,
        'Not Valid' => 300,
        'globex' => 'yesterday',
    ]))
        ->get('/')
        ->assertOk()
        ->assertSee('/acme', false)
        ->assertDontSee('/deleted', false)
        ->assertDontSee('Not Valid')
        ->assertDontSee('globex');
});

it('shows when each recent tenant was visited in the application locale', function () {
    $this->createTenant('acme');
    app()->setLocale('it');

    $this->withCookie('em_recent_tenants', json_encode(['acme' => now()->subHours(2)->timestamp]))
        ->get('/')
        ->assertOk()
        ->assertSee('2 ore fa');
});

it('limits how many tenant names one client can try on the tenant picker', function () {
    for ($attempt = 1; $attempt <= 20; $attempt++) {
        $this->post('/', ['tenant' => 'guess-'.$attempt])->assertRedirect('/');
    }

    $this->post('/', ['tenant' => 'guess-21'])->assertTooManyRequests();

    // Showing the picker is not limited.
    $this->get('/')->assertOk();
});

it('keeps counting the tries on the tenant picker across tenant requests with an in-memory cache', function () {
    config()->set('cache.default', 'array');
    $this->createTenant('acme');

    for ($attempt = 1; $attempt <= 19; $attempt++) {
        $this->post('/', ['tenant' => 'guess-'.$attempt])->assertRedirect('/');
    }

    $this->get('/acme/dashboard')->assertOk();

    $this->post('/', ['tenant' => 'guess-20'])->assertRedirect('/');
    $this->post('/', ['tenant' => 'guess-21'])->assertTooManyRequests();
});

it('answers a tenant sent as a list on the tenant picker as an unknown tenant', function () {
    $this->createTenant('acme');

    $this->post('/', ['tenant' => ['acme']])
        ->assertRedirect('/')
        ->assertSessionHas('error');

    $this->get('/')->assertOk();

    $this->post('/', ['tenant' => 'acme', 'to' => ['/dashboard']])->assertRedirect('/acme');
});

it('counts the tries on the tenant picker apart from the other limits of the app', function () {
    for ($attempt = 1; $attempt <= 20; $attempt++) {
        $this->get('/throttled')->assertOk();
    }

    $this->post('/', ['tenant' => 'guess'])->assertRedirect('/');
});
