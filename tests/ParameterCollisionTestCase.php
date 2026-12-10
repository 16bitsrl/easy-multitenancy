<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\URL;

/**
 * An app whose routes already have a parameter named like the tenant one, as
 * the panels of Filament with tenancy ("app/{tenant}/settings").
 */
class ParameterCollisionTestCase extends TestCase
{
    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        config()->set('easy-multitenancy.routes.excluded_routes', ['landing', 'team.webhooks']);
        config()->set('easy-multitenancy.routes.excluded_patterns', [
            ...config('easy-multitenancy.routes.excluded_patterns', []),
            'team.hooks.*',
        ]);
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        $router->middleware('web')->prefix('app/{tenant}')->group(function (Router $router) {
            $router->get('settings', fn (Request $request) => 'team:'.$request->route('tenant').' tenant:'.(Tenant::current() ?? 'none'))
                ->name('team.settings');
            // The app fills its own parameter with a URL default.
            $router->get('links', function (Request $request) {
                URL::defaults(['tenant' => $request->route('tenant')]);

                return [
                    'settings' => route('team.settings', [], false),
                    'dashboard' => route('dashboard', [], false),
                ];
            })->name('team.links');
            $router->get('members/{member}', fn (string $tenant, string $member) => "team:{$tenant} member:{$member}")
                ->name('team.members');
        });

        // A panel served at the root of the app: its own parameter comes first.
        $router->middleware('web')->get('{tenant}/board', fn (string $tenant) => 'board:'.$tenant.' tenant:'.(Tenant::current() ?? 'none'))
            ->name('team.board');

        // A route whose domain has a parameter named like the tenant one.
        $router->middleware('web')->domain('{tenant}.teams.test')
            ->get('reports', fn (Request $request) => 'reports:'.$request->route('tenant').' tenant:'.(Tenant::current() ?? 'none'))
            ->name('team.reports');

        // Routes of the app with their own parameter, kept out of tenants.
        $router->middleware('web')->get('{tenant}/webhooks', fn (string $tenant) => 'webhooks:'.$tenant.' tenant:'.(Tenant::current() ?? 'none'))
            ->name('team.webhooks');
        $router->middleware('web')->get('{tenant}/hooks/ping', fn (string $tenant) => 'ping:'.$tenant.' tenant:'.(Tenant::current() ?? 'none'))
            ->name('team.hooks.ping');
    }
}
