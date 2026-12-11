<?php

namespace Bit16\EasyMultitenancy\Broadcasting;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Closure;
use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Contracts\Broadcasting\Broadcaster as BroadcasterContract;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Keeps each tenant on its own channels, around any broadcaster (Pusher,
 * Reverb, Ably, Redis).
 *
 * - Events broadcast in a tenant go to the channels of that tenant:
 *   "private-orders.1" becomes "private-tenant@acme.orders.1".
 * - In a tenant, only the channels of that tenant are authorized (403 for
 *   others, and for channels without a tenant), with the checks of
 *   routes/channels.php run on the name without the tenant, in the tenant.
 * - Outside tenants, channels of a tenant are refused.
 *
 * Public channels are prefixed too, but stay public: anyone knowing the name
 * can listen to them.
 */
class TenantBroadcaster extends Broadcaster
{
    /**
     * Channel types, as the drivers write them before the name. Pusher's
     * cache channels keep their type before the tenant.
     */
    protected const TYPES = ['private-encrypted-cache-', 'private-cache-', 'presence-cache-', 'cache-', 'private-encrypted-', 'private-', 'presence-', 'private:', 'presence:'];

    /**
     * The authorization paths of each route collection.
     *
     * @var \WeakMap<\Illuminate\Routing\RouteCollectionInterface, array<int, string>>|null
     */
    protected static ?\WeakMap $authorizationPaths = null;

    public function __construct(
        protected BroadcasterContract $inner,
    ) {
    }

    /**
     * Log the channel authorizations sent outside tenants (Echo's default
     * endpoint, /broadcasting/auth) when the app authorizes channels in
     * tenants only: from a tenant page, Echo needs the endpoint of the tenant.
     */
    public static function explainMisdirectedAuthorizations(ExceptionHandler $handler): void
    {
        if (! method_exists($handler, 'renderable')) {
            return;
        }

        $handler->renderable(function (NotFoundHttpException $e, Request $request) {
            if ($request->isMethod('POST')
                && in_array('/'.$request->path(), self::authorizationPaths(), true)) {
                Log::warning('easy-multitenancy: a channel authorization was sent to /'.$request->path().', outside tenants, where the app authorizes no channel: channels are authorized in their tenant, at /{tenant}/'.$request->path().'. On tenant pages the script of the package sends the authorizations of Echo there (Pusher or Reverb connections); otherwise set the authEndpoint of Echo to the one of the tenant.', [
                    'channel' => $request->input('channel_name'),
                ]);
            }

            return null;
        });
    }

    /**
     * Where Echo posts channel authorizations from a tenant page, without the
     * tenant: Echo's own endpoints, and those the app authorizes channels at
     * in tenants ("/api/broadcasting/auth", for an app registering them with
     * the API, which is a tenant route).
     *
     * @return array<int, string>
     */
    public static function authorizationPaths(): array
    {
        $routes = app('router')->getRoutes();
        self::$authorizationPaths ??= new \WeakMap();

        if (isset(self::$authorizationPaths[$routes])) {
            return self::$authorizationPaths[$routes];
        }

        $paths = ['/broadcasting/auth', '/broadcasting/user-auth'];

        foreach ($routes->getRoutes() as $route) {
            $parameter = TenantParameter::of($route);
            $uri = ltrim($route->uri(), '/');
            $start = '{'.$parameter.'}/';

            if ($parameter !== null
                && str_starts_with(ltrim($route->getActionName(), '\\'), BroadcastController::class.'@')
                && str_starts_with($uri, $start)
                && ! str_contains($rest = substr($uri, strlen($start)), '{')) {
                $paths[] = '/'.$rest;
            }
        }

        return self::$authorizationPaths[$routes] = array_values(array_unique($paths));
    }

    public function inner(): BroadcasterContract
    {
        return $this->inner;
    }

    /**
     * The name of a channel of the given tenant: "tenant@acme.orders.1", or
     * "private-tenant@acme.orders.1" for "private-orders.1".
     */
    public static function channelOf(string $tenant, string $channel): string
    {
        [$type, $name] = self::split($channel);
        $prefix = self::prefix($tenant);

        return str_starts_with($name, $prefix) ? $channel : $type.$prefix.$name;
    }

