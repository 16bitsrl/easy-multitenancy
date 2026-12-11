<?php

namespace Bit16\EasyMultitenancy\Http;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Http\Controllers\CentralHomeController;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Turns some "not found" answers into what the app meant. An app writes some
 * links as fixed paths instead of url() ("/dashboard" in a Blade component,
 * "sw.js" added by the frontend to url('/')):
 *
 * - a GET of a tenant page without the tenant goes to that page in the tenant
 *   of the page that linked it (the Referer, on this site), or, for a page
 *   opened in the browser, to the tenant picker, which continues to it once
 *   a tenant is chosen;
 * - a static file of the frontend in public/ asked under the segment of a
 *   tenant ("/acme/sw.js") is served as the web server serves it at the root.
 *   Service workers cannot be redirected, and are scoped to the tenant this
 *   way. Only the files of the frontend (scripts, styles, images, fonts,
 *   manifests), inside public/ or a storage link of the app, outside hidden
 *   files and folders and folders with rules of their own (.htaccess).
 *
 * Other requests (forms, central pages, pages inside a tenant, API endpoints
 * asked without a tenant page calling them) keep their 404. An Inertia visit
 * sent to the picker loads it in full (409 with X-Inertia-Location); one
 * continuing in the tenant of its page stays a visit. A catch-all route of a
 * tenant (a single page app) gets the files of public/ under the tenant
 * segment before its action runs.
 */
class TenantPathRecovery
{
    /**
     * The files of the frontend, by extension, with the type they are sent
     * with (guessed from the content, a script would be "text/plain", which
     * browsers refuse for a service worker or a module).
     */
    protected const TYPES = [
        'js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'map' => 'application/json',
        'json' => 'application/json', 'webmanifest' => 'application/manifest+json', 'txt' => 'text/plain', 'xml' => 'application/xml',
        'ico' => 'image/vnd.microsoft.icon', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'svg' => 'image/svg+xml', 'webp' => 'image/webp', 'avif' => 'image/avif',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf', 'wasm' => 'application/wasm',
    ];

