<?php

namespace Bit16\EasyMultitenancy;

use Bit16\EasyMultitenancy\Managers\ContainerScopes;
use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcastManager;
use Bit16\EasyMultitenancy\Commands\CreateTenantCommand;
use Bit16\EasyMultitenancy\Commands\DashboardLinkCommand;
use Bit16\EasyMultitenancy\Commands\DeleteTenantCommand;
use Bit16\EasyMultitenancy\Commands\ListTenantsCommand;
use Bit16\EasyMultitenancy\Commands\MigrateAllTenantsCommand;
use Bit16\EasyMultitenancy\Commands\MigrateTenantCommand;
use Bit16\EasyMultitenancy\Commands\RenameTenantCommand;
use Bit16\EasyMultitenancy\Commands\RunCommand;
use Bit16\EasyMultitenancy\Commands\SeedAllTenantsCommand;
use Bit16\EasyMultitenancy\Commands\SeedTenantCommand;
use Bit16\EasyMultitenancy\Commands\UpgradeCheckCommand;
use Bit16\EasyMultitenancy\Http\Controllers\CentralHomeController;
use Bit16\EasyMultitenancy\Http\Controllers\DashboardLinkController;
use Bit16\EasyMultitenancy\Http\Controllers\CentralLivewireUpdateController;
use Bit16\EasyMultitenancy\Http\Middleware\HandleTenantCors;
use Bit16\EasyMultitenancy\Http\TenantBeforeBoot;
use Bit16\EasyMultitenancy\Http\TenantPathRecovery;
use Bit16\EasyMultitenancy\Http\TenantJsonErrors;
use Bit16\EasyMultitenancy\Http\TenantPaths;
use Bit16\EasyMultitenancy\Inertia\TenantResponseFactory;
use Bit16\EasyMultitenancy\Inertia\TenantSsrGateway;
use Bit16\EasyMultitenancy\Inertia\TenantSsrGatewayWithOptions;
use Bit16\EasyMultitenancy\Managers\TenantManager;
use Bit16\EasyMultitenancy\Middleware\IdentifyTenant;
use Bit16\EasyMultitenancy\Monitoring\DashboardAccess;
use Bit16\EasyMultitenancy\Monitoring\TenantTags;
use Bit16\EasyMultitenancy\Middleware\IdentifyTenantOfStripeEvent;
use Bit16\EasyMultitenancy\Middleware\TrackRecentTenant;
use Bit16\EasyMultitenancy\Queue\QueueTenantInjector;
use Bit16\EasyMultitenancy\Routing\RouteUri;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Routing\TenantThrottleRequestsWithRedis;
use Bit16\EasyMultitenancy\Scheduling\TenantSchedule;
use Bit16\EasyMultitenancy\Traits\ChecksRouteExclusions;
use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Routing\Events\Routing;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\ResponseFactory;
use Inertia\Ssr\ConfiguresSsrRequests;
use Inertia\Ssr\DisablesSsr;
use Inertia\Ssr\ExcludesSsrPaths;
use Inertia\Ssr\Gateway;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Inertia\Ssr\HasHealthCheck;
use Bit16\EasyMultitenancy\Pulse\TenantUsers as TenantPulseUsers;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Throwable;

class EasyMultitenancyServiceProvider extends PackageServiceProvider
{
    use ChecksRouteExclusions;

    /**
     * Whether tenant prefixing waits for a test that uses the testing trait.
     */
    protected bool $tenantRoutesDeferred = false;
    public function configurePackage(Package $package): void
    {
        $package
            ->name('easy-multitenancy')
            ->hasConfigFile()
            ->hasViews()
            ->hasTranslations()
            ->hasCommands([
                ListTenantsCommand::class,
                CreateTenantCommand::class,
                MigrateTenantCommand::class,
                MigrateAllTenantsCommand::class,
                SeedTenantCommand::class,
                SeedAllTenantsCommand::class,
                DeleteTenantCommand::class,
                RenameTenantCommand::class,
                RunCommand::class,
                UpgradeCheckCommand::class,
                DashboardLinkCommand::class,
            ]);
    }

