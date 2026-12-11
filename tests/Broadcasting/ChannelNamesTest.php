<?php

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\BroadcastingTestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Broadcast;

/*
 * Channel names at the edges: tenants with names of the same length, cache
 * channels of Pusher, an empty prefix, and the users signed in on the socket
 * (/broadcasting/user-auth), whose ids repeat from one tenant to another.
 */

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('acne');
});

function authorizeAs($test, string $path, string $channel)
{
    return $test->actingAs(BroadcastingTestCase::user(1))
        ->post($path, ['channel_name' => $channel, 'socket_id' => '1234.5678']);
}

it('refuses in a tenant the channel of another tenant whose name has the same length', function () {
    authorizeAs($this, '/acme/broadcasting/auth', 'private-tenant@acme.orders.1')->assertOk();
    authorizeAs($this, '/acme/broadcasting/auth', 'private-tenant@acne.orders.1')->assertForbidden();
    authorizeAs($this, '/acme/broadcasting/auth', 'presence-tenant@acne.room.1')->assertForbidden();
});

it('refuses tenant channels outside tenants also when a channel of the app matches the name', function () {
    // "tenant@acme.orders.1" matches this channel of the app.
    Broadcast::channel('{area}.{kind}.{id}', fn (User $user) => true);

    authorizeAs($this, '/central/broadcasting/auth', 'private-tenant@acme.orders.1')->assertForbidden();
});

it('never broadcasts from a tenant on the channel of another tenant', function () {
    expect(TenantBroadcaster::channelOf('acme', 'private-tenant@acne.orders.1'))->toBe('private-tenant@acme.tenant@acne.orders.1')
        ->and(TenantBroadcaster::channelOf('acme', 'tenant@acne.stats'))->toBe('tenant@acme.tenant@acne.stats');
});

it('keeps the type of the cache channels of Pusher before the tenant', function () {
    Broadcast::channel('cache-stats', fn (User $user) => true);

    expect(TenantBroadcaster::channelOf('acme', 'private-cache-stats'))->toBe('private-cache-tenant@acme.stats')
        ->and(TenantBroadcaster::channelOf('acme', 'cache-news'))->toBe('cache-tenant@acme.news')
        ->and(TenantBroadcaster::channelOf('acme', 'presence-cache-room.1'))->toBe('presence-cache-tenant@acme.room.1')
        ->and(TenantBroadcaster::channelOf('acme', 'private-encrypted-cache-secret'))->toBe('private-encrypted-cache-tenant@acme.secret');

    // Checked by routes/channels.php under the name Laravel gives it.
    authorizeAs($this, '/acme/broadcasting/auth', 'private-cache-tenant@acme.stats')->assertOk();
    authorizeAs($this, '/acme/broadcasting/auth', 'private-cache-tenant@acne.stats')->assertForbidden();
});

it('keeps the default prefix when the prefix is set empty', function () {
    config()->set('easy-multitenancy.broadcasting.channel_prefix', '');

    expect(TenantBroadcaster::channelOf('acme', 'private-orders.1'))->toBe('private-tenant@acme.orders.1');

    authorizeAs($this, '/central/broadcasting/auth', 'private-central.orders')->assertOk();
    authorizeAs($this, '/acme/broadcasting/auth', 'private-tenant@acme.orders.1')->assertOk();
});

it('signs in the users of each tenant on the socket under ids of their tenant', function () {
    Broadcast::resolveAuthenticatedUserUsing(fn ($request) => [
        'id' => (string) $request->user()->getKey(),
        'user_info' => ['name' => 'User '.$request->user()->getKey()],
        'watchlist' => ['2'],
    ]);

    $signIn = fn (string $tenant) => $this->actingAs(BroadcastingTestCase::user(1))
        ->post("/{$tenant}/broadcasting/user-auth", ['socket_id' => '1234.5678'])
        ->assertOk()
        ->json();

    $acme = $signIn('acme');
    $acne = $signIn('acne');

    expect(json_decode($acme['user_data'], true))->toBe(['id' => 'tenant@acme.1', 'user_info' => ['name' => 'User 1'], 'watchlist' => ['tenant@acme.2']])
        ->and(json_decode($acne['user_data'], true)['id'])->toBe('tenant@acne.1')
        ->and($acme['auth'])->not->toBe($acne['auth']);

    // Outside tenants, as the app gives them.
    expect(Tenant::current())->toBeNull();
});

// R7-18: Pusher takes the member of a presence channel from the user signed
// in on the connection, and expects the user_id of the channel
// authorization to be the same: the members of a presence channel of a
// tenant get the ids of their tenant too. user_info is the app's.
it('gives the members of the presence channels of a tenant the ids of the sign-in on the socket', function () {
    Broadcast::resolveAuthenticatedUserUsing(fn ($request) => ['id' => (string) $request->user()->getKey()]);

    $signIn = $this->actingAs(BroadcastingTestCase::user(1))
        ->post('/acme/broadcasting/user-auth', ['socket_id' => '1234.5678'])->assertOk()->json();

    $presence = $this->actingAs(BroadcastingTestCase::user(1))
        ->post('/acme/broadcasting/auth', ['channel_name' => 'presence-tenant@acme.room.1', 'socket_id' => '1234.5678'])->assertOk()->json();

    expect(json_decode($presence['channel_data'], true))->toMatchArray(['user_id' => 'tenant@acme.1', 'user_info' => ['id' => 1]])
        ->and(json_decode($signIn['user_data'], true)['id'])->toBe('tenant@acme.1');

    // Outside tenants, as the app gives them.
    Broadcast::channel('central.room', fn ($user) => ['id' => $user->getKey()]);

    $central = $this->actingAs(BroadcastingTestCase::user(1))
        ->post('/central/broadcasting/auth', ['channel_name' => 'presence-central.room', 'socket_id' => '1234.5678'])->assertOk();

    expect((string) json_decode($central->json('channel_data'), true)['user_id'])->toBe('1');
});
