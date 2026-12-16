<?php

namespace Bit16\EasyMultitenancy\Frontend;

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Http\Controllers\CentralHomeController;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the frontend of a tenant page needs to stay in its tenant, added only
 * for the packages that need it:
 *
 * - laravel/wayfinder: a meta tag with the tenant, read by the generated
 *   routes to prefix their URLs (see WayfinderIntegration);
 * - the scripts of the page (single page apps, laravel/passkeys): a small
 *   script sending the fixed paths they call ("/api/users") to the tenant,
 *   and giving the routers reading the <base> of the document the tenant as
 *   the start of the app (resources/js/tenant-paths.js);
 * - Echo on Pusher or Reverb: the channels of the tenant (echo-channels.js).
 */
class TenantPage
{
    /**
     * The request attribute telling that the SSR gateway of the package
     * rendered the page (see TenantSsrGateway).
     */
    public const SSR_RENDERED = 'easy-multitenancy.ssr-rendered';

    /**
     * The scripts of resources/js, once read.
     *
     * @var array<string, string>
     */
    protected static array $scripts = [];

    /**
     * The fixed paths the JavaScript client of laravel/passkeys calls.
     */
    protected const PASSKEY_PATHS = ['/passkeys/login/options', '/passkeys/login', '/passkeys/confirm/options', '/passkeys/confirm', '/user/passkeys/options', '/user/passkeys'];

    /**
     * Whether a page rendered without the SSR gateway was logged.
     */
    protected static bool $warned = false;

    public function decorate(Request $request, Response $response, string $tenant): Response
    {
        if (! $this->isPage($response)) {
            return $response;
        }

        $sent = (string) $response->getContent();
        $content = $this->withTenantRendered($request, $sent, $tenant);
        $head = preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $content, $match) === 1 ? $match[1] : '';

        // Each one once: the layout may have the meta tag (a frontend reading
        // the tenant), or the page be decorated already.
        $tags = '';

        if (app()->providerIsLoaded('Laravel\Wayfinder\WayfinderServiceProvider') && ! str_contains($head, 'name="'.WayfinderIntegration::META.'"')) {
            $tags .= '<meta name="'.WayfinderIntegration::META.'" content="'.e($tenant).'">';
        }

        if (! $this->hasScript($head, 'tenant-paths') && ($paths = $this->tenantPaths()) !== null) {
            $tags .= $this->script('tenant-paths', [$tenant, rtrim($request->getBasePath(), '/'), $paths]);
        }

        if (($key = $this->broadcastingKey()) !== null && ! $this->hasScript($head, 'echo-channels')) {
            $tags .= $this->script('echo-channels', [$tenant, rtrim($request->getBasePath(), '/'), $key, TenantBroadcaster::prefix(''), TenantBroadcaster::authorizationPaths()]);
        }

        if ($tags !== '') {
            // First in the head, before the scripts of the page.
            $content = preg_replace('/<head\b[^>]*>/i', '$0'.str_replace(['\\', '$'], ['\\\\', '\\$'], $tags), $content, 1) ?? $content;
        }

        if ($content !== $sent) {
            // Keep what the response was made from (the view, whose data the
            // assertions of tests read, as Inertia's assertInertia() does):
            // only the HTML sent changes.
            $original = $response instanceof IlluminateResponse ? $response->original : null;

            $response->setContent($content);

            if ($response instanceof IlluminateResponse) {
                $response->original = $original;
            }
        }

