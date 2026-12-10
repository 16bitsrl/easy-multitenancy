<?php

/*
 * Route::redirect() inside a tenant: a relative destination is resolved by the
 * browser from the tenant page, so it already is in the tenant.
 */

beforeEach(function () {
    $this->createTenant('acme');
});

it('keeps a relative redirect destination relative to the tenant page', function () {
    $response = $this->get('/acme/old-dashboard')->assertRedirect();

    // Resolved by the browser from /acme/old-dashboard: /acme/dashboard.
    expect($response->headers->get('Location'))->toBe('dashboard');
});

it('keeps a redirect from the root of the site in the tenant', function () {
    $response = $this->get('/acme/old/account')->assertRedirect();

    expect($response->headers->get('Location'))->toBe('/acme/account');
});

it('redirects to another site unchanged', function () {
    $response = $this->get('/acme/docs')->assertRedirect();

    expect($response->headers->get('Location'))->toBe('https://example.com/docs');
});
