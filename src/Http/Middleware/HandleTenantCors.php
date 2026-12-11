<?php

namespace Bit16\EasyMultitenancy\Http\Middleware;

use Bit16\EasyMultitenancy\Http\TenantPaths;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;

/**
 * Laravel's CORS middleware, with the paths of config/cors.php ("api/*",
 * "sanctum/csrf-cookie") also under the segment of a tenant: the API of
 * acme is at "acme/api/...". Compared before any route is known.
 */
class HandleTenantCors extends HandleCors
{
    protected function hasMatchingPath(Request $request): bool
    {
        if (parent::hasMatchingPath($request)) {
            return true;
        }

        $paths = TenantPaths::under($request, $this->getPathsByHost($request->getHost()));

        return $paths !== [] && $request->is(...$paths);
    }
}
