<?php

use Bit16\EasyMultitenancy\Tests\BroadcastingTestCase;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
});

it('lets Echo keep the channel names of the app without tenants, on the connection of the app only', function () {
    $scripts = BroadcastingTestCase::scriptsOf($this->get('/acme/page')->assertOk()->getContent());

    expect($this->runEchoScript($scripts, 'http://localhost/acme/dashboard'))->toBe([
        'app' => [
            'private-tenant@acme.orders.1',
            'presence-tenant@acme.room.1',
            'tenant@acme.stats',
            'private-encrypted-tenant@acme.secret.1',
            // Already with the tenant of the page: the channel subscribed to
            // first, not again.
            // Never another tenant: its authorization fails.
            'private-tenant@acme.tenant@globex.orders.1',
            'tenant@acme.stats',
            'private-tenant@acme.orders.1',
            'pusher:ping',
            'not json',
        ],
        'vite' => ['stats'],
        'other' => ['stats'],
        'received' => [
            // Subscribed to under both names.
            ['app listener', 'private-orders.1'],
            ['app listener', 'private-tenant@acme.orders.1'],
            ['app onmessage', 'private-orders.1'],
            ['app onmessage', 'private-tenant@acme.orders.1'],
            ['app listener', 'presence-room.1'],
            ['app onmessage', 'presence-room.1'],
            // Unsubscribed from.
            ['app listener', 'tenant@acme.stats'],
            ['app onmessage', 'tenant@acme.stats'],
            ['app listener', 'tenant@globex.stats'],
            ['app onmessage', 'tenant@globex.stats'],
            ['app listener', null],
            ['app onmessage', null],
            ['vite', 'tenant@acme.stats'],
        ],
        'requests' => [
            'POST http://localhost/acme/broadcasting/auth socket_id=1.2&channel_name=private-tenant%40acme.orders.1',
            'POST http://localhost/acme/broadcasting/auth socket_id=1.2&channel_name=presence-tenant%40acme.room.1',
            'POST http://localhost/acme/broadcasting/user-auth socket_id=1.2',
            // The authorization endpoint of the API, a tenant route.
            'POST http://localhost/acme/api/broadcasting/auth socket_id=1.2&channel_name=private-tenant%40acme.orders.1',
            // An authorization endpoint outside tenants.
            'POST /central/broadcasting/auth socket_id=1.2&channel_name=private-orders.1',
            'POST https://example.com/broadcasting/auth socket_id=1.2&channel_name=private-orders.1',
            'POST /orders channel_name=private-orders.1',
            'POST http://localhost/acme/broadcasting/auth socket_id=1.2&channel_name=presence-tenant%40acme.room.1',
            'POST /orders channel_name=private-orders.1',
            // An authEndpoint already pointing at the tenant of the page.
            'POST http://localhost/acme/broadcasting/auth socket_id=1.2&channel_name=private-tenant%40acme.orders.1',
            'POST /globex/broadcasting/auth socket_id=1.2&channel_name=private-orders.1',
            // A JSON body (a custom authorizer posting with axios).
            'POST http://localhost/acme/broadcasting/auth {"socket_id":"1.2","channel_name":"private-tenant@acme.orders.1"}',
        ],
        'native' => true,
    ]);
})->skip(fn () => ! BroadcastingTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the script.');

it('renames once when the script runs again, for the tenant of the last page', function () {
    $acme = BroadcastingTestCase::scriptsOf($this->get('/acme/page')->getContent());
    $globex = BroadcastingTestCase::scriptsOf($this->get('/globex/page')->getContent());

    $result = $this->runEchoScript([...$acme, ...$acme, ...$globex], 'http://localhost/globex/dashboard');

    expect($result['app'][0])->toBe('private-tenant@globex.orders.1')
        ->and($result['requests'][0])->toBe('POST http://localhost/globex/broadcasting/auth socket_id=1.2&channel_name=private-tenant%40globex.orders.1');
})->skip(fn () => ! BroadcastingTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the script.');

it('adds the script to tenant pages of apps broadcasting with Pusher or Reverb only', function () {
    $this->get('/acme/page')->assertSee('"tenant@",["/broadcasting/auth","/broadcasting/user-auth","/api/broadcasting/auth"]);</script>', false)->assertSee('"pusher-key"', false);
    $this->get('/page')->assertDontSee('<script', false);
    $this->get('/acme/channel-name')->assertDontSee('data-easy-multitenancy="echo-channels"', false);

    config()->set('broadcasting.connections.reverb', ['driver' => 'reverb', 'key' => 'reverb-key']);
    config()->set('broadcasting.default', 'reverb');
    $this->get('/acme/page')->assertSee('"reverb-key"', false);

    config()->set('broadcasting.default', 'log');
    $this->get('/acme/page')->assertDontSee('data-easy-multitenancy="echo-channels"', false);

    config()->set('broadcasting.default', 'reverb');
    config()->set('easy-multitenancy.broadcasting.echo_script', false);
    $this->get('/acme/page')->assertDontSee('data-easy-multitenancy="echo-channels"', false);

});

// Neon P1-5: the option sharing the channels of every tenant is gone (it
// opened the private channels of a tenant to the users of the others).
it('keeps the channels of each tenant and their script with the removed option turned off', function () {
    config()->set('easy-multitenancy.broadcasting.tenant_channels', false);
    app()->forgetInstance(Illuminate\Broadcasting\BroadcastManager::class);
    app()->forgetInstance(Illuminate\Contracts\Broadcasting\Factory::class);

    expect(app(Illuminate\Broadcasting\BroadcastManager::class))->toBeInstanceOf(Bit16\EasyMultitenancy\Broadcasting\TenantBroadcastManager::class);

    $this->get('/acme/page')->assertSee('data-easy-multitenancy="echo-channels"', false);
});

it('carries the CSP nonce of the app', function () {
    Vite::useCspNonce('nonce-123');

    $this->get('/acme/page')->assertSee('<script nonce="nonce-123" data-easy-multitenancy="echo-channels">', false);
});

it('adds the script to a page whose layout has the meta tag of the tenant', function () {
    $html = $this->get('/acme/page-with-meta')->assertOk()->getContent();

    expect(substr_count($html, 'data-easy-multitenancy="echo-channels"'))->toBe(1);
});

it('adds the script once to a page decorated twice', function () {
    $page = app(Bit16\EasyMultitenancy\Frontend\TenantPage::class);
    $request = Illuminate\Http\Request::create('/acme/page');
    $response = response('<!DOCTYPE html><html><head><title>Page</title></head><body>Page</body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);

    $html = $page->decorate($request, $page->decorate($request, $response, 'acme'), 'acme')->getContent();

    expect(substr_count($html, 'data-easy-multitenancy="echo-channels"'))->toBe(1);
});
