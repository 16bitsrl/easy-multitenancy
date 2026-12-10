<?php

use Tighten\Ziggy\Ziggy;

// Ziggy builds a URL from its base URL and the route URI, which already has
// the tenant segment (filled from the URL defaults).
beforeEach(function () {
    $this->createTenant('acme');
});

it('gives Ziggy the root of the site, so its URLs have the tenant once', function () {
    Ziggy::clearRoutes();

    $ziggy = $this->get('/acme/ziggy')->assertOk()->json();

    expect($ziggy['url'])->toBe('http://localhost')
        ->and($ziggy['defaults'])->toMatchArray(['tenant' => 'acme'])
        ->and($ziggy['routes']['dashboard']['uri'])->toBe('{tenant}/dashboard');

    // What route('dashboard') computes in the browser.
    expect($ziggy['url'].'/'.str_replace('{tenant}', $ziggy['defaults']['tenant'], $ziggy['routes']['dashboard']['uri']))
        ->toBe('http://localhost/acme/dashboard');
});

it('keeps url("/") on the tenant root elsewhere', function () {
    $this->get('/acme/links')->assertOk();

    \Bit16\EasyMultitenancy\Facades\Tenant::identify('acme');

    expect(url('/'))->toBe('http://localhost/acme');
});
