<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Routing\Router;

class RootRouteTestCase extends TestCase
{
    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        // The package defaults, not the base test case's exclusions.
        $defaults = require __DIR__.'/../config/easy-multitenancy.php';
        config()->set('easy-multitenancy.routes.excluded_routes', $defaults['routes']['excluded_routes']);
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        // An app-defined root route, named "home" as in Laravel's starter kits,
        // auto-prefixed to "{tenant}"; and a logout sending users back to "/",
        // as Fortify does.
        $router->middleware('web')->group(function (Router $router) {
            $router->get('/', fn () => 'app-root:'.(Tenant::current() ?? 'none').' login='.route('login'))->name('home');
            $router->post('logout', fn () => redirect('/'))->name('logout');
        });

        // Central routes registered after the root, which becomes "{tenant}":
        // a page, and a catch-all for the paths no other route serves.
        Tenant::centralRoutes(function (Router $router) {
            $router->middleware('web')->get('about', fn () => 'about:'.(Tenant::current() ?? 'none'))->name('about');
            $router->middleware('web')->get('{page}', fn (string $page) => 'central-page:'.$page)->name('cms');
        });
    }
}
