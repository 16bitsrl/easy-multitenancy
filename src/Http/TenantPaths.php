<?php

namespace Bit16\EasyMultitenancy\Http;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Http\Request;

/**
 * The paths an app compares with the path of the request (config/cors.php,
 * the exceptions of the CSRF check), written for the app without tenants:
 * "api/*". In a tenant the path starts with the tenant ("acme/api/users").
 * Each path also holds right after the first segment, when that segment is a
 * tenant: "acme/api/*", never "docs/api/*" nor "*\/api/*".
 */
class TenantPaths
{
    /**
     * The paths under the tenant of the request, none outside tenants.
     *
     * @param  array<mixed>  $paths
     * @return array<int, string>
     */
    public static function under(Request $request, array $paths): array
    {
        $tenant = static::tenantOf($request);

        if ($tenant === null) {
            return [];
        }

        $variants = [];

        foreach ($paths as $path) {
            // Full URLs are compared with the URL of the request: left as
            // they are.
            if (! is_string($path) || str_contains($path, '://')) {
                continue;
            }

            $path = trim($path, '/');
            $variants[] = $path === '' ? $tenant : $tenant.'/'.$path;
        }

        return $variants;
    }

    /**
     * A copy of the request with the path it has in the app without tenants
     * ("api/users" for "acme/api/users"), or null outside tenants.
     */
    public static function withoutTenant(Request $request): ?Request
    {
        $tenant = static::tenantOf($request);

        if ($tenant === null) {
            return null;
        }

        $path = substr($request->getPathInfo(), strlen('/'.rawurlencode($tenant))) ?: '/';
        $query = $request->server->get('QUERY_STRING');

        return $request->duplicate(server: [
            ...$request->server->all(),
            'REQUEST_URI' => $request->getBaseUrl().$path.(is_string($query) && $query !== '' ? '?'.$query : ''),
        ]);
    }

    /**
     * The tenant of the first segment of the path, if it is one.
     */
    public static function tenantOf(Request $request): ?string
    {
        $first = explode('/', trim($request->decodedPath(), '/'))[0];

        return $first !== '' && Tenant::isValid($first) && Tenant::exists($first) ? $first : null;
    }
}
