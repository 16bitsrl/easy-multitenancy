<?php

use Bit16\EasyMultitenancy\Facades\Tenant;

/*
 * The CardDAV/CalDAV server of monicahq/laravel-sabre takes its base URI from
 * laravelsabre.path ("dav"), as the prefix of its routes. Its routes are
 * tenant routes (/acme/dav/...): so is its base URI in a tenant.
 */

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
    Tenant::forget();
});

it('serves the dav server under the tenant with the base uri of the tenant', function (string $tenant) {
    $this->get("/{$tenant}/dav/addressbooks/alice")->assertOk()->assertSee("base:/{$tenant}/dav/");
    $this->get("/{$tenant}/dav")->assertOk()->assertSee("base:/{$tenant}/dav/");

    expect(config('laravelsabre.path'))->toBe('dav');
})->with(['acme', 'globex']);

it('puts the base uri back when the tenant is left', function () {
    Tenant::identify('acme');
    expect(config('laravelsabre.path'))->toBe('acme/dav');

    Tenant::identify('globex');
    expect(config('laravelsabre.path'))->toBe('globex/dav');

    Tenant::forget();
    expect(config('laravelsabre.path'))->toBe('dav');
});