    public function auth($request)
    {
        $channel = $request->channel_name;
        $tenant = Tenant::current();

        if (! is_string($channel) || $channel === '') {
            throw new AccessDeniedHttpException();
        }

        [$type, $name] = self::split($channel);

        if ($tenant === null) {
            if (str_starts_with($name, self::prefix(''))) {
                throw new AccessDeniedHttpException();
            }

            return $this->inner->auth($request);
        }

        if (! str_starts_with($name, self::prefix($tenant))) {
            if (! str_starts_with($name, self::prefix(''))) {
                // Most likely a frontend written for the app without tenants:
                // the failure is otherwise silent for public channels.
                Log::warning('easy-multitenancy: a channel named without the tenant was refused in a tenant. Events of a tenant are broadcast on its own channels: subscribe to the name given by Tenant::channel(), or let the script the package adds to tenant pages rename the channels of Echo (Pusher or Reverb connections).', [
                    'tenant' => $tenant,
                    'channel' => $channel,
                    'expected' => self::channelOf($tenant, $channel),
                ]);
            }

            throw new AccessDeniedHttpException();
        }

        // The name routes/channels.php knows: Laravel keeps "cache-" in it.
        $name = (str_ends_with($type, 'cache-') ? 'cache-' : '').substr($name, strlen(self::prefix($tenant)));

        if ($type === '' || $type === 'cache-') {
            return $this->verifyUserCanAccessChannel($request, $name);
        }

        // The user of the guards of the channel, which the driver looks up
        // again under the full name, unknown to it, for presence channels.
        if (! $user = $this->retrieveUser($request, $name)) {
            throw new AccessDeniedHttpException();
        }

        $resolver = $request->getUserResolver();
        $request->setUserResolver(fn () => $user);

        try {
            // The driver signs the full name, the one the client subscribes to.
            return $this->verifyUserCanAccessChannel($request, $name);
        } finally {
            $request->setUserResolver($resolver);
        }
    }

    /**
     * The member of a presence channel of a tenant gets the id of its tenant
     * ("tenant@acme.1"), the one it is signed in with on the socket: the ids
     * of users repeat from one tenant database to another, and Pusher
     * expects the two ids to be the same. Its user_info stays the app's.
     */
    public function validAuthenticationResponse($request, $result)
    {
        $tenant = Tenant::current();
        $user = $tenant !== null && str_starts_with((string) $request->channel_name, 'presence-') ? $request->user() : null;

        if (! is_object($user)) {
            return $this->inner->validAuthenticationResponse($request, $result);
        }

        $member = new TenantMember($user, self::prefix($tenant));
        $resolver = $request->getUserResolver();
        $request->setUserResolver(fn () => $member);

        try {
            return $this->inner->validAuthenticationResponse($request, $result);
        } finally {
            $request->setUserResolver($resolver);
        }
    }

    /**
     * @param  array<int, mixed>  $channels
     * @param  string  $event
     * @param  array<string, mixed>  $payload
     */
    public function broadcast(array $channels, $event, array $payload = [])
    {
        if (($tenant = Tenant::current()) !== null) {
            $channels = array_map(fn ($channel) => self::channelOf($tenant, (string) $channel), $channels);
        }

        $this->inner->broadcast($channels, $event, $payload);
    }

    /**
     * @param  \Illuminate\Contracts\Broadcasting\HasBroadcastChannel|string  $channel
     * @param  callable|string  $callback
     * @param  array<string, mixed>  $options
     */
    public function channel($channel, $callback, $options = [])
    {
        parent::channel($channel, $callback, $options);

        // Outside tenants the driver authorizes the channels itself.
        if ($this->inner instanceof Broadcaster) {
            $this->inner->channel($channel, $callback, $options);
        }

        return $this;
    }

    /**
     * @param  \Illuminate\Http\Request  $request
     * @return array<string, mixed>|null
     */
    public function resolveAuthenticatedUser($request)
    {
        return $this->inner instanceof Broadcaster
            ? $this->inner->resolveAuthenticatedUser($request)
            : parent::resolveAuthenticatedUser($request);
    }

    /**
     * The users signed in on the socket (/broadcasting/user-auth) get the
     * ids of their tenant: the ids of users repeat from one tenant database
     * to another. sendToUser() and terminateUserConnections() of the Pusher
     * SDK take them as Tenant::channel() gives them ("tenant@acme.1").
     */
    public function resolveAuthenticatedUserUsing(Closure $callback)
    {
        $callback = function ($request) use ($callback) {
            $user = $callback($request);

            if (($tenant = Tenant::current()) === null || ! is_array($user)) {
                return $user;
            }

            if (isset($user['id']) && is_scalar($user['id'])) {
                $user['id'] = self::prefix($tenant).$user['id'];
            }

            if (isset($user['watchlist']) && is_array($user['watchlist'])) {
                $user['watchlist'] = array_map(fn ($id) => is_scalar($id) ? self::prefix($tenant).$id : $id, $user['watchlist']);
            }

            return $user;
        };

        parent::resolveAuthenticatedUserUsing($callback);

        if ($this->inner instanceof Broadcaster) {
            $this->inner->resolveAuthenticatedUserUsing($callback);
        }
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }

    /**
     * @return array{0: string, 1: string} the type and the name of a channel
     */
    protected static function split(string $channel): array
    {
        foreach (self::TYPES as $type) {
            if (str_starts_with($channel, $type)) {
                return [$type, substr($channel, strlen($type))];
            }
        }

        return ['', $channel];
    }

    /**
     * The start of the channel names of a tenant ("tenant@acme."), or of
     * every tenant for an empty tenant.
     */
    public static function prefix(string $tenant): string
    {
        // Without one, the channels of tenants could not be told apart from
        // those of the app.
        $prefix = (string) config('easy-multitenancy.broadcasting.channel_prefix', 'tenant@') ?: 'tenant@';

        return $tenant === '' ? $prefix : $prefix.$tenant.'.';
    }
}