        return $response;
    }

    /**
     * The tenant in the links of a page rendered on the server without the
     * SSR gateway of the package (another Inertia version, or a gateway of
     * the app), where the generated routes wrote a placeholder for it.
     */
    protected function withTenantRendered(Request $request, string $content, string $tenant): string
    {
        $placeholder = WayfinderIntegration::SSR_PLACEHOLDER;

        if ($request->attributes->get(self::SSR_RENDERED) === true || ! str_contains($content, '/'.$placeholder)) {
            return $content;
        }

        if (! static::$warned) {
            static::$warned = true;

            Log::warning('easy-multitenancy: a tenant page was rendered on the server (Inertia server-side rendering) without the SSR gateway of the package, which this Inertia version or a gateway of the app replaces. The tenant was put in its links, but the page URL seen during rendering keeps the tenant: the active state of links may differ until the page is hydrated.', [
                'tenant' => $tenant,
                'url' => $request->fullUrl(),
            ]);
        }

        return (string) preg_replace('#(?<=/)'.preg_quote($placeholder, '#').'(?=[/?\#"\'\\\\<\s]|$)#', $tenant, $content);
    }

    protected function hasScript(string $head, string $name): bool
    {
        return str_contains($head, 'data-easy-multitenancy="'.$name.'"');
    }

    protected function isPage(Response $response): bool
    {
        return ! $response instanceof StreamedResponse
            && ! $response instanceof BinaryFileResponse
            && ! $response->isRedirection()
            && str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html')
            && ! $response->headers->has('X-Inertia');
    }

    /**
     * The paths the script of tenant pages sends to the tenant: with "all",
     * the paths of the site without the tenant starting like a tenant route
     * ("segments": their first segments, null when a route of the tenant
     * starts with a parameter), but the central routes and the files of
     * public/ starting like them ("exact", "prefixes"); and the fixed paths
     * of the passkeys client ("always"). Null when there is nothing to send.
     *
     * @return array{all: bool, always: array<int, string>, segments: array<int, string>|null, exact: array<int, string>, prefixes: array<int, string>}|null
     */
    protected function tenantPaths(): ?array
    {
        $all = (bool) config('easy-multitenancy.frontend.tenant_paths', true);
        $always = app()->providerIsLoaded('Laravel\Passkeys\PasskeysServiceProvider') ? self::PASSKEY_PATHS : [];

        if (! $all && $always === []) {
            return null;
        }

        $exact = $prefixes = $segments = [];

        if ($all) {
            [$central, $segments] = $this->routeUris();

            foreach ($central as $uri) {
                $path = '/'.ltrim($uri, '/');
                $parameter = strpos($path, '{');

                if ($parameter === false) {
                    $exact[] = $path;
                } elseif ($parameter > 1) {
                    // A central route answering every path ("{page}") would
                    // keep every path out of the tenant: left out.
                    $prefixes[] = substr($path, 0, $parameter);
                }
            }

            // The web server serves the files of public/ before the app.
            foreach (is_dir(public_path()) ? (scandir(public_path()) ?: []) : [] as $name) {
                if (str_starts_with($name, '.') || $name === 'index.php') {
                    continue;
                }

                if (is_dir(public_path($name))) {
                    $prefixes[] = '/'.rawurlencode($name).'/';
                } else {
                    $exact[] = '/'.rawurlencode($name);
                }
            }
        }

        return [
            'all' => $all,
            'always' => $always,
            'segments' => $segments,
            'exact' => $this->startingLikeTheTenant(array_unique($exact), $segments),
            'prefixes' => $this->startingLikeTheTenant(array_unique($prefixes), $segments, prefixes: true),
        ];
    }

    /**
     * The paths a path of the tenant may start like: the others stay where
     * they are anyway, and every visitor of a tenant page would read them
     * (central paths kept out of sight, stray files of public/).
     *
     * @param  array<int, string>  $paths
     * @param  array<int, string>|null  $segments
     * @return array<int, string>
     */
    protected function startingLikeTheTenant(array $paths, ?array $segments, bool $prefixes = false): array
    {
        if ($segments === null) {
            return array_values($paths);
        }

        return array_values(array_filter($paths, function (string $path) use ($segments, $prefixes) {
            $parts = explode('/', ltrim($path, '/'));
            $first = rawurldecode($parts[0]);

            // A prefix ending inside its first segment ("/files-" for
            // "files-{id}") is the start of a segment.
            $partial = $prefixes && count($parts) === 1;

            foreach ($segments as $segment) {
                if ($segment === $first || ($partial && str_starts_with($segment, $first))) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * The URIs of the central routes, but for the tenant picker at "/" (the
     * app's own "/" is the root page of each tenant), and the first segments
     * of the routes of tenants below the tenant ("" for its root page; null
     * when one starts with a parameter, as "{company}/customer").
     *
     * @return array{0: array<int, string>, 1: array<int, string>|null}
     */
    protected function routeUris(): array
    {
        $central = [];
        $segments = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $parameter = TenantParameter::of($route);

            if ($parameter === null) {
                if (! str_starts_with($route->getActionName(), CentralHomeController::class.'@')) {
                    $central[] = $route->uri();
                }

                continue;
            }

            // The tenant segment is the first one of the routes the package
            // prefixes; other tenant routes are left out.
            if ($segments === null || ! str_starts_with(ltrim($route->uri(), '/'), '{'.$parameter.'}')) {
                continue;
            }

            $first = explode('/', (string) TenantParameter::uriWithout($route))[0];

            if (str_starts_with($first, '{')) {
                $segments = null;
            } else {
                $segments[$first] = true;
            }
        }

        return [$central, $segments === null ? null : array_map('strval', array_keys($segments))];
    }

    /**
     * The key of the Pusher or Reverb connection the app broadcasts with,
     * whose channels the script of tenant pages renames for Echo; null when
     * the channels are not renamed.
     */
    protected function broadcastingKey(): ?string
    {
        if (! config('easy-multitenancy.broadcasting.echo_script', true)) {
            return null;
        }

        $connection = config('broadcasting.connections.'.config('broadcasting.default'));

        if (! is_array($connection) || ! in_array($connection['driver'] ?? null, ['pusher', 'reverb'], true)) {
            return null;
        }

        return is_string($connection['key'] ?? null) && $connection['key'] !== '' ? $connection['key'] : null;
    }

    /**
     * An inline script of resources/js, called with the given arguments.
     *
     * @param  array<int, mixed>  $arguments
     */
    protected function script(string $name, array $arguments): string
    {
        static::$scripts[$name] ??= trim((string) file_get_contents(__DIR__.'/../../resources/js/'.$name.'.js'));

        $arguments = json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $nonce = Vite::cspNonce();

        return '<script'.($nonce ? ' nonce="'.e($nonce).'"' : '').' data-easy-multitenancy="'.$name.'">'
            .static::$scripts[$name].'(window, '.substr((string) $arguments, 1, -1).');'
            .'</script>';
    }
}
