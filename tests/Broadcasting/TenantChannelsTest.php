<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\BroadcastingTestCase;
use Bit16\EasyMultitenancy\Tests\Fixtures\Broadcasting\OrderShipped;
use Illuminate\Foundation\Auth\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

use function Illuminate\Support\defer;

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
        'private-tenant@acme.orders.1',
        'presence-tenant@acme.room.1',
        'tenant@acme.stats',
        'private-tenant@globex.orders.1',
        'presence-tenant@globex.room.1',
        'tenant@globex.stats',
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

    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

    expect($this->broadcastChannels())->toBe(['private-tenant@acme.orders.1', 'private-tenant@globex.orders.2']);
});

it('broadcasts on the channels of the next tenant of a process with the configuration of the app, when what a tenant changed is put back', function () {
    // Put back when leaving a tenant: only the mail configuration by default.
    config()->set('easy-multitenancy.context.restored_config', ['mail', 'broadcasting', 'easy-multitenancy.broadcasting']);

    Tenant::identify('acme');
    config()->set('easy-multitenancy.broadcasting.channel_prefix', 'acme-own@');
    config()->set('broadcasting.default', 'log');

    Tenant::identify('globex');
    broadcast(new OrderShipped(2));
    Tenant::forget();

    expect($this->broadcastChannels())->toBe(['private-tenant@globex.orders.2', 'presence-tenant@globex.room.1', 'tenant@globex.stats'])
        ->and(config('easy-multitenancy.broadcasting.channel_prefix'))->toBe('tenant@');

    $this->get('/globex/page')->assertSee('"pusher-key","tenant@",', false);
});

it('leaves the channels of events broadcast outside tenants as they are', function () {
    Broadcast::connection()->broadcast(['private-central.orders'], 'Ping');

    expect($this->broadcastChannels())->toBe(['private-central.orders']);
});

it('authorizes the private and presence channels of the tenant, signed under their full name', function () {
    $private = authorizeChannel($this, '/acme/broadcasting/auth', 'private-tenant@acme.orders.1')->assertOk();

    expect($private->json('auth'))->toBe('pusher-key:'.hash_hmac('sha256', '1234.5678:private-tenant@acme.orders.1', BroadcastingTestCase::SECRET));

    $presence = authorizeChannel($this, '/acme/broadcasting/auth', 'presence-tenant@acme.room.1')->assertOk();

    expect(json_decode($presence->json('channel_data'), true))->toMatchArray(['user_id' => 'tenant@acme.1', 'user_info' => ['id' => 1]]);
});

it('refuses the channels of another tenant, channels without a tenant and the checks of the app', function (string $channel) {
    authorizeChannel($this, '/acme/broadcasting/auth', $channel)->assertForbidden();
})->with([
    'another tenant' => 'private-tenant@globex.orders.1',
    'no tenant' => 'private-orders.1',
    'presence of another tenant' => 'presence-tenant@globex.room.1',
    'the app refuses' => 'private-tenant@acme.orders.2',
    'public channel name' => 'tenant@acme.stats',
]);

it('authorizes channels in the tenant of the request only', function () {
    $this->post('/broadcasting/auth', ['channel_name' => 'private-tenant@acme.orders.1', 'socket_id' => '1.2'])->assertNotFound();
});

it('refuses tenant channels outside tenants, and keeps authorizing the others there', function () {
    authorizeChannel($this, '/central/broadcasting/auth', 'private-tenant@acme.orders.1')->assertForbidden();
    authorizeChannel($this, '/central/broadcasting/auth', 'private-central.orders')->assertOk();
});

it('names a channel of the current tenant for the frontend', function () {
    $this->get('/acme/channel-name')->assertSee('tenant@acme.orders.1');

    expect(Tenant::channel('orders.1'))->toBe('orders.1');

    Tenant::identify('acme');

    expect(Tenant::channel('orders.1'))->toBe('tenant@acme.orders.1')
        ->and(Tenant::channel('private-orders.1'))->toBe('private-tenant@acme.orders.1')
        ->and(Tenant::channel('tenant@acme.orders.1'))->toBe('tenant@acme.orders.1');

    config()->set('easy-multitenancy.broadcasting.channel_prefix', 'org-');

    expect(Tenant::channel('private-orders.1'))->toBe('private-org-acme.orders.1');
});

