<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\ApiUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Laravel\Sanctum\SanctumServiceProvider;

/**
 * An app with an API authenticated by Sanctum tokens, as `php artisan
 * install:api` sets it up: routes under "api/" with the "api" middleware group.
 */
class SanctumTestCase extends AppTestCase
{
    protected function getPackageProviders($app)
    {
        return [SanctumServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        config()->set('auth.providers.users.model', ApiUser::class);
        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/Fixtures/migrations-sanctum'));
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        $router->middleware('api')->prefix('api')->group(function (Router $router) {
            $router->get('ping', fn () => 'pong:'.(Tenant::current() ?? 'central'))->name('api.ping');
            $router->middleware('auth:sanctum')->get('user', fn (Request $request) => $request->user()->email)->name('api.user');
        });

        $router->middleware('web')->get('api-links', fn () => [
            'root' => url('/'),
            'url' => url('api/user'),
            'route' => route('api.user'),
        ]);
    }
}
