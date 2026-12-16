<?php

namespace Bit16\EasyMultitenancy\Middleware;

use Bit16\EasyMultitenancy\Exceptions\TenantNotFoundException;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Frontend\TenantPage;
use Bit16\EasyMultitenancy\Http\TenantPathRecovery;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\TenantUrlGenerator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IdentifyTenant
{
    /**
     * The request attribute holding the tenant this middleware identified.
     */
    public const TENANT = 'easy-multitenancy.tenant';

    /**
     * The request attribute telling that the tenant is still active once the
     * response is ready ("pending"), then for the work left for after the
     * response (true).
     */
    protected const AFTER_RESPONSE = 'easy-multitenancy.after-response';

    /**
     * The request whose tenant stays active once its response is ready, until
     * the request is terminated.
     */
    protected static ?Request $active = null;

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return $next($request);
        }

        // The tenant segment of a route with its own parameter of that name
        // has another one.
        $segment = TenantParameter::of($route) ?? TenantParameter::name();
        $tenant = $route->parameter($segment) ?? (TenantParameter::of($route) === null ? $this->tenantOfWellKnownPath($request) : null);

        if (! is_string($tenant) || $tenant === '') {
            return $next($request);
        }

        // Identified for the first segment of the path before the app booted
        // (see TenantBeforeBoot): announced here, as it is identified here
        // otherwise. Never the tenant of another segment.
        $early = Tenant::identifiedQuietly();

        if ($early !== null && $early !== $tenant) {
            Tenant::forget();
            $early = null;
        }

        // Run again inside a request of a tenant: Livewire replays the
        // persistent middleware of a page in its update request. Only drop the
        // parameter; a page of another tenant is not served here.
        if ($early === null && ($current = Tenant::current()) !== null) {
            abort_unless($current === $tenant, 404);

            $route->forgetParameter($segment);

            return $next($request);
        }

        $identified = false;
        $answered = false;

        try {
            $early !== null ? Tenant::announceIdentification() : Tenant::identify($tenant);
            $identified = true;

            // route() fills the tenant of tenant routes, also in the response
            // phase (e.g. Livewire's auto-injected update endpoint), which runs
            // after the tenant context below has been forgotten.
            $request->attributes->set(self::TENANT, $tenant);
            $this->urlGenerator()?->useRequestTenant($tenant);

            // The tenant is available through Tenant::current(). Removing it
            // from the route parameters keeps it out of the arguments passed
            // positionally to controllers and closures.
            $route->forgetParameter($segment);

            // A single page app answering every path of the tenant gets the
            // files of public/ under it, as the web server serves them.
            $file = app(TenantPathRecovery::class)->publicFileOfCatchAll($request, $route, $tenant);

            if ($file !== null) {
                $answered = true;

                return $file;
            }

            $response = app(TenantPage::class)->decorate($request, $next($request), $tenant);

            Tenant::scopeQueuedRememberCookies();

            $response = $this->streamInTenant($response, $tenant);
            $answered = true;

            return $response;
        } catch (TenantNotFoundException $e) {
            abort(404);
        } finally {
            if ($identified) {
                // A request dispatched by another one (Route::dispatch() in a
                // central page) is not the request of the kernel, which never
                // terminates it: its tenant is left once it is answered.
                $answered && app('request') === $request ? $this->stayUntilTerminated($request) : Tenant::forget();
            }
        }
    }

    /**
     * The tenant following the path of a well-known URL kept at the root of
     * the site ("/.well-known/oauth-protected-resource/acme/mcp"): such a URL
     * describes a resource of that tenant (RFC 8414, RFC 9728).
     */
    protected function tenantOfWellKnownPath(Request $request): ?string
    {
        $segments = explode('/', trim($request->decodedPath(), '/'));

        if ($segments[0] !== '.well-known' || ! isset($segments[2])) {
            return null;
        }

        return Tenant::isValid($segments[2]) && Tenant::exists($segments[2]) ? $segments[2] : null;
    }

    /**
     * The request stays in its tenant once its response is ready, as the app
     * without tenants stays on its database: the listeners of the end of the
     * request (RequestHandled: Telescope records the request there, models of
     * the view included) and the global middleware read its data. The tenant
     * is left once the request has been terminated.
     */
    protected function stayUntilTerminated(Request $request): void
    {
        $request->attributes->set(self::AFTER_RESPONSE, 'pending');

        static::$active = $request;
    }

    /**
     * A request handled without being terminated (by a test calling the
     * kernel without terminate(), for instance) would leave its tenant to the
     * next one: leave it when the next request is routed.
     */
    public static function leaveTenantOfUnterminatedRequest(Request $request): void
    {
        $previous = static::$active;

        if ($previous === null || $previous === $request) {
            return;
        }

        static::$active = null;

        if ($previous->attributes->get(self::AFTER_RESPONSE) === 'pending') {
            $previous->attributes->set(self::AFTER_RESPONSE, false);

            Tenant::forget();
            Tenant::flushSessionState();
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

            // With what the request configured in it.
            Tenant::resume($tenant);

            try {
                return $callback();
            } finally {
                $previous === null ? Tenant::forget() : Tenant::resume($previous);
            }
        });

        return $response;
    }

    /**
     * Once the response has been sent, drop what was bound to the tenant (its
     * URLs, the session store) so it never carries over to the next request
     * handled by the same process. URL defaults are the app's: left alone.
     */
    public function terminate(Request $request, Response $response): void
    {
        $tenant = $request->attributes->get(self::TENANT);

        if (! is_string($tenant)) {
            Tenant::flushSessionState();

            return;
        }

        $this->urlGenerator()?->useRequestTenant(null);

        if (! $this->stayForWorkAfterResponse($request, $tenant)) {
            Tenant::flushSessionState();
        }
    }

    /**
     * Run what the request left for after its response in its tenant, as the
     * app without tenants would: callbacks of defer(), jobs dispatched after
     * the response, the terminate() of the other middleware. They run after
     * this one (route middleware first, then the global ones such as the one
     * running the deferred callbacks, then the app's terminating callbacks,
     * where jobs dispatched after the response wait): leave the tenant in a
     * terminating callback, registered after theirs.
     */
    protected function stayForWorkAfterResponse(Request $request, string $tenant): bool
    {
        if (static::$active === $request) {
            static::$active = null;
        }

        $stayed = $request->attributes->get(self::AFTER_RESPONSE) === 'pending';
        $request->attributes->set(self::AFTER_RESPONSE, false);

        if ($stayed && Tenant::current() === $tenant) {
            // Gone if the request deleted it.
            if (! Tenant::exists($tenant)) {
                Tenant::forget();

                return false;
            }
        } elseif (Tenant::current() !== null || ! Tenant::exists($tenant)) {
            return false;
        } else {
            // Left by the request (an exception went through this middleware).
            // Its listeners already ran when it was identified: it comes back
            // with the configuration the request left it with.
            Tenant::resume($tenant);
        }

        $request->attributes->set(self::AFTER_RESPONSE, true);

        // The app keeps its terminating callbacks: run this one only once.
        app()->terminating(function () use ($request) {
            if ($request->attributes->get(self::AFTER_RESPONSE) === true) {
                $request->attributes->set(self::AFTER_RESPONSE, false);

                Tenant::forget();
                Tenant::flushSessionState();
            }
        });

        return true;
    }

    protected function urlGenerator(): ?TenantUrlGenerator
    {
        $url = URL::getFacadeRoot();

        return $url instanceof TenantUrlGenerator ? $url : null;
    }
}
