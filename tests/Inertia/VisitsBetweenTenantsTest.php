<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Inertia\HandleInertiaRequests;
use Inertia\Inertia;

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
    Inertia::disableSsr();
});

/**
 * The asset version of a page loaded in the browser, which Inertia sends
 * back with each visit from that page.
 */
function pageVersion($test, string $url): string
{
    $html = $test->get($url)->assertOk()->getContent();

    preg_match('#<script data-page="app" type="application/json">(.*?)</script>#s', $html, $match);

    return (string) json_decode($match[1], true)['version'];
}

function inertiaVisit($test, string $url, ?string $version, array $headers = [])
{
    return $test->get($url, ['X-Inertia' => 'true', ...($version === null ? [] : ['X-Inertia-Version' => $version]), ...$headers]);
}

it('serves Inertia visits between pages of the same tenant, whatever the referer', function (?string $referer) {
    $version = pageVersion($this, '/acme/settings/profile');

    inertiaVisit($this, '/acme/settings/profile?tab=2', $version, $referer === null ? [] : ['Referer' => $referer])
        ->assertOk()
        ->assertJsonPath('component', 'Profile');
})->with([
    'no referer (no-referrer)' => null,
    'the origin only (origin, strict-origin)' => 'http://localhost/',
    'the page' => 'http://localhost/acme/settings/profile',
    'a page of another tenant' => 'http://localhost/globex/settings/profile',
]);

it('loads in full an Inertia visit from a page of another tenant, whatever the referer', function (?string $referer) {
    $version = pageVersion($this, '/acme/settings/profile');

    inertiaVisit($this, '/globex/settings/profile?tab=1', $version, $referer === null ? [] : ['Referer' => $referer])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'http://localhost/globex/settings/profile?tab=1');

    expect(Tenant::current())->toBeNull();
})->with([
    'no referer' => null,
    'the origin only' => 'http://localhost/',
    'a page of the tenant visited' => 'http://localhost/globex/settings/profile',
]);

it('loads in full Inertia visits between central pages and pages of tenants', function () {
    $central = pageVersion($this, '/welcome');
    $tenant = pageVersion($this, '/acme/settings/profile');

    inertiaVisit($this, '/acme/settings/profile', $central)->assertStatus(409);
    inertiaVisit($this, '/pricing', $tenant)->assertStatus(409);
    inertiaVisit($this, '/pricing', $central)->assertOk();
});

it('tells tenants apart in apps without an asset version', function () {
    HandleInertiaRequests::$assetVersion = null;

    $central = pageVersion($this, '/welcome');
    $tenant = pageVersion($this, '/acme/settings/profile');

    expect($central)->toBe('');

    // The client sends no version from a page without one.
    inertiaVisit($this, '/acme/settings/profile', null)->assertStatus(409);
    inertiaVisit($this, '/acme/settings/profile', $tenant)->assertOk();
    inertiaVisit($this, '/globex/settings/profile', $tenant)->assertStatus(409);
    inertiaVisit($this, '/welcome', $tenant)->assertStatus(409);
    inertiaVisit($this, '/welcome', null)->assertOk();
});

it('still loads in full a visit after a new build', function () {
    $version = pageVersion($this, '/acme/settings/profile');
    HandleInertiaRequests::$assetVersion = 'build-2';

    inertiaVisit($this, '/acme/settings/profile', $version)->assertStatus(409);
});

/*
 * A link written without the tenant ("/settings/profile" in a tenant page) is
 * recovered from the referer (see TenantPathRecovery). The Inertia visit
 * stays in the tenant of the page, without a full load nor a loop, and
 * without a referer it loads the tenant picker in full.
 */

it('continues an Inertia visit to a page linked without the tenant in the tenant of the page', function () {
    $version = pageVersion($this, '/acme/settings/profile');
    $referer = ['Referer' => 'http://localhost/acme/settings/links'];

    inertiaVisit($this, '/settings/profile?tab=2', $version, $referer)
        ->assertRedirect('http://localhost/acme/settings/profile?tab=2');

    // The browser follows the redirect with the headers of the visit.
    inertiaVisit($this, '/acme/settings/profile?tab=2', $version, $referer)
        ->assertOk()
        ->assertJsonPath('component', 'Profile');
});

it('loads the tenant picker in full for an Inertia visit to a page linked without the tenant, without referer', function (bool $inertiaOnWebGroup) {
    if ($inertiaOnWebGroup) {
        // As in the starter kits.
        $this->app['router']->pushMiddlewareToGroup('web', HandleInertiaRequests::class);
    }

    $version = pageVersion($this, '/acme/settings/profile');

    inertiaVisit($this, '/settings/profile', $version)
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'http://localhost?to=%2Fsettings%2Fprofile');

    // The picker, loaded in full, is not a loop.
    $this->get('/?to=%2Fsettings%2Fprofile')->assertOk();
})->with([
    'Inertia on the pages only' => false,
    'Inertia on the web group' => true,
]);
