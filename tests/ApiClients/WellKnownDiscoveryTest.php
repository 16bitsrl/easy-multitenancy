<?php

use Bit16\EasyMultitenancy\Facades\Tenant;

/*
 * The OAuth discovery of an MCP server (RFC 9728, RFC 8414) at the root of
 * the site, as laravel/mcp and Passport serve it. A client of acme's MCP
 * server (/acme/mcp) reads /.well-known/oauth-protected-resource/acme/mcp,
 * then the authorization server it names (http://localhost/acme) at
 * /.well-known/oauth-authorization-server/acme: both are acme's.
 */

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
    Tenant::forget();
});

it('describes the resource of a tenant with its authorization server', function () {
    $this->get('/.well-known/oauth-protected-resource/acme/mcp')
        ->assertOk()
        ->assertExactJson([
            'resource' => 'http://localhost/acme/mcp',
            'authorization_servers' => ['http://localhost/acme'],
        ]);

    expect(Tenant::current())->toBeNull();
});

it('describes the authorization server of a tenant with its endpoints', function (string $tenant) {
    $this->get("/.well-known/oauth-authorization-server/{$tenant}")
        ->assertOk()
        ->assertExactJson([
            'issuer' => "http://localhost/{$tenant}",
            'authorization_endpoint' => "http://localhost/{$tenant}/oauth/authorize",
            'token_endpoint' => "http://localhost/{$tenant}/oauth/token",
        ]);

    $this->post("/{$tenant}/oauth/token")->assertOk()->assertSee("token:{$tenant}");
})->with(['acme', 'globex']);

it('answers 404 where no tenant is given, instead of failing', function (string $path) {
    $this->get($path)->assertNotFound();
})->with([
    'the root form' => '/.well-known/oauth-authorization-server',
    'a tenant that does not exist' => '/.well-known/oauth-authorization-server/initech',
]);
