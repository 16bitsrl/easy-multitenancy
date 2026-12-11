<?php

namespace Bit16\EasyMultitenancy;

use Bit16\EasyMultitenancy\Http\Controllers\CentralHomeController;
use Bit16\EasyMultitenancy\Http\Controllers\CentralLivewireUpdateController;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Traits\ChecksRouteExclusions;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Routing\UrlGenerator;

class TenantUrlGenerator extends UrlGenerator
{
    use ChecksRouteExclusions;

    /**
     * Path patterns of central routes, built lazily from the route collection.
     *
     * @var array<int, string>|null
     */
    protected ?array $centralPathPatterns = null;

    /**
     * Stands in for the tenant while building the path of a tenant page
     * linked from outside tenants.
     */
    protected const PICKER_PLACEHOLDER = 'tenant-placeholder';

    public function to($path, $extra = [], $secure = null)
    {
        $tenant = app('tenant')->current();

        if ($tenant && ! $this->isValidUrl($path) && ! $this->isZiggyRoot($path)) {
            $normalizedPath = ltrim($path, '/');
            $firstSegment = explode('/', ltrim($this->parseUriPath($normalizedPath), '/'))[0];

            if ($firstSegment !== $tenant
                && ! $this->shouldExcludeRoute(null, null, $normalizedPath)
                && ! $this->isCentralPath($normalizedPath)) {
                $path = '/'.$tenant.'/'.$normalizedPath;
            }
        }

        return parent::to($path, $extra, $secure);
    }

    /**
     * Ziggy (tightenco/ziggy) takes url('/') as the root of the URLs it builds
     * in the browser, from route URIs that already have the tenant segment
     * (filled from the URL defaults): in a tenant it must be the root of the
     * site, not the tenant root, or its URLs have the tenant twice.
     */
    protected function isZiggyRoot(string $path): bool
    {
        if (trim($path, '/') !== '' || ! class_exists('Tighten\Ziggy\Ziggy', false)) {
            return false;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4) as $frame) {
            if (($frame['class'] ?? null) === 'Tighten\Ziggy\Ziggy') {
                return true;
            }
        }