    public function registeringPackage(): void
    {
        $this->app->singleton('tenant', function () {
            return new TenantManager();
        });

        $this->app->alias('tenant', TenantManager::class);

        // In the tenant of a web request before the app's providers boot (see
        // TenantBeforeBoot): the HTTP kernel binds the request first. The
        // central connection is a copy of the app's default one, registered
        // before the tenant replaces it.
        $this->app->booting(function () {
            $this->registerCentralConnection();

            (new TenantBeforeBoot($this->app))->identify();
        });

        $this->app->singleton(QueueTenantInjector::class);
        $this->app->singleton(ContainerScopes::class);

        // Middleware are built by the container: throttleWithRedis() gets the
        // tenant in its keys.
        $this->app->bind(ThrottleRequestsWithRedis::class, TenantThrottleRequestsWithRedis::class);
        $this->app->singleton(WayfinderIntegration::class);

        $this->registerInertiaSsrGateway();
        $this->registerInertiaTenantVersion();

        // The users of Laravel Pulse, kept central, get their tenant.
        if (interface_exists(\Laravel\Pulse\Contracts\ResolvesUsers::class)) {
            $this->app->extend(\Laravel\Pulse\Contracts\ResolvesUsers::class, fn ($users) => $users instanceof TenantPulseUsers ? $users : new TenantPulseUsers($users));
        }

        // Each tenant broadcasts on its own channels (see TenantBroadcaster).
        $this->app->extend(BroadcastManager::class, fn (BroadcastManager $manager, $app) => $manager instanceof TenantBroadcastManager
            ? $manager
            : new TenantBroadcastManager($app));
        $this->app->afterResolving(ExceptionHandler::class, fn (ExceptionHandler $handler) => TenantBroadcaster::explainMisdirectedAuthorizations($handler));

        $this->app->singleton('url', function ($app) {
            $routes = $app['router']->getRoutes();

            // As Laravel's own binding does: "routes" must be bound for the
            // generator to follow the routes loaded later (the route cache,
            // when the generator is resolved first, e.g. by a panel provider).
            $app->instance('routes', $routes);

            $url = new TenantUrlGenerator(
                $routes,
                $app->rebinding('request', function ($app, $request) {
                    $app['url']->setRequest($request);
                }),
                $app['config']['app.asset_url']
            );

            $url->setSessionResolver(function () {
                return $this->app->bound('session') ? $this->app->make('session') : null;
            });

            $url->setKeyResolver(function () {
                return $this->app->make('config')->get('app.key');
            });

            $app->rebinding('routes', function ($app, $routes) {
                $app['url']->setRoutes($routes);
            });

            return $url;
        });
    }

    /**
     * Render tenant pages on the server with Inertia (see TenantSsrGateway),
     * keeping the options of the gateway of v3.
     */
    protected function registerInertiaSsrGateway(): void
    {
        if (! interface_exists(Gateway::class) || ! interface_exists(HasHealthCheck::class)) {
            return;
        }

        $gateway = interface_exists(DisablesSsr::class) && interface_exists(ExcludesSsrPaths::class) && interface_exists(ConfiguresSsrRequests::class)
            ? TenantSsrGatewayWithOptions::class
            : TenantSsrGateway::class;

        $this->app->extend(Gateway::class, fn (Gateway $inner) => $inner instanceof TenantSsrGateway
            ? $inner
            : new $gateway($inner));
    }

    /**
     * Load in full the Inertia visits from or to another tenant (see
     * TenantResponseFactory). An app with its own factory keeps it.
     */
    protected function registerInertiaTenantVersion(): void
    {
        if (! class_exists(ResponseFactory::class)) {
            return;
        }

        $this->app->extend(ResponseFactory::class, fn (ResponseFactory $factory) => $factory::class === ResponseFactory::class
            ? TenantResponseFactory::from($factory)
            : $factory);
    }

    public function bootingPackage(): void
    {
        $this->registerCentralConnection();
        $this->registerOctaneResetListeners();

        // A tenant request stays in its tenant until it is terminated.
        Event::listen(Routing::class, fn (Routing $event) => IdentifyTenant::leaveTenantOfUnterminatedRequest($event->request));

        $this->app->booted(function () {
            $router = $this->app->make(Router::class);
            $router->aliasMiddleware('tenant', IdentifyTenant::class);
        });

        $this->prioritizeTenantMiddleware();

        $this->registerLivewirePersistentMiddleware();

        $this->tenantRoutesDeferred = $this->runningTestsWithoutTenants();

        $this->rewriteRoutes();

        $this->registerDefaultCentralHome();

        $this->registerCentralLivewireUpdateRoute();

        $this->registerCentralStripeWebhook();

        $this->registerDashboardAccess();

        $this->reindexRoutesAfterRewrite();

        if (config('easy-multitenancy.queue.tenant_aware', true)) {
            $this->registerQueueTenantInjection();
        }

        $this->registerWayfinderIntegration();

        // The ids of users and models repeat from one tenant to another.
        TenantTags::registerForTelescope();

        $this->registerTenantSchedule();

        $this->registerTenantPathRecovery();

        $this->registerTenantPaths();

        $this->registerWellKnownOfTenants();
    }

