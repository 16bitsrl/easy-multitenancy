<?php

namespace Bit16\EasyMultitenancy\Routing;

use Bit16\EasyMultitenancy\Middleware\IdentifyTenant;
use Illuminate\Routing\Route;

/**
 * The name of the tenant parameter of routes.
 *
 * Routes take the tenant segment under the configured name ("tenant"), unless
 * they already have a parameter of that name, such as the panels of Filament
 * with tenancy ("app/{tenant}/settings"): there the route keeps its own
 * parameter and the tenant segment takes the name with a leading underscore
 * ("{_tenant}/app/{tenant}/settings"). Prefixed routes record the name they use.
 */
final class TenantParameter
{
    /**
     * The route action key holding the tenant parameter of a prefixed route.
     */
    public const ACTION_KEY = 'tenant_parameter';

    /**
     * The configured name of the tenant parameter.
     */
    public static function name(): string
    {
        return (string) config('easy-multitenancy.routes.parameter', 'tenant');
    }

    /**
     * The name the tenant segment takes when prefixing the route: the
     * configured one, unless the route already has a parameter of that name.
     */
    public static function forPrefixing(Route $route): string
    {
        // Read from the URI: the route caches its parameter names once read.
        preg_match_all('/\{(\w+)\??\}/', $route->getDomain().$route->uri(), $matches);

        $name = self::name();

        while (in_array($name, $matches[1], true)) {
            $name = '_'.$name;
        }

        return $name;
    }

    /**
     * The tenant parameter of a tenant route (its first segment), or null for
     * the other routes.
     */
    public static function of(Route $route): ?string
    {
        $recorded = $route->getAction(self::ACTION_KEY);
        $name = is_string($recorded) ? $recorded : self::name();
        $placeholder = '{'.$name.'}';
        $uri = ltrim($route->uri(), '/');

        if ($uri !== $placeholder && ! str_starts_with($uri, $placeholder.'/')) {
            return null;
        }

        // A route starting with the configured placeholder is a tenant route
        // when it was prefixed, or declared with the tenant middleware. Other
        // ones (a panel of another package at the root) have their own.
        $middleware = (array) $route->getAction('middleware');

        if (is_string($recorded) || in_array('tenant', $middleware, true) || in_array(IdentifyTenant::class, $middleware, true)) {
            return $name;
        }

        return null;
    }

    /**
     * The URI of a tenant route without its tenant segment ("" for the root
     * of the tenant), or null for the other routes.
     */
    public static function uriWithout(Route $route): ?string
    {
        $parameter = self::of($route);

        if ($parameter === null) {
            return null;
        }

        $uri = ltrim($route->uri(), '/');

        return $uri === '{'.$parameter.'}' ? '' : substr($uri, strlen($parameter) + 3);
    }
}
