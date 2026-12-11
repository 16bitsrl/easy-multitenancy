<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\ApiUser;

/*
 * The API of an app made multitenant works on the data of the tenant: its
 * routes are under the tenant segment, like the pages calling them.
 */

function issueToken(string $tenant, string $email): string
{
    Tenant::identify($tenant);

    try {
        $user = ApiUser::create(['name' => $tenant, 'email' => $email, 'password' => 'secret']);

        return $user->createToken('client')->plainTextToken;
    } finally {
        Tenant::forget();
    }
}

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
});

it('serves the api routes of the app inside each tenant', function () {
    $this->getJson('/acme/api/ping')->assertOk()->assertSee('pong:acme');
    $this->getJson('/globex/api/ping')->assertOk()->assertSee('pong:globex');
    $this->getJson('/api/ping')->assertNotFound();
});

it('links the api of the tenant from its pages, as url("/") does', function () {
    $links = $this->get('/acme/api-links')->assertOk()->json();

    expect($links['root'])->toBe('http://localhost/acme')
        ->and($links['url'])->toBe('http://localhost/acme/api/user')
        ->and($links['route'])->toBe('http://localhost/acme/api/user');
});

it('authenticates sanctum tokens against the users of the tenant', function () {
    $acme = issueToken('acme', 'admin@acme.test');
    $globex = issueToken('globex', 'admin@globex.test');

    // As in any Laravel test, the token guard keeps the user it found until
    // the guards are forgotten (each request of a real server starts afresh).
    $request = function (string $token, string $uri) {
        app('auth')->forgetGuards();

        return $this->withToken($token)->getJson($uri);
    };

    $request($acme, '/acme/api/user')->assertOk()->assertSee('admin@acme.test');
    $request($globex, '/globex/api/user')->assertOk()->assertSee('admin@globex.test');

    // The token of one tenant is unknown to the other (same token id, other secret).
    $request($acme, '/globex/api/user')->assertUnauthorized();
    $request($globex, '/acme/api/user')->assertUnauthorized();
});

it('reserves the name of the api segment for tenants', function () {
    $this->artisan('tenant:create', ['name' => 'api', '--no-user' => true])
        ->expectsOutputToContain('reserved')
        ->assertExitCode(1);
});
