<?php

namespace Bit16\EasyMultitenancy\Http\Controllers;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollectionInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The update endpoint of Livewire for the pages of central routes. Livewire's
 * own endpoint is a tenant route ("/{tenant}/livewire-.../update": the
 * session cookie of a tenant has its path); a central page cannot post there.
 *
 * Livewire recognizes its update requests by the name of the route ending in
 * "livewire.update", and takes such a route as a replacement of its own
 * endpoint: this route gets that name only while it handles a request.
 */
class CentralLivewireUpdateController
{
    public const ROUTE = 'easy-multitenancy.central-livewire-update';

    /**
     * The other endpoints of Livewire a central page uses (file uploads and
     * their previews), and the names of their central copies.
     */
    public const FILE_ROUTES = [
        'livewire.upload-file' => 'easy-multitenancy.central-livewire-upload-file',
        'livewire.preview-file' => 'easy-multitenancy.central-livewire-preview-file',
    ];

    /**
     * The tenant route of an endpoint of Livewire ("livewire.update", or one
     * of FILE_ROUTES): for updates, the endpoint of the app
     * (Livewire::setUpdateRoute()) before Livewire's default one, as for
     * Livewire, and the route named $name before any other.
     */
    public static function tenantEndpoint(RouteCollectionInterface $routes, string $endpoint = 'livewire.update', ?string $name = null): ?Route
    {
        $found = null;

        foreach ($routes->getRoutes() as $route) {
            $routeName = (string) $route->getName();

            if (TenantParameter::of($route) === null
                || ($endpoint === 'livewire.update' ? ! str_ends_with($routeName, 'livewire.update') : $routeName !== $endpoint)) {
                continue;
            }

            if ($routeName === $name) {
                return $route;
            }

            if ($found === null || $found->getName() === 'default-livewire.update') {
                $found = $route;
            }
        }

        return $found;
    }

    public function __invoke(Request $request): mixed
    {
        $this->refusePagesOfTenants($request);

        $route = $request->route();
        $action = $route instanceof Route ? $route->getAction() : null;

        if ($route instanceof Route) {
            $route->setAction([...$action, 'as' => 'easy-multitenancy.central.livewire.update']);
        }

        try {
            return app('Livewire\Mechanisms\HandleRequests\HandleRequests')->handleUpdate();
        } finally {
            if ($route instanceof Route && $action !== null) {
                $route->setAction($action);
            }
        }
    }

    /**
     * The components of a page of a tenant update through the endpoint of
     * that tenant, in its database: here they would run outside it.
     */
    protected function refusePagesOfTenants(Request $request): void
    {
        foreach ((array) $request->input('components', []) as $component) {
            $snapshot = is_array($component) && is_string($component['snapshot'] ?? null)
                ? json_decode($component['snapshot'], true)
                : null;
            $path = is_array($snapshot) ? ($snapshot['memo']['path'] ?? null) : null;

            if (! is_string($path)) {
                continue;
            }

            $path = '/'.ltrim($path, '/');

            // On the host of the request (the routes of a domain), with the
            // path below the folder of the app, as the routes have it.
            try {
                $page = app('router')->getRoutes()->match(Request::create($request->getSchemeAndHttpHost().$path, (string) ($snapshot['memo']['method'] ?? 'GET')));
            } catch (HttpException) {
                $page = null;
            }

            $first = explode('/', ltrim($path, '/'))[0];

            abort_if(($page !== null && TenantParameter::of($page) !== null) || ($page === null && Tenant::isValid($first) && Tenant::exists($first)), 404);
        }
    }
}