it('authorizes presence channels checked on a guard other than the default one', function () {
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
    Broadcast::channel('adminroom.{room}', fn (User $user) => ['id' => $user->getKey()], ['guards' => ['admin']]);
    auth()->guard('admin')->setUser(BroadcastingTestCase::user(7));

    $response = $this->post('/acme/broadcasting/auth', ['channel_name' => 'presence-tenant@acme.adminroom.1', 'socket_id' => '1234.5678'])
        ->assertOk();

    expect(json_decode($response->json('channel_data'), true))->toMatchArray(['user_id' => 'tenant@acme.7', 'user_info' => ['id' => 7]])
        ->and($response->json('auth'))->toBe('pusher-key:'.hash_hmac('sha256', '1234.5678:presence-tenant@acme.adminroom.1:'.$response->json('channel_data'), BroadcastingTestCase::SECRET));

    // Not the user of the default guard.
    expect(auth()->guard('web')->check())->toBeFalse();
});

it('broadcasts events sent after the response on the channels of the tenant of the request', function () {
    Route::middleware(['web', 'tenant'])->get('{tenant}/later/{order}', function (string $order) {
        app()->terminating(fn () => broadcast(new OrderShipped((int) $order)));
        dispatch(fn () => broadcast(new OrderShipped(99)))->afterResponse();
        defer(fn () => broadcast(new OrderShipped(98)));

        return 'ok';
    });

    $this->get('/acme/later/1')->assertOk();

    expect($this->broadcastChannels())->toHaveCount(9)
        ->each->toContain('tenant@acme.');
});

it('keeps apart the channels of the app named like those of a tenant', function () {
    Broadcast::channel('tenant.{tenant}.alerts', fn (User $user, string $tenant) => $tenant === Tenant::current() || $tenant === '5');
    Route::middleware(['web', 'tenant'])->get('{tenant}/alert', function () {
        Broadcast::connection()->broadcast(['private-tenant.'.Tenant::current().'.alerts'], 'Alert');

        return Tenant::channel('private-tenant.'.Tenant::current().'.alerts');
    });

    $channel = $this->get('/acme/alert')->assertOk()->getContent();

    expect($this->broadcastChannels())->toBe([$channel]);

    authorizeChannel($this, '/acme/broadcasting/auth', $channel)->assertOk();
    authorizeChannel($this, '/central/broadcasting/auth', 'private-tenant.5.alerts')->assertOk();
});

it('logs why it refuses, in a tenant, a channel named without the tenant', function () {
    Log::spy();

    authorizeChannel($this, '/acme/broadcasting/auth', 'private-orders.1')->assertForbidden();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'Tenant::channel(')
        && $context === ['tenant' => 'acme', 'channel' => 'private-orders.1', 'expected' => 'private-tenant@acme.orders.1'])->once();

    // Channels of another tenant are refused without help.
    authorizeChannel($this, '/acme/broadcasting/auth', 'private-tenant@globex.orders.1')->assertForbidden();

    Log::shouldHaveReceived('warning')->once();
});

it('logs channel authorizations sent outside tenants, where the app has none', function () {
    Log::spy();

    $this->post('/broadcasting/auth', ['channel_name' => 'private-orders.1', 'socket_id' => '1.2'])->assertNotFound();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, '/{tenant}/broadcasting/auth')
        && $context === ['channel' => 'private-orders.1'])->once();

    // Other missing pages are not logged.
    $this->post('/missing/auth')->assertNotFound();

    Log::shouldHaveReceived('warning')->once();
});

it('authorizes the channels of a tenant at the authorization endpoint of the API, in the tenant', function () {
    authorizeChannel($this, '/acme/api/broadcasting/auth', 'private-tenant@acme.orders.1')->assertOk();
    authorizeChannel($this, '/acme/api/broadcasting/auth', 'private-tenant@globex.orders.1')->assertForbidden();
});

it('logs channel authorizations sent to the authorization endpoint of the API without the tenant', function () {
    Log::spy();

    $this->post('/api/broadcasting/auth', ['channel_name' => 'private-orders.1', 'socket_id' => '1.2'])->assertNotFound();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'at /{tenant}/api/broadcasting/auth')
        && $context === ['channel' => 'private-orders.1'])->once();
});
