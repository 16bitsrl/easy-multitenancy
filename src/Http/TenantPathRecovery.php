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
 * - a file of public/ asked under the segment of a tenant ("/acme/sw.js") is
 *   served as the web server serves it at the root. Service workers cannot be
 *   redirected, and are scoped to the tenant this way. PHP files and hidden
 *   files are never served.
 *
 * Other requests (forms, central pages, pages inside a tenant) keep their 404.
 * An Inertia visit sent to the picker loads it in full (409 with
 * X-Inertia-Location); one continuing in the tenant of its page stays a visit.
 * A catch-all route of a tenant (a single page app) answering 404 to a file of
 * public/ under the tenant segment gets the file too.
 */
class TenantPathRecovery
{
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

            return $first === $current && $rest !== '' && $route instanceof Route && $route->isFallback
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
            return $this->isTenantPage('/'.$tenant.'/'.$path) ? redirect()->to(url('/'.$tenant.$target)) : null;
        }

        // An API client gets its 404: the picker is a page for people.
        $picker = $request->expectsJson() ? null : app('router')->getRoutes()->getByAction(CentralHomeController::class.'@show');

        if ($picker === null || ! $this->isTenantPage('/tenant-placeholder/'.$path)) {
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

        if ($base !== '' && str_starts_with($path, $base.'/')) {
            $path = substr($path, strlen($base));
        }

        $tenant = explode('/', ltrim($path, '/'))[0];

        return Tenant::isValid($tenant) && Tenant::exists($tenant) ? $tenant : null;
    }

    /**
     * Whether a GET of the path reaches a page of a tenant (not a catch-all).
     */
    protected function isTenantPage(string $path): bool
    {
        try {
            $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));
        } catch (HttpException) {
            return false;
        }

        return TenantParameter::of($route) !== null && ! $route->isFallback;
    }

    protected function publicFile(string $path): ?Response
    {
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                return null;
            }
        }

        $file = public_path($path);

        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php' || ! is_file($file)) {
            return null;
        }

        $response = new BinaryFileResponse($file);

        // Guessed from the content, a script would be "text/plain": browsers
        // refuse such a service worker or module.
        $types = ['js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json', 'webmanifest' => 'application/manifest+json', 'svg' => 'image/svg+xml', 'map' => 'application/json'];
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        if (isset($types[$extension])) {
            $response->headers->set('Content-Type', $types[$extension]);
        }

        return $response;
    }
}