    /**
     * The file of public/ a catch-all route of a tenant (a single page app
     * answering every path) is asked for: served before its action, as the
     * web server serves it at the root.
     */
    public function publicFileOfCatchAll(Request $request, Route $route, string $tenant): ?Response
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true) || ! $this->isCatchAll($route)) {
            return null;
        }

        [$first, $rest] = array_pad(explode('/', trim($request->path(), '/'), 2), 2, '');

        return $first === $tenant && $rest !== '' ? $this->publicFile($rest) : null;
    }

    public function recover(Request $request): ?Response
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return null;
        }

        $path = trim($request->path(), '/');
        [$first, $rest] = array_pad(explode('/', $path, 2), 2, '');

        // Inside a tenant, only past a catch-all of the app (a single page
        // app answering every path, and 404 to the files it does not know).
        if (($current = Tenant::current()) !== null) {
            $route = $request->route();

            return $first === $current && $rest !== '' && $route instanceof Route && $this->isCatchAll($route)
                ? $this->publicFile($rest)
                : null;
        }

        if (Tenant::isValid($first) && Tenant::exists($first)) {
            return $rest === '' ? null : $this->publicFile($rest);
        }

        // A central route answered 404 itself (a model not found).
        $route = $request->route();

        if ($path === '/' || $path === '' || ($route instanceof Route && TenantParameter::of($route) === null)) {
            return null;
        }

        $query = $request->getQueryString();
        $target = '/'.$path.($query !== null ? '?'.$query : '');

        if (($tenant = $this->tenantOfReferer($request)) !== null) {
            return $this->tenantPage($request, '/'.$tenant.'/'.$path) !== null ? redirect()->to(url('/'.$tenant.$target)) : null;
        }

        // An API client gets its 404: the picker is a page for people.
        $picker = $request->expectsJson() ? null : app('router')->getRoutes()->getByAction(CentralHomeController::class.'@show');
        $page = $picker !== null ? $this->tenantPage($request, '/tenant-placeholder/'.$path) : null;

        if ($page === null || $this->isApi($page)) {
            return null;
        }

        $url = url()->toRoute($picker, ['to' => $target], true);

        // An Inertia visit loads the picker in full, as Inertia::location()
        // does: it is not a page of the app's frontend.
        if ($request->headers->has('X-Inertia')) {
            return new Response('', 409, ['X-Inertia-Location' => $url]);
        }

        return redirect()->to($url);
    }

    /**
     * The tenant of the page the request comes from: the Referer, on this
     * site, under the app's base path.
     */
    protected function tenantOfReferer(Request $request): ?string
    {
        $referer = $request->headers->get('referer');

        if (! is_string($referer) || ($parts = parse_url($referer)) === false) {
            return null;
        }

        $origin = ($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (strcasecmp($origin, $request->getSchemeAndHttpHost()) !== 0) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        $base = $request->getBaseUrl();

        if ($base !== '') {
            // Another app of the site.
            if (! str_starts_with($path, $base.'/')) {
                return null;
            }

            $path = substr($path, strlen($base));
        }

        $tenant = explode('/', ltrim($path, '/'))[0];

        return Tenant::isValid($tenant) && Tenant::exists($tenant) ? $tenant : null;
    }

    /**
     * The page of a tenant a GET of the path reaches (not a catch-all), on
     * the host of the request (routes of a domain).
     */
    protected function tenantPage(Request $request, string $path): ?Route
    {
        try {
            $route = app('router')->getRoutes()->match(Request::create($request->getSchemeAndHttpHost().$request->getBaseUrl().$path, 'GET'));
        } catch (HttpException) {
            return null;
        }

        return TenantParameter::of($route) !== null && ! $this->isCatchAll($route) ? $route : null;
    }

    /**
     * An endpoint of the API, for programs rather than people.
     */
    protected function isApi(Route $route): bool
    {
        $parameter = (string) TenantParameter::of($route);
        $uri = (string) preg_replace('#^\{'.preg_quote($parameter, '#').'\}/?#', '', ltrim($route->uri(), '/'));

        return $uri === 'api' || str_starts_with($uri, 'api/') || in_array('api', (array) $route->getAction('middleware'), true);
    }

    /**
     * A route answering every path below it: a fallback, or a last
     * parameter allowed to hold slashes ("{any}" with ".*").
     */
    protected function isCatchAll(Route $route): bool
    {
        if ($route->isFallback) {
            return true;
        }

        if (! preg_match('#\{(\w+)\??\}$#', $route->uri(), $match) || ! isset($route->wheres[$match[1]])) {
            return false;
        }

        return @preg_match('#^(?:'.str_replace('#', '\#', (string) $route->wheres[$match[1]]).')$#', 'any/file.js') === 1;
    }

    protected function publicFile(string $path): ?Response
    {
        $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;

        if ($type === null) {
            return null;
        }

        // Hidden files and folders, "..", and what a system may read as a
        // separator or a stream.
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.') || strpbrk($segment, "\\:\0") !== false) {
                return null;
            }
        }

        $public = realpath(public_path());
        $file = realpath(public_path($path));

        if ($public === false || $file === false || ! is_file($file) || ! $this->isServedFrom($file, $public, $path)) {
            return null;
        }

        $response = new BinaryFileResponse($file);
        $response->headers->set('Content-Type', $type);

        return $response;
    }

    /**
     * Whether the file is in public/, or in a folder the app links there
     * (filesystems.links: public/storage), outside the folders with rules of
     * their own for the web server.
     */
    protected function isServedFrom(string $file, string $public, string $path): bool
    {
        $roots = [$public];

        foreach ((array) config('filesystems.links', []) as $link => $target) {
            if (is_string($link) && is_string($target) && ($linked = realpath($link)) !== false && str_starts_with($link, public_path().DIRECTORY_SEPARATOR)) {
                $roots[] = $linked;
            }
        }

        if (array_filter($roots, fn (string $root) => str_starts_with($file, $root.DIRECTORY_SEPARATOR)) === []) {
            return false;
        }

        // The folders of the path below public/, each of which may have its
        // own rules (Apache's .htaccess, IIS's web.config).
        $folder = public_path();

        foreach (array_slice(explode('/', $path), 0, -1) as $segment) {
            $folder .= DIRECTORY_SEPARATOR.$segment;

            if (is_file($folder.DIRECTORY_SEPARATOR.'.htaccess') || is_file($folder.DIRECTORY_SEPARATOR.'web.config')) {
                return false;
            }
        }

        return true;
    }
}
