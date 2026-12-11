<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Artisan;

/*
 * The API is served at /{tenant}/api/...: the paths of config/cors.php
 * (Laravel's default: "api/*", "sanctum/csrf-cookie"), compared with the
 * path of the request, also match under the segment of a tenant, and only
 * there: right after the first segment, when it is a tenant.
 */

beforeEach(function () {
    $this->createTenant('acme');
});

it('answers the cross-origin requests to the api of a tenant with the default cors paths', function () {
    expect(config('cors.paths'))->toContain('api/*', 'sanctum/csrf-cookie');

    $this->getJson('/acme/api/ping', ['Origin' => 'https://spa.example.com'])
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*');
});

it('answers the cors preflight of the api of a tenant', function () {
    $this->call('OPTIONS', '/acme/api/ping', server: [
        'HTTP_ORIGIN' => 'https://spa.example.com',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
});

it('leaves the other paths without cors headers', function () {
    $this->getJson('/acme/api-links', ['Origin' => 'https://spa.example.com'])
        ->assertOk()
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});

// R7-13: a web page with an "api" segment further down is not the API.
it('leaves without cors headers the web pages with an api segment past the first one', function (string $path) {
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/docs/api/intro', fn () => 'web page of the tenant');
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/admin/reports/api/export', fn () => 'web page of the tenant');
    Tenant::centralRoutes(fn ($router) => $router->middleware('web')->get('landing/api/pricing', fn () => 'central web page'));
    // Central routes first, as once booted: run first in the process, the
    // route was left under its marker and answered 404.
    (fn () => $this->reindexRoutes())->call(app()->getProvider(Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider::class));

    $response = $this->get($path, ['Origin' => 'https://evil.example']);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBeNull();
})->with([
    'a web page of a tenant' => '/acme/docs/api/intro',
    'a deeper web page of a tenant' => '/acme/admin/reports/api/export',
    'a central web page' => '/landing/api/pricing',
]);

// R7-13b: with credentials, the origin of the SPA could read these pages
// with the session cookie.
it('does not let the origin of the spa read with credentials a web page with an api segment', function () {
    config()->set('cors.supports_credentials', true);
    config()->set('cors.allowed_origins', ['https://spa.example.com']);

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/admin/api/tokens', fn () => 'the tokens page');

    $response = $this->get('/acme/admin/api/tokens', ['Origin' => 'https://spa.example.com']);

    expect($response->headers->get('Access-Control-Allow-Credentials'))->toBeNull();

    $this->getJson('/acme/api/ping', ['Origin' => 'https://spa.example.com'])
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

it('leaves without cors headers a first segment that is not a tenant', function () {
    Tenant::centralRoutes(fn ($router) => $router->middleware('web')->get('landing/api/pricing', fn () => 'central web page'));

    $this->get('/landing/api/pricing', ['Origin' => 'https://spa.example.com'])->assertHeaderMissing('Access-Control-Allow-Origin');
    $this->getJson('/globex/api/ping', ['Origin' => 'https://spa.example.com'])->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('answers on the paths listed for the host of the request', function () {
    config()->set('cors.paths', ['localhost' => ['api/*']]);

    $this->getJson('/acme/api/ping', ['Origin' => 'https://spa.example.com'])->assertHeader('Access-Control-Allow-Origin', '*');
    $this->getJson('/acme/api-links', ['Origin' => 'https://spa.example.com'])->assertHeaderMissing('Access-Control-Allow-Origin');
});

// Read at each request: the configuration of the app is left as it is
// (config:cache, tenant switches, Octane).
it('leaves the cors paths of the configuration as the app wrote them', function () {
    $paths = config('cors.paths');

    $this->getJson('/acme/api/ping', ['Origin' => 'https://spa.example.com'])->assertHeader('Access-Control-Allow-Origin', '*');
    Tenant::identify('acme');
    Tenant::forget();

    expect(config('cors.paths'))->toBe($paths)->not->toContain('*/api/*');
});

it('mentions cors in the note of tenant:upgrade-check on the api', function () {
    Artisan::call('tenant:upgrade-check');

    expect(Artisan::output())->toContain('cors.paths');
});
