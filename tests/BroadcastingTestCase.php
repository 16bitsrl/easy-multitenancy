<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Broadcasting\OrderQueued;
use Bit16\EasyMultitenancy\Tests\Fixtures\Broadcasting\OrderShipped;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Broadcasting\BroadcastServiceProvider;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Broadcast;

/**
 * An app broadcasting with the Pusher driver (as Reverb does), whose HTTP
 * calls to the Pusher API are recorded instead of sent.
 */
class BroadcastingTestCase extends TestCase
{
    public const SECRET = 'pusher-secret';

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    public array $pusherCalls = [];

    protected function getPackageProviders($app)
    {
        return [
            ...parent::getPackageProviders($app),
            BroadcastServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $stack = HandlerStack::create(new MockHandler(array_fill(0, 20, new Response(200, [], '{}'))));
        $stack->push(Middleware::history($this->pusherCalls));

        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher', [
            'driver' => 'pusher',
            'key' => 'pusher-key',
            'secret' => self::SECRET,
            'app_id' => '1',
            'options' => ['host' => 'pusher.test', 'port' => 443, 'scheme' => 'https'],
            'client_options' => ['handler' => $stack],
        ]);
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        Broadcast::routes();
        // An authorization endpoint outside tenants.
        Tenant::centralRoutes(fn () => Broadcast::routes(['prefix' => 'api', 'middleware' => ['web']]));

        Broadcast::channel('orders.{order}', fn (User $user, int $order) => $user->getKey() === $order);
        Broadcast::channel('room.{room}', fn (User $user) => ['id' => $user->getKey()]);

        $router->middleware('web')->get('queue/{order}', function (string $order) {
            broadcast(new OrderQueued((int) $order));

            return 'queued';
        });

        $router->middleware('web')->get('ship/{order}', function (string $order) {
            broadcast(new OrderShipped((int) $order));

            return 'shipped';
        });

        Broadcast::channel('central.orders', fn () => true);

        $router->middleware('web')->get('channel-name', fn () => \Bit16\EasyMultitenancy\Facades\Tenant::channel('orders.1'));
    }

    /**
     * The channels of the events sent to Pusher.
     *
     * @return array<int, string>
     */
    public function broadcastChannels(): array
    {
        $channels = [];

        foreach ($this->pusherCalls as $call) {
            $body = json_decode((string) $call['request']->getBody(), true);
            // One channel is sent alone, several in a list.
            $channels = [...$channels, ...($body['channels'] ?? [$body['channel']])];
        }

        return $channels;
    }

    public static function user(int $id): User
    {
        return (new User())->forceFill(['id' => $id]);
    }
}
