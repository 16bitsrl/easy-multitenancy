<?php

use Bit16\EasyMultitenancy\Tests\BroadcastingTestCase;

/*
 * The script of tenant pages with the real pusher-js (its worker build)
 * against a fake Pusher server: what reaches the server, and what each
 * channel of pusher-js gets back. Set EASY_MULTITENANCY_TEST_PUSHER_JS to
 * node_modules/pusher-js/dist/worker/pusher.worker.js to run them.
 */

/**
 * @param  array<int, array<string, mixed>>  $steps
 * @return array{server: array<int, string>, channels: array<string, array{subscribed: bool, events: array<int, string>}>, requests: array<int, string>}
 */
function runPusherJs(array $steps, string $href = 'http://localhost/acme/dashboard', string $base = ''): array
{
    $process = proc_open(['node', __DIR__.'/run-pusher-js.mjs'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fwrite($pipes[0], (string) json_encode([
        'shim' => dirname(__DIR__, 2).'/resources/js/echo-channels.js',
        'pusher' => getenv('EASY_MULTITENANCY_TEST_PUSHER_JS'),
        'key' => 'pusher-key',
        'base' => $base,
        'page' => ['href' => $href, 'tenant' => 'acme'],
        'steps' => $steps,
    ]));
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    proc_close($process);

    return json_decode((string) $output, true) ?? throw new RuntimeException('Node failed: '.$errors.$output);
}

beforeEach(function () {
    $pusher = getenv('EASY_MULTITENANCY_TEST_PUSHER_JS');

    if (! is_string($pusher) || ! is_file($pusher) || ! BroadcastingTestCase::nodeIsAvailableForTests()) {
        $this->markTestSkipped('Set EASY_MULTITENANCY_TEST_PUSHER_JS to pusher-js/dist/worker/pusher.worker.js (Node 23+).');
    }
});

it('delivers the events of the channels named by the app and of those named with Tenant::channel()', function () {
    $result = runPusherJs([
        ['subscribe' => 'private-orders.2'],
        ['subscribe' => 'private-tenant@acme.orders.1'],
        ['subscribe' => 'orders.3'],
        ['broadcast' => 'private-tenant@acme.orders.2'],
        ['broadcast' => 'private-tenant@acme.orders.1'],
        ['broadcast' => 'tenant@acme.orders.3'],
    ]);

    expect($result['server'])->toBe(['subscribe private-tenant@acme.orders.2', 'subscribe private-tenant@acme.orders.1', 'subscribe tenant@acme.orders.3'])
        ->and($result['channels'])->toBe([
            'private-orders.2' => ['subscribed' => true, 'events' => ['private-tenant@acme.orders.2']],
            'private-tenant@acme.orders.1' => ['subscribed' => true, 'events' => ['private-tenant@acme.orders.1']],
            'orders.3' => ['subscribed' => true, 'events' => ['tenant@acme.orders.3']],
        ]);
});

it('delivers to both names a channel the page subscribed to with and without the tenant', function () {
    $result = runPusherJs([
        ['subscribe' => 'private-orders.1'],
        ['subscribe' => 'private-tenant@acme.orders.1'],
        ['broadcast' => 'private-tenant@acme.orders.1'],
        ['unsubscribe' => 'private-orders.1'],
        ['broadcast' => 'private-tenant@acme.orders.1'],
        ['unsubscribe' => 'private-tenant@acme.orders.1'],
    ]);

    // Subscribed to once (Pusher refuses a second subscription), both names
    // told so; left on the socket with the last of its names: leaving one of
    // them would stop the events of the other one (real Reverb).
    expect($result['server'])->toBe(['subscribe private-tenant@acme.orders.1', 'unsubscribe private-tenant@acme.orders.1'])
        ->and($result['channels']['private-orders.1']['subscribed'])->toBeTrue()
        ->and($result['channels']['private-tenant@acme.orders.1']['subscribed'])->toBeTrue()
        ->and($result['channels']['private-orders.1']['events'])->toBe(['private-tenant@acme.orders.1'])
        ->and($result['channels']['private-tenant@acme.orders.1']['events'])->toBe(['private-tenant@acme.orders.1', 'private-tenant@acme.orders.1']);
});

it('keeps the type of the cache channels of Pusher before the tenant', function () {
    $result = runPusherJs([
        ['subscribe' => 'private-cache-stats'],
        ['subscribe' => 'cache-news'],
        ['subscribe' => 'presence-cache-room.1'],
        ['broadcast' => 'private-cache-tenant@acme.stats'],
    ]);

    expect($result['server'])->toBe(['subscribe private-cache-tenant@acme.stats', 'subscribe cache-tenant@acme.news', 'subscribe presence-cache-tenant@acme.room.1'])
        ->and($result['channels']['private-cache-stats'])->toBe(['subscribed' => true, 'events' => ['private-cache-tenant@acme.stats']]);
});

it('leaves the channels of the tenant left under their name, on a page of another tenant reached without reloading', function () {
    $result = runPusherJs([
        ['subscribe' => 'private-orders.1'],
        ['navigate' => 'http://localhost/globex/dashboard', 'tenant' => 'globex'],
        ['unsubscribe' => 'private-orders.1'],
        ['subscribe' => 'private-orders.1'],
        ['broadcast' => 'private-tenant@acme.orders.1'],
        ['broadcast' => 'private-tenant@globex.orders.1'],
    ]);

    expect($result['server'])->toBe(['subscribe private-tenant@acme.orders.1', 'unsubscribe private-tenant@acme.orders.1', 'subscribe private-tenant@globex.orders.1'])
        ->and($result['channels']['private-orders.1']['events'])->toBe(['private-tenant@globex.orders.1']);
});

it('renames nothing on a page outside tenants reached without reloading', function () {
    $result = runPusherJs([
        ['navigate' => 'http://localhost/pricing'],
        ['subscribe' => 'news'],
        ['broadcast' => 'news'],
        ['xhr' => '/broadcasting/auth', 'body' => 'socket_id=1.2&channel_name=private-orders.1'],
    ]);

    expect($result['server'])->toBe(['subscribe news'])
        ->and($result['channels']['news'])->toBe(['subscribed' => true, 'events' => ['news']])
        ->and($result['requests'])->toBe(['POST /broadcasting/auth socket_id=1.2&channel_name=private-orders.1']);
});

it('sends the authorizations to the tenant in an app served from a folder, and those of fetch() with a Request', function () {
    $result = runPusherJs([
        // Echo's default endpoint, at the root of the site.
        ['xhr' => '/broadcasting/auth', 'body' => 'socket_id=1.2&channel_name=private-orders.1'],
        ['xhr' => '/myapp/broadcasting/auth', 'body' => 'socket_id=1.2&channel_name=private-orders.1'],
        ['xhr' => '/other/broadcasting/auth', 'body' => 'socket_id=1.2&channel_name=private-orders.1'],
        ['fetch' => '/myapp/broadcasting/auth', 'body' => 'socket_id=1.2&channel_name=private-orders.1', 'request' => true],
        ['fetch' => '/myapp/broadcasting/auth', 'body' => 'socket_id=1.2&channel_name=private-orders.1', 'request' => true, 'inRequest' => true],
    ], 'http://localhost/myapp/acme/dashboard', '/myapp');

    expect($result['requests'])->toBe([
        'POST http://localhost/myapp/acme/broadcasting/auth socket_id=1.2&channel_name=private-tenant%40acme.orders.1',
        'POST http://localhost/myapp/acme/broadcasting/auth socket_id=1.2&channel_name=private-tenant%40acme.orders.1',
        'POST /other/broadcasting/auth socket_id=1.2&channel_name=private-orders.1',
        'POST http://localhost/myapp/acme/broadcasting/auth socket_id=1.2&channel_name=private-tenant%40acme.orders.1',
        'POST http://localhost/myapp/acme/broadcasting/auth socket_id=1.2&channel_name=private-tenant%40acme.orders.1',
    ]);
});