        return false;
    }

    /**
     * The tenant of the request being handled. It is left before the response
     * goes back through the outer middleware (Livewire injects its update URL
     * there): URLs generated then still belong to it. Kept here, not as a URL
     * default: the default of the "tenant" parameter is the app's own (a panel
     * of Filament with tenancy fills its "{tenant}" with it).
     */
    protected ?string $requestTenant = null;

    /**
     * @internal Set by the tenant middleware for the response phase.
     */
    public function useRequestTenant(?string $tenant): void
    {
        $this->requestTenant = $tenant;
    }

    /** @return array<string, mixed> */
    public function getDefaultParameters()
    {
        $defaults = parent::getDefaultParameters();

        $parameter = $this->tenantParameter();
        $tenant = $this->resolveTenant();

        if ($tenant && ! isset($defaults[$parameter])) {
            $defaults[$parameter] = $tenant;
        }

        return $defaults;
    }

    public function toRoute($route, $parameters, $absolute)
    {
        $route = $this->livewireUpdateRouteOfContext($route);

        // Central routes are never tenant-scoped.
        if ($route->getAction('central') === true) {
            return parent::toRoute($route, $parameters, $absolute);
        }

        $parameters = is_array($parameters) ? $parameters : [$parameters];

        // A route with its own parameter named like the tenant one has the
        // tenant segment under another name.
        $parameter = TenantParameter::of($route) ?? $this->tenantParameter();
        $tenant = $this->resolveTenant();
        $routeIsTenantScoped = str_contains($route->uri(), '{'.$parameter.'}');
        $excluded = $this->shouldExcludeRoute($route, $route->getName(), $route->uri());

        // Given empty, the tenant is not given (Filament passes the tenant of
        // its panel, null without tenancy).
        if (array_key_exists($parameter, $parameters) && in_array($parameters[$parameter], [null, ''], true)) {
            unset($parameters[$parameter]);
        }

        // Supply the tenant parameter for tenant-scoped routes when it wasn't
        // passed (e.g. Livewire calling toRoute() directly), even
        // positionally ("route('dashboard', 'acme')").
        if ($tenant && $routeIsTenantScoped && ! $excluded && ! isset($parameters[$parameter])
            && ! $this->givesTenantPositionally($route, $parameters, $parameter)) {
            $parameters = array_merge($parameters, [$parameter => $tenant]);
        }

        // Outside tenants a tenant page cannot be linked directly (a central
        // page such as a welcome page or a well-known URL linking "login"):
        // link the tenant picker, which continues to the page once a tenant
        // is chosen.
        if (! $tenant && ! $excluded && $this->linksThroughTenantPicker($route, $parameters)
            && ($picker = $this->routes->getByAction(CentralHomeController::class.'@show'))) {
            return parent::toRoute($picker, ['to' => $this->pathInTenant($route, $parameters)], $absolute);
        }

        $url = parent::toRoute($route, $parameters, $absolute);

        // Safety net: some packages (notably Livewire when routes are cached)
        // generate URLs from a route object captured before tenant prefixing
        // ran, so the route has no {tenant} segment. Prefix the resulting path.
        // Route::redirect() builds such a route for its destination, which may
        // be relative to the page, or a central page.
        if ($tenant && ! $routeIsTenantScoped && ! $excluded
            && ! $this->isRelativeRedirect($route) && ! $this->isCentralPath($route->uri())) {
            $url = $this->prefixGeneratedUrl($url, $tenant, $absolute);
        }

        return $url;
    }

    /**
     * The endpoints of Livewire (updates, file uploads and their previews)
     * are tenant routes: outside tenants (a page of a central route) the URL
     * of their central copy is given instead, and the other way around.
     */
    protected function livewireUpdateRouteOfContext(Route $route): Route
    {
        $name = (string) $route->getName();
        $copies = [CentralLivewireUpdateController::ROUTE => 'livewire.update', ...array_flip(CentralLivewireUpdateController::FILE_ROUTES)];
        $central = isset($copies[$name]);
        $endpoint = $copies[$name] ?? (str_ends_with($name, 'livewire.update') ? 'livewire.update' : (isset(CentralLivewireUpdateController::FILE_ROUTES[$name]) ? $name : null));

        if ($endpoint === null) {
            return $route;
        }

        $tenant = $this->resolveTenant();

        if (! $central && $tenant === null && TenantParameter::of($route) !== null) {
            $copy = $endpoint === 'livewire.update' ? CentralLivewireUpdateController::ROUTE : CentralLivewireUpdateController::FILE_ROUTES[$endpoint];

            return $this->routes->getByName($copy) ?? $route;
        }

        // With routes cached Livewire keeps the update route it registered
        // while booting, before the cached routes replaced it: it has no
        // tenant segment. The endpoint of the app (Livewire::setUpdateRoute())
        // comes before Livewire's default one, as for Livewire.
        if ($tenant !== null && ($central || TenantParameter::of($route) === null)) {
            $found = null;

            foreach ($this->routes->getRoutes() as $candidate) {
                $candidateName = (string) $candidate->getName();

                if (TenantParameter::of($candidate) === null
                    || ($endpoint === 'livewire.update' ? ! str_ends_with($candidateName, 'livewire.update') : $candidateName !== $endpoint)) {
                    continue;
                }

                if ($candidateName === $name || ($found === null || $found->getName() === 'default-livewire.update')) {
                    $found = $candidate;
                }

                if ($candidateName === $name) {
                    break;
                }
            }

            return $found ?? $route;
        }

        return $route;
    }

    /**
     * The destination of Route::redirect() given relative to the page ("login",
     * or another site): the browser resolves it from the tenant page.
     */
    protected function isRelativeRedirect(Route $route): bool
    {
        if ($route->getName() !== 'laravel_route_redirect_destination') {
            return false;
        }

        // The route drops the leading "/": read the destination as declared.
        $redirect = $this->request->route();
        $destination = $redirect instanceof Route ? $redirect->parameter('destination') : null;

        return is_string($destination) && ! str_starts_with($destination, '/');
    }

    /**
     * Whether the tenant is among the parameters given by position: they are
     * more than the other parameters of the route left to fill, and fill the
     * route's parameters in order, the tenant first ("route('legacy',
     * ['acme', 5])"). Fewer leave the tenant out ("route('legacy', [5])").
     *
     * @param  array<int|string, mixed>  $parameters
     */
    protected function givesTenantPositionally(Route $route, array $parameters, string $parameter): bool
    {
        $positional = count(array_filter(array_keys($parameters), 'is_int'));

        if ($positional === 0) {
            return false;
        }

        $others = array_diff($route->parameterNames(), [$parameter]);
        $named = array_merge(array_keys(array_filter(parent::getDefaultParameters(), fn ($value) => $value !== null)), array_keys($parameters));

        return $positional > count(array_diff($others, $named));
    }

    /**
     * Whether a link to a route generated outside tenants goes through the
     * tenant picker: a page (forms and endpoints still need the tenant, and so
     * do signed URLs, whose signature covers the final URL) whose tenant is
     * the first segment of its path on this host, as the picker continues to
     * "/{tenant}/...", and that was not given its tenant, even positionally.
     *
     * @param  array<int|string, mixed>  $parameters
     */
    protected function linksThroughTenantPicker(Route $route, array $parameters): bool
    {
        $parameter = TenantParameter::of($route);

        return $parameter !== null
            && $route->getDomain() === null
            && in_array('GET', $route->methods(), true)
            && ! isset($parameters[$parameter])
            && ! isset($parameters['signature'])
            && ! $this->fillsEveryRequiredParameter($route, $parameters);
    }

    /**
     * Whether the given parameters, with the default ones, fill every required
     * parameter of the route. Unnamed parameters fill the remaining ones in
     * order, the tenant first.
     *
     * @param  array<int|string, mixed>  $parameters
     */
    protected function fillsEveryRequiredParameter(Route $route, array $parameters): bool
    {
        $required = array_diff($route->parameterNames(), array_keys($route->getOptionalParameterNames()));
        $defaults = array_filter(parent::getDefaultParameters(), fn ($value) => $value !== null);
        $given = array_merge(array_keys($defaults), array_keys(array_filter($parameters, fn ($value) => ! in_array($value, [null, ''], true))));

        $named = count(array_intersect($required, array_filter($given, 'is_string')));
        $positional = count(array_filter(array_keys($parameters), 'is_int'));

        return $named + $positional >= count($required);
    }

    /**
     * The path of a tenant page inside any tenant ("/dashboard?tab=1"), for
     * the tenant picker to continue to.
     *
     * @param  array<int|string, mixed>  $parameters
     */
    protected function pathInTenant(Route $route, array $parameters): string
    {
        $parameter = TenantParameter::of($route) ?? $this->tenantParameter();
        $path = parent::toRoute($route, array_merge($parameters, [$parameter => self::PICKER_PLACEHOLDER]), false);

        // What follows the placeholder: relative paths may start with the path
        // of a forced root URL ("/app"), which the picker adds back.
        $placeholder = '/'.self::PICKER_PLACEHOLDER;
        $rest = substr($path, (int) strpos($path, $placeholder) + strlen($placeholder));

        return '/'.ltrim($rest, '/');
    }

    public function setRoutes(RouteCollectionInterface $routes)
    {
        $this->centralPathPatterns = null;

        return parent::setRoutes($routes);
    }

    protected function tenantParameter(): string
    {
        return TenantParameter::name();
    }

    /**
     * Whether a path points at a route registered via Tenant::centralRoutes().
     * The root path is left out: inside a tenant, url('/') is the tenant home.
     */
    protected function isCentralPath(string $path): bool
    {
        $path = trim($this->parseUriPath($path), '/');

        if ($path === '') {
            return false;
        }

        if ($this->centralPathPatterns === null) {
            $this->centralPathPatterns = [];

            foreach ($this->routes->getRoutes() as $route) {
                $uri = trim($route->uri(), '/');

                if ($route->getAction('central') === true && $uri !== '') {
                    $this->centralPathPatterns[] = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($uri, '#')).'$#';
                }
            }
        }

        foreach ($this->centralPathPatterns as $pattern) {
            if (preg_match($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The active tenant, or the one of the request in its response phase
     * (once the tenant has been left).
     */
    protected function resolveTenant(): ?string
    {
        return app('tenant')->current() ?? $this->requestTenant;
    }

    /**
     * Insert the tenant segment into an already generated URL's path when it is
     * missing, leaving the scheme/host (for absolute URLs) untouched.
     */
    protected function prefixGeneratedUrl(string $url, string $tenant, bool $absolute): string
    {
        $root = '';
        $path = $url;

        if (preg_match('#^(https?://[^/]+)(/.*)?$#i', $url, $matches)) {
            $root = $matches[1];
            $path = $matches[2] ?? '/';
        } elseif (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        // The tenant goes after the path of the root URL (a folder, a forced
        // root URL), which relative paths keep unless it is the request's own.
        $base = rtrim((string) parse_url($this->formatRoot($this->formatScheme()), PHP_URL_PATH), '/');

        if (! $absolute && ($requestBase = $this->request->getBaseUrl()) !== '' && str_starts_with($base, $requestBase)) {
            $base = substr($base, strlen($requestBase));
        }

        if ($base !== '' && ($path === $base || str_starts_with($path, $base.'/'))) {
            $root .= $base;
            $path = substr($path, strlen($base)) ?: '/';
        }

        $segment = '/'.$tenant;

        if ($path === $segment || str_starts_with($path, $segment.'/')) {
            return $url;
        }

        return $root.$segment.($path === '/' ? '' : $path);
    }
}
