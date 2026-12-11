<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\ApiUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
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

        // Called from the pages of the app with their session cookie, as
        // $middleware->statefulApi() sets it up.
        $router->middleware([EnsureFrontendRequestsAreStateful::class, 'api'])->prefix('api')->group(function (Router $router) {
            $router->middleware('auth:sanctum')->get('spa-user', fn (Request $request) => [
                'tenant' => Tenant::current(),
                'user' => $request->user()->email,
                'session' => $request->session()->getName(),
            ]);
            $router->middleware('auth:sanctum')->post('spa-action', fn (Request $request) => ['user' => $request->user()->email]);
            $router->post('spa-login', function () {
                auth()->guard('web')->login(ApiUser::query()->firstOrFail(), remember: true);

                return ['session' => session()->getName()];
            });
        });

        $login = function () {
            auth()->guard('web')->login(ApiUser::query()->firstOrFail());

            return ['session' => session()->getName()];
        };

        $router->middleware('web')->get('spa-login', $login);
        Tenant::centralRoutes(fn (Router $router) => $router->middleware('web')->get('central-spa-login', $login));

        $router->middleware('web')->get('api-links', fn () => [
            'root' => url('/'),
            'url' => url('api/user'),
            'route' => route('api.user'),
        ]);
    }
}
