<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Routing\Router;
use Orchestra\Testbench\Foundation\Application;

/**
 * An application's own TestCase, built on Laravel's base TestCase rather than
 * Testbench's: Laravel runs the "before application destroyed" callbacks in
 * the order they were registered (Testbench runs them newest first), which is
 * what an app sees.
 */
abstract class LaravelAppTestCase extends TestCase
{
    public function createApplication()
    {
        $this->traitsUsedByTest = class_uses_recursive(static::class);

        return Application::create(options: ['extra' => ['providers' => [EasyMultitenancyServiceProvider::class]]], resolvingCallback: function ($app) {
            $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/Fixtures/migrations'));

            $app->booting(function ($app) {
                // As set by the phpunit.xml of Laravel's skeleton.
                $app['env'] = 'testing';
                $app['config']->set('database.default', 'testing');
                $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
                $app['config']->set('easy-multitenancy.database.path', '/nonexistent/app/tenants');

                $app->make(Router::class)->middleware('web')->group(function (Router $router) {
                    $router->get('/', fn () => 'welcome, login at '.route('login', [], false))->name('home');
                    $router->get('login', fn () => 'login')->name('login');
                    $router->get('posts', fn () => Tenant::current().':'.Post::pluck('title')->join(','))->name('posts.index');
                });

                Tenant::centralRoutes(function (Router $router) {
                    $router->middleware('web')->get('pricing', fn () => 'pricing:'.(Tenant::current() ?? 'none'))->name('pricing');
                });
            });
        });
    }
}
