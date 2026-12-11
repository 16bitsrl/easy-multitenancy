<?php

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Tests\BroadcastingTestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Broadcast;

/*
 * A tenant authorizes and broadcasts on its own channels only. Two tenants
 * with names of the same length: a check cutting the name at the length of
 * the tenant prefix, instead of comparing the tenant, would let one reach
 * the channels of the other.
 */

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('acne');
});

function authorizeChannelOfSameLength($test, string $path, string $channel)
{
    return $test->actingAs(BroadcastingTestCase::user(1))
        ->post($path, ['channel_name' => $channel, 'socket_id' => '1234.5678']);
}

it('refuses in a tenant the channel of another tenant whose name has the same length', function () {
    authorizeChannelOfSameLength($this, '/acme/broadcasting/auth', 'private-tenant@acme.orders.1')->assertOk();
    authorizeChannelOfSameLength($this, '/acme/broadcasting/auth', 'private-tenant@acne.orders.1')->assertForbidden();
    authorizeChannelOfSameLength($this, '/acme/broadcasting/auth', 'presence-tenant@acne.room.1')->assertForbidden();
});

it('refuses tenant channels outside tenants also when a channel of the app matches the name', function () {
    // A wildcard channel of the app: "tenant@acme.orders.1" matches it.
    Broadcast::channel('{area}.{kind}.{id}', fn (User $user) => true);

    authorizeChannelOfSameLength($this, '/central/broadcasting/auth', 'private-tenant@acme.orders.1')->assertForbidden();
});

it('never broadcasts from a tenant on the channel of another tenant', function () {
    expect(TenantBroadcaster::channelOf('acme', 'private-tenant@acne.orders.1'))->toBe('private-tenant@acme.tenant@acne.orders.1')
        ->and(TenantBroadcaster::channelOf('acme', 'tenant@acne.stats'))->toBe('tenant@acme.tenant@acne.stats');
});
