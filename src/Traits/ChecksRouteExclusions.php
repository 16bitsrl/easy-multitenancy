<?php

namespace Bit16\EasyMultitenancy\Traits;

use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;

trait ChecksRouteExclusions
{
    protected function shouldExcludeRoute(?Route $route, ?string $name, ?string $uri): bool
    {
        $excludedRoutes = config('easy-multitenancy.routes.excluded_routes', []);

        return $this->isRouteExcluded($route, $name, $uri, $excludedRoutes, $this->excludedPatterns());
    }

    /**
     * The patterns of routes.excluded_patterns, and the path of Laravel
     * Pulse's dashboard when it is not the default one (PULSE_PATH).
     *
     * @return array<int, string>
     */
    protected function excludedPatterns(): array
    {
        $patterns = array_values(array_filter((array) config('easy-multitenancy.routes.excluded_patterns', []), 'is_string'));
        $pulse = config('pulse.path');

        if (is_string($pulse) && ($pulse = trim($pulse, '/')) !== '' && ! in_array($pulse, $patterns, true)) {
            $patterns[] = $pulse;
            $patterns[] = $pulse.'/*';
        }

        return $patterns;
    }

    /**
     * @param  array<int, string>  $excludedRoutes
     * @param  array<int, string>  $excludedPatterns
     */
    protected function isRouteExcluded(?Route $route, ?string $name, ?string $uri, array $excludedRoutes, array $excludedPatterns): bool
    {
        // A tenant route is never excluded. A route of the app starting with
        // its own "{tenant}" parameter is not one: it can be excluded. A path
        // given to url() is never a route URI with its placeholders.
        if ($route !== null && TenantParameter::of($route) !== null) {
            return false;
        }

        // Check if route name is explicitly excluded
        if ($name && in_array($name, $excludedRoutes)) {
            return true;
        }

        // Parse URI to strip query params and fragments for accurate pattern matching
        if ($uri) {
            $uri = $this->parseUriPath($uri);
        }

        // Check if route name or URI matches any excluded patterns
        foreach ($excludedPatterns as $pattern) {
            if ($name && Str::is($pattern, $name)) {
                return true;
            }
            if ($uri && Str::is($pattern, ltrim($uri, '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parse URI to extract only the path portion (strip query params and fragments).
     */
    protected function parseUriPath(string $uri): string
    {
        // Remove query string (everything after '?')
        if (($pos = strpos($uri, '?')) !== false) {
            $uri = substr($uri, 0, $pos);
        }

        // Remove fragment (everything after '#')
        if (($pos = strpos($uri, '#')) !== false) {
            $uri = substr($uri, 0, $pos);
        }

        return $uri;
    }
}
