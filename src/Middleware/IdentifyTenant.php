<?php

namespace Bit16\EasyMultitenancy\Middleware;

use Bit16\EasyMultitenancy\Exceptions\TenantNotFoundException;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Frontend\TenantPage;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IdentifyTenant
{
    protected const PREVIOUS_DEFAULT = 'easy-multitenancy.previous-url-default';

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return $next($request);
        }

        $parameter = TenantParameter::name();
        // The tenant segment of a route with its own parameter of that name
        // has another one.
        $segment = TenantParameter::of($route) ?? $parameter;
        $tenant = $route->parameter($segment);

        if (! is_string($tenant) || $tenant === '') {
            return $next($request);
        }

        // Run again inside a request of a tenant: Livewire replays the
        // persistent middleware of a page in its update request. Only drop the
        // parameter; a page of another tenant is not served here.
        if (($current = Tenant::current()) !== null) {
            abort_unless($current === $tenant, 404);

            $route->forgetParameter($segment);

            return $next($request);
        }

        $identified = false;

        // Read before identifying: once a tenant is active it shows up as a default too.
        $request->attributes->set(self::PREVIOUS_DEFAULT, URL::getDefaultParameters()[$parameter] ?? null);

        try {
            Tenant::identify($tenant);
            $identified = true;

            // Register the tenant as a default route parameter so generating
            // any {tenant} route URL no longer requires passing it explicitly.
            // This also keeps URL generation working in the response phase
            // (e.g. Livewire's auto-injected update endpoint), which runs after
            // the tenant context below has been forgotten.
            URL::defaults([$parameter => $tenant]);

            // The tenant is available through Tenant::current(). Removing it
            // from the route parameters keeps it out of the arguments passed
            // positionally to controllers and closures.
            $route->forgetParameter($segment);

            $page = app(TenantPage::class);

            if ($reload = $page->guardInertiaVisit($request, $tenant)) {
                return $reload;
            }

            $response = $page->decorate($request, $next($request), $tenant);

            Tenant::scopeQueuedRememberCookies();

            return $this->streamInTenant($response, $tenant);
        } catch (TenantNotFoundException $e) {
            abort(404);
        } finally {
            if ($identified) {
                Tenant::forget();
            }
        }
    }

    /**
     * A streamed response (streamDownload(), stream(), streamJson(),
     * eventStream(), Storage downloads) writes its body while it is sent,
     * after the tenant has been left here: write it in the tenant, so it
     * reads the tenant's files and database.
     */
    protected function streamInTenant(Response $response, string $tenant): Response
    {
        if (! $response instanceof StreamedResponse || ! ($callback = $response->getCallback())) {
            return $response;
        }

        $response->setCallback(function () use ($callback, $tenant) {
            $previous = Tenant::current();

            if ($previous === $tenant) {
                return $callback();
            }

            Tenant::identify($tenant);

            try {
                return $callback();
            } finally {
                $previous === null ? Tenant::forget() : Tenant::identify($previous);
            }
        });

        return $response;
    }

    /**
     * Once the response has been sent, drop what was bound to the tenant (URL
     * default, session store) so it never carries over to the next request
     * handled by the same process.
     */
    public function terminate(Request $request, Response $response): void
    {
        // Put back whatever default the app had set itself (usually none).
        URL::defaults([
            TenantParameter::name() => $request->attributes->get(self::PREVIOUS_DEFAULT),
        ]);

        Tenant::flushSessionState();
    }
}