    /**
     * The paths an app compares with the path of the request, written for
     * the app without tenants, also hold under the segment of a tenant (see
     * TenantPaths): the paths of config/cors.php ("api/*", compared by
     * Laravel's CORS middleware before any route is known) and the
     * exceptions of the CSRF check ($middleware->validateCsrfTokens(except:
     * ['webhooks/*']), or the $except of the app's own middleware).
     */
    protected function registerTenantPaths(): void
    {
        $this->app->extend(HandleCors::class, fn (HandleCors $cors, $app) => $cors::class === HandleCors::class
            ? $app->make(HandleTenantCors::class)
            : $cors);

        // Built for each request, by the container.
        $this->app->afterResolving(PreventRequestForgery::class, function (PreventRequestForgery $middleware, $app) {
            $paths = TenantPaths::under($app->make('request'), $middleware->getExcludedPaths());

            if ($paths !== []) {
                (fn () => $this->except = [...(array) $this->except, ...$paths])->call($middleware);
            }
        });

        // The callback deciding which errors are JSON, before it is asked:
        // the app may set it after the package booted.
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (is_object($handler) && method_exists($handler, 'renderable')) {
                $handler->renderable(function (Throwable $e) use ($handler) {
                    TenantJsonErrors::wrap($handler);

                    return null;
                });
            }
        });
    }

    /**
     * The well-known URLs stay at the root of the site, where clients look
     * for them. Those naming a resource of a tenant after their own path
     * (RFC 8414, RFC 9728: /.well-known/oauth-protected-resource/acme/mcp,
     * /.well-known/oauth-authorization-server/acme, as laravel/mcp serves
     * the OAuth discovery of an MCP server) are answered in that tenant (see
     * IdentifyTenant), so they link its endpoints. Without a tenant, a
     * well-known URL linking endpoints of the tenants has none to give: not
     * found, rather than an error.
     */
    protected function registerWellKnownOfTenants(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (! is_object($handler) || ! method_exists($handler, 'map')) {
                return;
            }

            $handler->map(function (UrlGenerationException $e) {
                $path = $this->app->bound('request') ? $this->app->make('request')->decodedPath() : '';

                if (! str_starts_with(ltrim($path, '/'), '.well-known/') || $this->app->make('tenant')->current() !== null
                    || ! preg_match('/\[Missing parameters?: ([^\]]*)\]/', $e->getMessage(), $missing)
                    || ! in_array(TenantParameter::name(), array_map('trim', explode(',', $missing[1])), true)) {
                    return $e;
                }

                return new NotFoundHttpException($e->getMessage(), $e);
            });
        });
    }

    /**
     * Answer some "not found" requests with what the app meant: a tenant page
     * linked without its tenant, a file of public/ under a tenant segment
     * (see TenantPathRecovery).
     */
    protected function registerTenantPathRecovery(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (is_object($handler) && method_exists($handler, 'renderable')) {
                $handler->renderable(fn (NotFoundHttpException $e, Request $request) => $this->app->make(TenantPathRecovery::class)->recover($request));
            }
        });
    }

    /**
     * Run the scheduled tasks in every tenant (see TenantSchedule). The
     * events are set up when a schedule:* command starts: by then the app and
     * its libraries have added theirs, and every command reading them
     * (schedule:run, schedule:finish of a task run in the background,
     * schedule:list) sees the same commands and mutexes. Also when called
     * from a web request (Artisan::call('schedule:run') on hosting without
     * cron).
     */
    protected function registerTenantSchedule(): void
    {
        TenantSchedule::registerMacros();

        Event::listen(CommandStarting::class, function (CommandStarting $event) {
            if (str_starts_with($event->command, 'schedule:')
                && config('easy-multitenancy.schedule.tenant_aware', true)) {
                $this->app->make(TenantSchedule::class)->prepare($this->app->make(Schedule::class));
            }
        });
    }

    /**
     * Generate the TypeScript routes of laravel/wayfinder as in the app
     * without tenants, then add the tenant of the page to their URLs (see
     * WayfinderIntegration). The build runs the command in its own process,
     * often with the routes cached.
     */
    protected function registerWayfinderIntegration(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        Event::listen(CommandStarting::class, function (CommandStarting $event) {
            if ($event->command === 'wayfinder:generate') {
                $integration = $this->app->make(WayfinderIntegration::class);
                $integration->hideTenantSegment($this->app->make(Router::class));
                $integration->readGeneratedFilesUnpatched($this->app->make(ConsoleKernel::class)->all()['wayfinder:generate'] ?? null);
            }
        });

        Event::listen(CommandFinished::class, function (CommandFinished $event) {
            $integration = $this->app->make(WayfinderIntegration::class);

            if ($event->command !== 'wayfinder:generate' || ! $integration->hidingTenantSegment()) {
                return;
            }

            $integration->restoreTenantSegment($this->app->make(Router::class));

            if ($event->exitCode !== 0) {
                return;
            }

            $option = fn (string $name) => $event->input->hasOption($name) ? $event->input->getOption($name) : null;
            $path = $option('path');

            $integration->patch(
                is_string($path) && $path !== '' ? $path : resource_path('js'),
                // The root Wayfinder writes before each URL.
                WayfinderIntegration::forcedRoot() ?? (string) config('app.url'),
                routesSkipped: $option('skip-routes') && $option('skip-actions'),
            );
        });
    }

    /**
     * Whether this is a PHPUnit or Pest run, where only tests using the
     * InteractsWithTenants trait get tenant routes. The app's other tests,
     * written before the package was installed, see the app as it was: routes
     * without the tenant segment, on the default database. They keep passing.
     */
    protected function runningTestsWithoutTenants(): bool
    {
        return config('easy-multitenancy.testing.tenants_only_with_trait', true)
            && $this->app->runningUnitTests()
            && class_exists('PHPUnit\Framework\TestCase', false);
    }

    /**
     * Prefix the routes with the tenant segment when a test asks for tenants
     * (the testing trait does). Does nothing when they already are.
     */
    public function enableTenantRoutes(): void
    {
        if (! $this->tenantRoutesDeferred) {
            return;
        }

        $this->tenantRoutesDeferred = false;

        if ($this->app->routesAreCached()) {
            return;
        }

        $this->rewriteRouteCollection($this->app->make(Router::class)->getRoutes());
        $this->addDefaultCentralHome();
        $this->addCentralLivewireUpdateRoute();
        $this->addCentralStripeWebhook();
        $this->reindexRoutes();
    }

    /**
     * Ensure tenant identification runs before the session is started (and so
     * before Laravel's Authenticate middleware).
     *
     * Route middleware is executed in the order of a global priority list.
     * StartSession and Authenticate are on that list while the tenant
     * middleware is not, so they could otherwise run first: the session would
     * be opened with the shared cookie name (leaking the session, and the
     * logged-in user, across tenants) and a guest's "{tenant}/login" redirect
     * would be generated before the tenant is known.
     */
    protected function prioritizeTenantMiddleware(): void
    {
        $this->app->booted(function () {
            // Resolve the application's HTTP kernel singleton. Every standard
            // Laravel kernel extends the foundation kernel, which exposes the
            // middleware-priority API used below.
            $kernel = $this->app->make(HttpKernel::class);

            // Placed before the earliest of these that is on the list. The auth
            // middleware is listed by its contract, with the concrete class kept
            // as a fallback for apps that reference it directly.
            $kernel->addToMiddlewarePriorityBefore(
                [StartSession::class, AuthenticatesRequests::class, Authenticate::class],
                IdentifyTenant::class,
            );

            $this->prioritizeStatefulApiAfterTenant($kernel);
        });
    }

    /**
     * Sanctum's middleware for the requests of the app's own pages to its
     * API ($middleware->statefulApi()) starts the session itself, and puts
     * itself first in the priority list: it would open the central session
     * (cookie, CSRF token, user) before the tenant is known. It goes right
     * after the tenant middleware instead. The route groups of a web page
     * (cookies, then the tenant, then the session) keep their order.
     */
    protected function prioritizeStatefulApiAfterTenant(object $kernel): void
    {
        $stateful = 'Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful';

        if (! method_exists($kernel, 'getMiddlewarePriority') || ! method_exists($kernel, 'setMiddlewarePriority')) {
            return;
        }

        $priority = array_values((array) $kernel->getMiddlewarePriority());
        $tenantAt = array_search(IdentifyTenant::class, $priority, true);
        $statefulAt = array_search($stateful, $priority, true);

        if ($tenantAt === false || $statefulAt === false || $statefulAt > $tenantAt) {
            return;
        }

        unset($priority[$statefulAt]);
        $priority = array_values($priority);
        array_splice($priority, (int) array_search(IdentifyTenant::class, $priority, true) + 1, 0, [$stateful]);

        $kernel->setMiddlewarePriority($priority);
    }

    /**
     * Livewire replays the middleware marked as persistent on the route of a
     * page during its update requests (SubstituteBindings binds the route
     * parameters to the properties of the component): the tenant middleware
     * runs first there too, so the tenant parameter is gone, as in the page
     * request, and the page must belong to the tenant of the update request.
     */
    protected function registerLivewirePersistentMiddleware(): void
    {
        $this->app->booted(function () {
            if ($this->app->bound('Livewire\LivewireManager')) {
                $this->app->make('Livewire\LivewireManager')->addPersistentMiddleware([IdentifyTenant::class]);
            }
        });
    }

    /**
     * Rebuild the route collection once all URI rewriting (tenant prefixing and
     * central-home registration) has happened, so every route is re-indexed
     * under its current URI, with tenant routes after all the others.
     *
     * Prefixing mutates a route's URI in place (e.g. "/" becomes "{tenant}")
     * but the collection keeps indexing it under its original key. When the
     * collection is later compiled for the route cache, generating the missing
     * names re-adds the central "/" route onto the stale "/" slot and evicts the
     * prefixed root route, dropping it from the cache. Re-adding every route to
     * a fresh collection recomputes the keys and prevents the collision.
     */
    protected function reindexRoutesAfterRewrite(): void
    {
        // Cached routes are already correctly indexed in the cache file.
        if ($this->app->routesAreCached()) {
            return;
        }

        $this->app->booted(function () {
            if (! $this->tenantRoutesDeferred) {
                $this->reindexRoutes();
            }
        });
    }

    protected function reindexRoutes(): void
    {
        $router = $this->app->make(Router::class);

        $rebuilt = new RouteCollection();
        $others = [];

        // Routes are matched in order: register the other routes starting
        // with a fixed segment first, so a catch-all such as "{tenant}" (an
        // app root) cannot shadow central or excluded routes registered after
        // it (e.g. "/pricing"). Those starting with a parameter keep their
        // place: a central "{page}" catch-all registered after the tenant
        // routes must not take every tenant.
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $isTenantRoute = TenantParameter::of($route) !== null;

            if (! $isTenantRoute && ! str_starts_with(ltrim($route->uri(), '/'), '{')) {
                $rebuilt->add($route);
            } else {
                $others[] = $route;
            }
        }

        foreach ($others as $route) {
            $rebuilt->add($route);
        }

        $router->setRoutes($rebuilt);
    }

    /**
     * Register a default central home at "/" when enabled and the host app has
     * not already defined a root route. Runs after auto-prefixing so it can
     * detect an app-defined central "/" and step aside.
     */
    protected function registerDefaultCentralHome(): void
    {
        if (! config('easy-multitenancy.central.default_home', true)) {
            return;
        }

        // When routes are cached the central home is already baked into the
        // cache; re-registering it at runtime would duplicate the route.
        if ($this->app->routesAreCached()) {
            return;
        }

        $this->app->booted(function () {
            if (! $this->tenantRoutesDeferred) {
                $this->addDefaultCentralHome();
            }
        });
    }

    /**
     * Give the Livewire pages of central routes an update endpoint outside
     * tenants (see CentralLivewireUpdateController). Runs once the routes are
     * prefixed, and is baked into the route cache.
     */
    protected function registerCentralLivewireUpdateRoute(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $this->app->booted(function () {
            if (! $this->tenantRoutesDeferred) {
                $this->addCentralLivewireUpdateRoute();
            }
        });
    }

    protected function addCentralLivewireUpdateRoute(): void
    {
        $router = $this->app->make(Router::class);
        $routes = $router->getRoutes();

        if ($routes->getByName(CentralLivewireUpdateController::ROUTE) !== null) {
            return;
        }

        $update = CentralLivewireUpdateController::tenantEndpoint($routes);

        if ($update === null) {
            return;
        }

        $files = [];

        foreach (CentralLivewireUpdateController::FILE_ROUTES as $endpoint => $name) {
            if ($route = CentralLivewireUpdateController::tenantEndpoint($routes, $endpoint)) {
                $files[$name] = $route;
            }
        }

        $central = [];

        // On slots of their own in the collection, which still indexes the
        // tenant endpoints under their URI from before prefixing.
        $this->app->make('tenant')->centralRoutes(function () use ($router, $update, $files, &$central) {
            $central[] = $this->centralCopyOf($router, $update, CentralLivewireUpdateController::ROUTE, CentralLivewireUpdateController::class);

            // Uploads (WithFileUploads) and their previews.
            foreach ($files as $name => $route) {
                $central[] = $this->centralCopyOf($router, $route, $name);
            }
        });

        foreach ($central as $route) {
            $this->processCentralRoute($route);
        }

        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }

    /**
     * Keep the webhook of Laravel Cashier at /stripe/webhook, the URL Stripe
     * calls (cashier:webhook registers it): an account has at most 16 webhook
     * endpoints, not one per tenant. It handles each event in the tenant of
     * its customer (see IdentifyTenantOfStripeEvent). The webhook of each
     * tenant stays, named cashier.webhook.tenant, for an account per tenant.
     * Baked into the route cache.
     */
    protected function registerCentralStripeWebhook(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $this->app->booted(function () {
            if (! $this->tenantRoutesDeferred) {
                $this->addCentralStripeWebhook();
            }
        });
    }

    /**
     * The dashboards of Horizon and Telescope stay central, closed to the
     * users of tenants: the link of tenant:dashboard-link opens them to a
     * browser (see DashboardAccess).
     */
    protected function registerDashboardAccess(): void
    {
        if (DashboardAccess::dashboards() === []) {
            return;
        }

        $this->app->booted(function () {
            DashboardAccess::wrapAuthorization();

            if ($this->app->routesAreCached() || $this->tenantRoutesDeferred) {
                return;
            }

            $router = $this->app->make(Router::class);
            $route = null;

            $this->app->make('tenant')->centralRoutes(function () use ($router, &$route) {
                $route = $router->get('easy-multitenancy/dashboards/{dashboard}', DashboardLinkController::class)
                    ->middleware('web')
                    ->name('easy-multitenancy.dashboard-link');
            });

            /** @var Route $route */
            $this->processCentralRoute($route);

            $router->getRoutes()->refreshNameLookups();
            $router->getRoutes()->refreshActionLookups();
        });
    }

    protected function addCentralStripeWebhook(): void
    {
        $router = $this->app->make(Router::class);
        $routes = $router->getRoutes();
        $webhook = $routes->getByName('cashier.webhook');

        if ($webhook === null || TenantParameter::of($webhook) === null) {
            return;
        }

        $webhook->setAction(['as' => 'cashier.webhook.tenant'] + $webhook->getAction());

        $central = null;

        $this->app->make('tenant')->centralRoutes(function () use ($router, $webhook, &$central) {
            $central = $this->centralCopyOf($router, $webhook, 'cashier.webhook');
        });

        /** @var Route $central */
        $central->middleware([IdentifyTenantOfStripeEvent::class, IdentifyTenant::class]);
        $this->processCentralRoute($central);

        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }

    /**
     * A central copy of a tenant route, outside tenants.
     */
    protected function centralCopyOf(Router $router, Route $route, string $name, ?string $controller = null): Route
    {
        $parameter = (string) TenantParameter::of($route);
        $action = $route->getAction();

        unset($action['prefix'], $action['as'], $action[TenantParameter::ACTION_KEY]);

        if ($controller !== null) {
            $action['uses'] = $controller;
            $action['controller'] = $controller;
        }

        $action['middleware'] = array_values(array_filter(
            (array) $route->middleware(),
            fn ($middleware) => ! in_array($middleware, ['tenant', IdentifyTenant::class, TrackRecentTenant::class], true),
        ));

        return $router->addRoute($route->methods(), (string) TenantParameter::uriWithout($route), $action)
            ->setWheres(array_diff_key($route->wheres, [$parameter => true]))
            ->name($name);
    }

    protected function addDefaultCentralHome(): void
    {
        if (! config('easy-multitenancy.central.default_home', true)) {
            return;
        }

        $router = $this->app->make(Router::class);
        $routes = $router->getRoutes();

        foreach ($routes->getRoutes() as $route) {
            if (ltrim($route->uri(), '/') === '') {
                return; // a root route already exists — don't override it
            }
        }

        // Reuse the central-routes marker so the routes land on their own
        // collection slot (auto-prefixed app roots keep their "/" slot, so
        // adding "/" directly would evict them), then strip the marker.
        $added = [];
        // Each answer tells whether a tenant exists: limit the guesses, unless
        // the limit is turned off (0).
        $attempts = (int) config('easy-multitenancy.central.picker_attempts', 20);
        $limit = $attempts > 0 ? [ThrottleRequests::with($attempts, 1, 'tenant-picker')] : [];

        $this->app->make('tenant')->centralRoutes(function () use ($router, &$added, $limit) {
            $added[] = $router->get('/', [CentralHomeController::class, 'show'])->middleware('web');
            $added[] = $router->post('/', [CentralHomeController::class, 'submit'])->middleware(['web', ...$limit]);
        });

        foreach ($added as $route) {
            $this->processCentralRoute($route);
        }

        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }

    /**
     * Inject the current tenant into queued jobs at dispatch and restore it
     * before each job runs, then put the previous context back. Jobs can opt
     * out via the GlobalJob interface, config exclusions or a
     * `tenantAware = false` property.
     */
    protected function registerQueueTenantInjection(): void
    {
        $injector = $this->app->make(QueueTenantInjector::class);

        Queue::createPayloadUsing(function ($connection, $queue, $payload) use ($injector) {
            return $injector->shouldInjectTenant($payload)
                ? $injector->injectTenant($payload)
                : $payload;
        });

        Event::listen(JobProcessing::class, fn ($event) => $injector->beginJob($event->job));

        // Wildcard listeners run after all the others: by then the worker has
        // recorded when the job started, which it reports when the job fails.
        // The pattern also matches other events whose name starts the same.
        Event::listen(JobProcessing::class.'*', function (string $name, array $payload) use ($injector) {
            if (($payload[0] ?? null) instanceof JobProcessing) {
                $injector->failJobWithoutTenant($payload[0]->job);
            }
        });

        // Every way an attempt can end: success, an exception (the job may be
        // released for a retry), or failure. After the other listeners, as
        // above: those of the app and of Telescope or Horizon read the job
        // again (its models too) in its tenant, whatever their order.
        foreach ([JobProcessed::class, JobExceptionOccurred::class, JobFailed::class] as $end) {
            Event::listen($end.'*', function (string $name, array $payload) use ($injector, $end) {
                if (($payload[0] ?? null) instanceof $end) {
                    $injector->endJob($payload[0]->job);
                }
            });
        }
    }

    /**
     * Reset the tenant context between requests/tasks on long-running workers
     * (Octane). The application instance is reused there, so tenant state and
     * the mutated configuration must be flushed at each lifecycle boundary to
     * avoid leaking across tenants. Listeners are keyed by the Octane event
     * class names as strings, so they are harmless no-ops when Octane is absent.
     */
    protected function registerOctaneResetListeners(): void
    {
        // Referenced as strings so PHPStan/autoloading don't require Octane.
        $events = [
            'Laravel\Octane\Events\RequestReceived',
            'Laravel\Octane\Events\RequestTerminated',
            'Laravel\Octane\Events\TaskReceived',
            'Laravel\Octane\Events\TaskTerminated',
            'Laravel\Octane\Events\TickReceived',
            'Laravel\Octane\Events\TickTerminated',
        ];

        foreach ($events as $event) {
            $this->app->make('events')->listen($event, function (?object $event = null) {
                // Octane handles each request with a clone of the booted
                // application (the sandbox), which may be the first to resolve
                // the tenant manager: reset the sandbox, not the booted app.
                $app = isset($event->sandbox) && $event->sandbox instanceof Container
                    ? $event->sandbox
                    : Container::getInstance();

                if ($app->resolved('tenant')) {
                    $app->make('tenant')->forget();
                    $app->make('tenant')->flushSessionState();
                }

                if ($app->resolved('url') && ($url = $app->make('url')) instanceof TenantUrlGenerator) { // @phpstan-ignore instanceof.alwaysTrue
                    $url->useRequestTenant(null);
                }
            });
        }
    }

    /**
     * Register a stable "central" connection that always points at the
     * landlord database (the default connection as configured at boot),
     * so it stays reachable even while a tenant connection is active.
     */
    protected function registerCentralConnection(): void
    {
        if (! config('easy-multitenancy.central.enabled', false)) {
            return;
        }

        $central = config('easy-multitenancy.central.connection', 'central');

        // Respect an explicitly user-defined central connection.
        if (config("database.connections.{$central}") !== null) {
            return;
        }

        $default = config('database.default');
        $defaultConfig = config("database.connections.{$default}");

        if (is_array($defaultConfig)) {
            config()->set("database.connections.{$central}", $defaultConfig);
        }
    }

    /**
     * Strip the central-route marker from routes declared via
     * Tenant::centralRoutes() and, when auto-prefixing is enabled, prefix every
     * other route with the tenant parameter.
     */
    protected function rewriteRoutes(): void
    {
        // When routes are cached the rewriting is already baked into the cache
        // file (it ran while the cache was being built). Re-running it at
        // runtime would double-prefix routes loaded from the cache.
        if ($this->app->routesAreCached()) {
            return;
        }

        $this->app->booted(function () {
            $this->rewriteRouteCollection($this->app->make(Router::class)->getRoutes());
        });

        $this->app->rebinding('routes', function ($app, $routes) {
            $this->rewriteRouteCollection($routes);
        });
    }

    protected function rewriteRouteCollection(RouteCollectionInterface $routes): void
    {
        $autoPrefix = config('easy-multitenancy.routes.auto_prefix', true) && ! $this->tenantRoutesDeferred;
        $excludedRoutes = config('easy-multitenancy.routes.excluded_routes', []);
        $excludedPatterns = $this->excludedPatterns();

        $router = $this->app->make(Router::class);

        foreach ($routes->getRoutes() as $route) {
            // Central routes: strip the marker prefix and skip tenant prefixing.
            if ($this->processCentralRoute($route)) {
                continue;
            }

            $this->recordDeclaredTenantRoute($route, $router);

            if ($autoPrefix && $this->shouldPrefixRoute($route, $excludedRoutes, $excludedPatterns)) {
                $this->prefixRoute($route);
            } elseif ($autoPrefix && TenantParameter::of($route) === null && preg_match('#^/?\.well-known/[^/]+/\{#', $route->uri())
                && ! in_array('tenant', (array) $route->getAction('middleware'), true)) {
                // A tenant may follow its path (see registerWellKnownOfTenants()).
                $route->middleware('tenant');
            }
        }

        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }

    /**
     * A route the app declared with the tenant segment ("{tenant}/reports")
     * and the tenant middleware, even through a middleware group, is a tenant
     * route as it is: record its tenant parameter, as prefixing does, so it is
     * recognized from then on (and from the route cache) without resolving
     * its middleware again. Only the route's own middleware is resolved: the
     * one of its controller would need the controller built here.
     */
    protected function recordDeclaredTenantRoute(Route $route, Router $router): void
    {
        $name = TenantParameter::name();
        $uri = ltrim($route->uri(), '/');

        if ($route->getAction(TenantParameter::ACTION_KEY) !== null
            || ($uri !== '{'.$name.'}' && ! str_starts_with($uri, '{'.$name.'}/'))
            || ! in_array(IdentifyTenant::class, $router->resolveMiddleware($route->middleware(), $route->excludedMiddleware()), true)) {
            return;
        }

        $route->setAction([...$route->getAction(), TenantParameter::ACTION_KEY => $name]);
    }

    /**
     * @param  array<int, string>  $excludedRoutes
     * @param  array<int, string>  $excludedPatterns
     */
    protected function shouldPrefixRoute(Route $route, array $excludedRoutes, array $excludedPatterns): bool
    {
        // Central routes are never tenant-prefixed.
        if ($route->getAction('central') === true) {
            return false;
        }

        $name = $route->getName();
        $uri = $route->uri();

        // Already tenant-scoped (re-processing, or declared explicitly).
        if (TenantParameter::of($route) !== null) {
            return false;
        }

        // Use the shared exclusion logic from trait (inverted logic)
        return !$this->isRouteExcluded($route, $name, $uri, $excludedRoutes, $excludedPatterns);
    }

    /**
     * Detect a route registered via Tenant::centralRoutes(): strip the marker
     * prefix and flag it as central so it is never tenant-prefixed.
     */
    protected function processCentralRoute(Route $route): bool
    {
        $uri = $route->uri();

        if ($uri !== '__central-route__' && !str_starts_with($uri, '__central-route__/')) {
            return false;
        }

        $cleanUri = $uri === '__central-route__' ? '/' : substr($uri, strlen('__central-route__/'));
        RouteUri::set($route, $cleanUri === '' ? '/' : $cleanUri);

        $action = $route->getAction();
        $action['central'] = true;
        // Drop the marker prefix from the action: the URI has already been
        // cleaned above, and a lingering 'prefix' is re-applied to the URI when
        // the route is rebuilt from the route cache, resurfacing the marker.
        unset($action['prefix']);
        $route->setAction($action);

        return true;
    }

    protected function prefixRoute(Route $route): void
    {
        // A route with its own parameter named like the tenant one (a panel
        // of Filament with tenancy) keeps it: the segment takes another name.
        $parameter = TenantParameter::forPrefixing($route);

        // prefix() also records the segment in the action's "prefix", which
        // the route cache relies on to rebuild the URI of grouped routes.
        RouteUri::prefix($route, '{'.$parameter.'}');

        // Parameter names, when read before, describe the URI without the
        // tenant segment.
        (fn () => $this->parameterNames = null)->call($route);

        // Only well-formed identifiers match, so other paths fall through to
        // the routes registered after the tenant ones.
        $route->where($parameter, '[a-z0-9]+(?:-[a-z0-9]+)*');

        $action = $route->getAction();
        $action[TenantParameter::ACTION_KEY] = $parameter;
        if (!isset($action['middleware'])) {
            $action['middleware'] = [];
        }

        if (!is_array($action['middleware'])) {
            $action['middleware'] = [$action['middleware']];
        }

        // Identify the tenant first: the session, route model bindings and
        // auth must all be resolved within the tenant context.
        if (! in_array('tenant', $action['middleware'], true)) {
            array_unshift($action['middleware'], 'tenant');
        }

        // Track the visited tenant (self-guards on the config flag).
        if (! in_array(TrackRecentTenant::class, $action['middleware'], true)) {
            $action['middleware'][] = TrackRecentTenant::class;
        }

        $route->setAction($action);
    }
}
