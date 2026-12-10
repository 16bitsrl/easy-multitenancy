<?php

namespace Bit16\EasyMultitenancy;

use Bit16\EasyMultitenancy\Http\Controllers\CentralHomeController;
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

    /** @return array<string, mixed> */
    public function getDefaultParameters()
    {
        $defaults = parent::getDefaultParameters();

        $parameter = $this->tenantParameter();
        $tenant = app('tenant')->current();

        if ($tenant && ! isset($defaults[$parameter])) {
            $defaults[$parameter] = $tenant;
        }

        return $defaults;
    }

    public function toRoute($route, $parameters, $absolute)
    {
        // Central routes are never tenant-scoped.
        if ($route->getAction('central') === true) {
            return parent::toRoute($route, $parameters, $absolute);
        }

        $parameters = is_array($parameters) ? $parameters : [$parameters];

        // A route with its own parameter named like the tenant one has the
        // tenant segment under another name.
        $parameter = TenantParameter::of($route) ?? $this->tenantParameter();
        $tenant = $this->resolveTenant($this->tenantParameter());
        $routeIsTenantScoped = str_contains($route->uri(), '{'.$parameter.'}');
        $excluded = $this->shouldExcludeRoute($route, $route->getName(), $route->uri());

        // Supply the tenant parameter for tenant-scoped routes when it wasn't
        // passed (e.g. Livewire calling toRoute() directly), or was passed
        // empty (Filament passes the tenant of its panel, null without tenancy).
        if ($tenant && $routeIsTenantScoped && ! $excluded && in_array($parameters[$parameter] ?? null, [null, ''], true)) {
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

        $url = $parameter === $this->tenantParameter()
            ? parent::toRoute($route, $parameters, $absolute)
            : $this->withoutTenantDefault(fn () => parent::toRoute($route, $parameters, $absolute));

        // Safety net: some packages (notably Livewire when routes are cached)
        // generate URLs from a route object captured before tenant prefixing
        // ran, so the route has no {tenant} segment. Prefix the resulting path.
        if ($tenant && ! $routeIsTenantScoped && ! $excluded && ! $this->isRelativeRedirect($route)) {
            $url = $this->prefixGeneratedUrl($url, $tenant);
        }

        return $url;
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
     * Generate a URL without the tenant as default of the parameter that bears
     * its name, which belongs to the route (it is "tenant" in Filament panels).
     *
     * @param  callable(): string  $generate
     */
    protected function withoutTenantDefault(callable $generate): string
    {
        $generator = $this->routeUrl();
        $defaults = $generator->defaultParameters;

        unset($generator->defaultParameters[$this->tenantParameter()]);

        try {
            return $generate();
        } finally {
            $generator->defaultParameters = $defaults;
        }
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
        $given = array_merge(array_keys($defaults), array_keys($parameters));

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
        $path = parent::toRoute($route, array_merge([$parameter => self::PICKER_PLACEHOLDER], $parameters), false);

        // Relative paths start with the path of the root URL ("/app" when the
        // app is published under a folder): the picker adds it back.
        $root = rtrim((string) parse_url($this->formatRoot($this->formatScheme()), PHP_URL_PATH), '/');

        if ($root !== '' && str_starts_with($path, $root)) {
            $path = substr($path, strlen($root));
        }

        $rest = substr($path, strlen('/'.self::PICKER_PLACEHOLDER));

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
     * Resolve the active tenant from the request-time context, falling back to
     * the registered URL default so generation keeps working in the response
     * phase (after the tenant has been forgotten).
     */
    protected function resolveTenant(string $parameter): ?string
    {
        return app('tenant')->current()
            ?? (parent::getDefaultParameters()[$parameter] ?? null);
    }

    /**
     * Insert the tenant segment into an already generated URL's path when it is
     * missing, leaving the scheme/host (for absolute URLs) untouched.
     */
    protected function prefixGeneratedUrl(string $url, string $tenant): string
    {
        $root = '';
        $path = $url;

        if (preg_match('#^(https?://[^/]+)(/.*)?$#i', $url, $matches)) {
            $root = $matches[1];
            $path = $matches[2] ?? '/';
        } elseif (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        $segment = '/'.$tenant;

        if ($path === $segment || str_starts_with($path, $segment.'/')) {
            return $url;
        }

        return $root.$segment.($path === '/' ? '' : $path);
    }
}
