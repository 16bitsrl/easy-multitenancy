<?php

use Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Artisan;

/*
 * The API is served at /{tenant}/api/...: the paths of config/cors.php
 * (Laravel's default: "api/*", "sanctum/csrf-cookie"), compared with the
 * path of the request, also match under the segment of a tenant.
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

// Set once while booting, outside tenants: the configuration put back
// between tenants (context.restored_config) does not touch it, and booting
// again with the configuration cached (config:cache) adds nothing.
it('keeps the cors paths of tenants once, through tenant switches and a cached configuration', function () {
    $this->createTenant('globex');
    $paths = config('cors.paths');

    expect(array_count_values($paths)['*/api/*'] ?? 0)->toBe(1);

    foreach ([['mail'], ['mail', 'cors']] as $restored) {
        config()->set('easy-multitenancy.context.restored_config', $restored);

        $this->getJson('/acme/api/ping', ['Origin' => 'https://spa.example.com'])->assertHeader('Access-Control-Allow-Origin', '*');
        Tenant::identify('acme');
        Tenant::identify('globex');
        Tenant::forget();
        $this->getJson('/globex/api/ping', ['Origin' => 'https://spa.example.com'])->assertHeader('Access-Control-Allow-Origin', '*');

        expect(config('cors.paths'))->toBe($paths);
    }

    (fn () => $this->registerTenantCorsPaths())->call(app()->getProvider(EasyMultitenancyServiceProvider::class));

    expect(config('cors.paths'))->toBe($paths);
});

it('mentions cors in the note of tenant:upgrade-check on the api', function () {
    Artisan::call('tenant:upgrade-check');

    expect(Artisan::output())->toContain('cors.paths');
});
