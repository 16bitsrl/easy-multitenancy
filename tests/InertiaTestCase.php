<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Inertia\HandleInertiaRequests;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Inertia\Inertia;
use Inertia\ServiceProvider as InertiaServiceProvider;

/**
 * An Inertia v3 app rendering its pages on the server (SSR), with a fake SSR
 * server that renders the links its pages compute, as the generated
 * Wayfinder routes do: with a placeholder for the tenant.
 */
class InertiaTestCase extends TestCase
{
    /**
     * The pages posted to the SSR server.
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $rendered = [];

    protected function getPackageProviders($app)
    {
        return [
            ...parent::getPackageProviders($app),
            InertiaServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        config()->set('inertia.ssr.enabled', true);
        config()->set('inertia.ssr.ensure_bundle_exists', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        HandleInertiaRequests::$assetVersion = 'build-1';
        View::addLocation(__DIR__.'/Fixtures/views');
        Inertia::setRootView('inertia.app');
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        $router->middleware(['web', HandleInertiaRequests::class])->get('settings/profile', fn () => Inertia::render('Profile', ['name' => 'Ada']));

        // Props with URLs of the tenant, and text that looks like the
        // placeholder of the tenant.
        $router->middleware(['web', HandleInertiaRequests::class])->get('settings/links', fn () => Inertia::render('Links', [
            'here' => route('links', [], false),
            'hereAbsolute' => route('links'),
            'text' => 'literal __em_tenant__ and /__em_tenant__/x in a prop',
        ]))->name('links');

        Tenant::centralRoutes(function (Router $router) {
            $router->middleware(['web', HandleInertiaRequests::class])->get('central-links', fn () => Inertia::render('Links', [
                'here' => '/central-links',
                'hereAbsolute' => url('/central-links'),
                'text' => 'literal __em_tenant__ and /__em_tenant__/x in a prop',
            ]));

            $router->middleware(['web', HandleInertiaRequests::class])->get('welcome', fn () => Inertia::render('Welcome'));
            $router->middleware(['web', HandleInertiaRequests::class])->get('pricing', fn () => Inertia::render('Pricing'));
        });
    }

    /**
     * Fake the SSR server: it renders the URL of the page, links computed in
     * Node (to the login of the tenant and to a central page) and the active
     * state of a link compared with the URL of the page.
     */
    protected function fakeSsrServer(): void
    {
        Http::fake(['127.0.0.1:13714/render' => function (Request $request) {
            $page = $request->data();
            $this->rendered[] = $page;
            $profile = str_starts_with($page['url'], '/__em_tenant__/') ? '/__em_tenant__/settings/profile' : '/settings/profile';

            return Http::response([
                'head' => ['<link rel="canonical" href="'.$page['url'].'">'],
                // Node renders the page data for the browser too.
                'body' => '<script data-page="app" type="application/json">'.json_encode($page).'</script>'
                    .'<div id="app" data-url="'.$page['url'].'">'
                    .'<a href="/__em_tenant__/login">Login</a>'
                    .'<a href="/pricing">Pricing</a>'
                    .'<a href="'.$profile.'" data-active="'.($profile === $page['url'] ? 'yes' : 'no').'">Profile</a>'
                    .(isset($page['props']['here'])
                        ? '<p data-here="'.($page['props']['here'] === $page['url'] ? 'active' : 'inactive').'"'
                            .' data-here-absolute="'.($page['props']['hereAbsolute'] === 'http://localhost'.$page['url'] ? 'active' : 'inactive').'">'
                            .$page['props']['text'].'</p>'
                        : '')
                    .'</div>',
            ]);
        }]);
    }
}
