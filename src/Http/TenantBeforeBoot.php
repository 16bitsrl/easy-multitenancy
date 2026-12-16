<?php

namespace Bit16\EasyMultitenancy\Http;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Traits\ChecksRouteExclusions;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Apps read settings from their database while their service providers
 * boot (the mail server, the PDF driver, the disk of their files): in a web
 * request of a tenant they must read the tenant's. The HTTP kernel binds the
 * request before booting the app: a request whose first segment is an
 * existing tenant is in that tenant before the providers boot, quietly (the
 * listeners of the app are not registered yet). The tenant middleware
 * announces it once the route is known (see IdentifyTenant). A request that
 * reaches no route of a tenant (a central route, a page not found, an answer
 * given before routing) leaves the tenant: before its route runs, or once
 * answered. A central route starting with the name of a tenant (a tenant
 * created before the route) boots in that tenant: told in the log, and
 * listed by tenant:upgrade-check.
 *
 * Processes serving many requests or tenants (the console, queue workers,
 * Octane) boot once, without a request: their providers boot outside tenants.
 */
class TenantBeforeBoot
{
    use ChecksRouteExclusions;

    public function __construct(protected Application $app)
    {
    }

    public function identify(): void
    {
        if ($this->app->runningInConsole()
            || ! config('easy-multitenancy.identify_before_boot', true)
            || ! $this->app->bound('request')
            || Tenant::current() !== null) {
            return;
        }

        /** @var Request $request */
        $request = $this->app->make('request');

        if (($tenant = TenantPaths::tenantOf($request)) === null) {
            return;
        }

        // Paths kept central (routes.excluded_patterns), and the files of the
        // frontend they list ("*.js").
        if ($this->isRouteExcluded(null, null, $request->path(), [], $this->excludedPatterns())) {
            return;
        }

        $telescopePaused = $this->telescopePaused();

        try {
            Tenant::identifyQuietly($tenant);
        } catch (Throwable) {
            // Left as before: the tenant middleware identifies it, and
            // reports what fails, once the app can render the error.
            Tenant::forget();

            return;
        }

        if ($telescopePaused) {
            // It reads the flag again while booting, from the cache of the tenant.
            $this->app->booted(fn () => \Laravel\Telescope\Telescope::stopRecording());
        }

        $events = $this->app->make('events');

        $events->listen(RouteMatched::class, function (RouteMatched $event) {
            if (TenantParameter::of($event->route) === null) {
                $this->leaveForCentralRoute($event->route);
            }
        });

        $events->listen(RequestHandled::class, fn () => $this->leave());
    }

    /**
     * Whether Laravel Telescope is paused (telescope:pause, the button of its
     * dashboard): a flag of the central cache.
     */
    protected function telescopePaused(): bool
    {
        if (! class_exists(\Laravel\Telescope\Telescope::class) || ! config('telescope.enabled')) {
            return false;
        }

        try {
            return (bool) $this->app->make('cache')->get('telescope:pause-recording');
        } catch (Throwable) {
            // A store the app's providers define: Telescope decides alone.
            return false;
        }
    }

    /**
     * A central route answering a path that starts with the name of a tenant
     * (one created before the route): the app booted in that tenant, and its
     * providers read the tenant's settings. Told in the log, as nothing else
     * shows it.
     */
    protected function leaveForCentralRoute(Route $route): void
    {
        if (($tenant = Tenant::identifiedQuietly()) === null) {
            return;
        }

        $this->leave();

        Log::warning("easy-multitenancy: the central route {$route->uri()} answered a path starting with the name of the tenant {$tenant}. The app booted in that tenant, so the settings its service providers read from the database while booting were the tenant's. Rename the tenant (tenant:rename) or the route, or set identify_before_boot to false.", [
            'tenant' => $tenant,
            'route' => $route->uri(),
        ]);
    }

    /**
     * Leave the tenant identified quietly, unless the tenant middleware has
     * taken it over.
     */
    protected function leave(): void
    {
        if (Tenant::identifiedQuietly() !== null) {
            Tenant::forget();
            Tenant::flushSessionState();
        }
    }
}
