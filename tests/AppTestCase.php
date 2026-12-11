<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Testing\InteractsWithTenants;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Plays the part of an application's own TestCase using the testing trait.
 */
class AppTestCase extends Orchestra
{
    use InteractsWithTenants;

    protected function getPackageProviders($app)
    {
        return [EasyMultitenancyServiceProvider::class];
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('database.default', 'testing');
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        config()->set('easy-multitenancy.database.path', '/nonexistent/app/tenants');

        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/Fixtures/migrations'));
    }

    protected function defineRoutes($router)
    {
        $router->middleware('web')->group(function (Router $router) {
            $router->get('posts', fn () => Tenant::current().':'.Post::pluck('title')->join(','))->name('posts.index');
            $router->get('config-value', fn () => 'config:'.config('services.example.key'))->name('config.value');
            $router->post('posts', function (Request $request) {
                Post::create(['title' => $request->input('title')]);

                return 'created';
            })->name('posts.store');
            $router->post('posts/validate', function (Request $request) {
                $request->validate(['title' => 'required']);

                return 'valid';
            })->name('posts.validate');
            $router->post('files', fn (Request $request) => $request->file('photo')->store('photos', 'public'))->name('files.store');
            $router->get('files/{name}', fn (string $name) => Storage::disk('local')->get($name) ?? 'missing')->name('files.show');
            $router->get('limited', fn () => 'limited')->middleware('throttle:2,1')->name('limited');
            $router->get('limiter/read', fn () => 'attempts='.RateLimiter::attempts('probe'))->name('limiter.read');
            $router->get('cache/read', fn () => 'cached='.Cache::get('greeting', 'none'))->name('cache.read');
            $router->get('cache/write', function () {
                Cache::put('greeting', 'from the request');

                return 'written';
            })->name('cache.write');
            $router->get('session/flash', function () {
                session()->flash('status', 'saved in '.Tenant::current());

                return 'flashed';
            })->name('session.flash');
            $router->get('session/read', fn () => 'value='.session('value', 'none'))->name('session.read');
            $router->get('session/write', function (Request $request) {
                auth()->check();
                session(['value' => $request->query('value')]);

                return 'written';
            })->name('session.write');
        });

        Tenant::centralRoutes(function (Router $router) {
            $router->middleware('web')->get('pricing', fn () => 'pricing:'.(Tenant::current() ?? 'none'));
            $router->middleware('web')->get('central-session', fn () => 'value='.session('value', 'none').' cookie='.session()->getName());
        });
    }
}
