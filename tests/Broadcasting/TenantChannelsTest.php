<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\BroadcastingTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
});

function authorizeChannel($test, string $path, string $channel)
{
    return $test->actingAs(BroadcastingTestCase::user(1))
        ->post($path, ['channel_name' => $channel, 'socket_id' => '1234.5678']);
}

it('broadcasts the events of a tenant on channels of that tenant', function () {
    $this->get('/acme/ship/1')->assertOk();
    $this->get('/globex/ship/1')->assertOk();

    expect($this->broadcastChannels())->toBe([
        'private-tenant.acme.orders.1',
        'presence-tenant.acme.room.1',
        'tenant.acme.stats',
        'private-tenant.globex.orders.1',
        'presence-tenant.globex.room.1',
        'tenant.globex.stats',
    ]);
});

it('broadcasts queued events on the channels of their tenant, from a worker', function () {
    Schema::connection('testing')->create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.connection', null);

    $this->get('/acme/queue/1')->assertOk();
    $this->get('/globex/queue/2')->assertOk();

    expect($this->broadcastChannels())->toBe([]);

    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0]);

    expect($this->broadcastChannels())->toBe(['private-tenant.acme.orders.1', 'private-tenant.globex.orders.2']);
});

it('leaves the channels of events broadcast outside tenants as they are', function () {
    Broadcast::connection()->broadcast(['private-central.orders'], 'Ping');

    expect($this->broadcastChannels())->toBe(['private-central.orders']);
});

it('authorizes the private and presence channels of the tenant, signed under their full name', function () {
    $private = authorizeChannel($this, '/acme/broadcasting/auth', 'private-tenant.acme.orders.1')->assertOk();

    expect($private->json('auth'))->toBe('pusher-key:'.hash_hmac('sha256', '1234.5678:private-tenant.acme.orders.1', BroadcastingTestCase::SECRET));

    $presence = authorizeChannel($this, '/acme/broadcasting/auth', 'presence-tenant.acme.room.1')->assertOk();

    expect(json_decode($presence->json('channel_data'), true))->toMatchArray(['user_id' => 1, 'user_info' => ['id' => 1]]);
});

it('refuses the channels of another tenant, channels without a tenant and the checks of the app', function (string $channel) {
    authorizeChannel($this, '/acme/broadcasting/auth', $channel)->assertForbidden();
})->with([
    'another tenant' => 'private-tenant.globex.orders.1',
    'no tenant' => 'private-orders.1',
    'presence of another tenant' => 'presence-tenant.globex.room.1',
    'the app refuses' => 'private-tenant.acme.orders.2',
    'public channel name' => 'tenant.acme.stats',
]);

it('authorizes channels in the tenant of the request only', function () {
    $this->post('/broadcasting/auth', ['channel_name' => 'private-tenant.acme.orders.1', 'socket_id' => '1.2'])->assertNotFound();
});

it('refuses tenant channels outside tenants, and keeps authorizing the others there', function () {
    authorizeChannel($this, '/api/broadcasting/auth', 'private-tenant.acme.orders.1')->assertForbidden();
    authorizeChannel($this, '/api/broadcasting/auth', 'private-central.orders')->assertOk();
});

it('names a channel of the current tenant for the frontend', function () {
    $this->get('/acme/channel-name')->assertSee('tenant.acme.orders.1');

    expect(Tenant::channel('orders.1'))->toBe('orders.1');

    Tenant::identify('acme');

    expect(Tenant::channel('orders.1'))->toBe('tenant.acme.orders.1')
        ->and(Tenant::channel('private-orders.1'))->toBe('private-tenant.acme.orders.1')
        ->and(Tenant::channel('tenant.acme.orders.1'))->toBe('tenant.acme.orders.1');
});
