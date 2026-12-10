<?php

use Illuminate\Support\Facades\URL;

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

it('redirects to a central page from a tenant', function () {
    $response = $this->get('/acme/old-pricing')->assertRedirect();

    expect($response->headers->get('Location'))->toBe('/pricing');
});

it('keeps a redirect in the tenant under the path of a forced root URL', function () {
    URL::forceRootUrl('http://example.com/app');

    $response = $this->get('http://example.com/acme/old/account')->assertRedirect();

    expect($response->headers->get('Location'))->toBe('/app/acme/account');
});

it('keeps a redirect in the tenant in an app served from a folder', function (string $folder) {
    $server = ['SCRIPT_NAME' => "/{$folder}/index.php", 'SCRIPT_FILENAME' => "/var/www/{$folder}/index.php"];

    $response = $this->call('GET', "/{$folder}/acme/old/account", [], [], [], $server)->assertRedirect();

    // Relative to the site, without the folder, as Laravel generates it.
    expect($response->headers->get('Location'))->toBe('/acme/account');
})->with([
    'a folder' => 'sub',
    // The destination path is not taken for the folder.
    'a folder named like the destination' => 'account',
]);
