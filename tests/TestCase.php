<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordGlobalJob;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantJob;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantOnTerminate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase as Orchestra;

use function Illuminate\Support\defer;

class TestCase extends Orchestra
{
    protected string $tenantPath;

    protected function setUp(): void
    {
        parent::setUp();

        RecordTenantJob::$seen = [];
        RecordGlobalJob::$seen = [];

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'Bit16\\EasyMultitenancy\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );

        $this->tenantPath = sys_get_temp_dir().'/easy-multitenancy-tests-'.getmypid().'-'.spl_object_id($this);
        config()->set('easy-multitenancy.database.path', $this->tenantPath);

        if (! is_dir($this->tenantPath)) {
            mkdir($this->tenantPath, 0755, true);
        }
    }

    protected function tearDown(): void
    {
        Tenant::forget();
        $this->deleteDirectory($this->tenantPath);

        parent::tearDown();
    }

    protected function getPackageProviders($app)
    {
        return [
            EasyMultitenancyServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('database.default', 'testing');
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        config()->set('easy-multitenancy.routes.excluded_routes', ['landing']);
        // The package's own tests exercise tenant routes without the trait.
        config()->set('easy-multitenancy.testing.tenants_only_with_trait', false);
    }

    protected function defineRoutes($router)
    {
        $router->middleware('web')->group(function (Router $router) {
            $router->get('dashboard', fn () => 'tenant:'.(Tenant::current() ?? 'none'))->name('dashboard');
            $router->get('landing', fn () => 'central:'.(Tenant::current() ?? 'none'))->name('landing');
            $router->get('login', fn () => 'login')->name('login');
            $router->get('account', fn () => 'account')->middleware('auth')->name('account');

            $router->get('session/put', function () {
                session(['who' => Tenant::current()]);

                return 'stored';
            });
            $router->get('session/get', fn () => 'who='.(session('who') ?? 'null'));
            $router->post('session/post', fn () => 'posted:'.Tenant::current())->name('session.post');

            $router->post('remember-login', function () {
                Auth::login(User::query()->firstOrFail(), true);

                return 'logged in';
            });
            $router->post('logout', function () {
                Auth::logout();

                return 'logged out';
            });
            // Well-known URLs only make sense at the root of the site.
            $router->get('.well-known/passkey-endpoints', fn () => ['enroll' => route('dashboard')]);
            $router->get('whoami', fn () => 'user:'.(Auth::user()->name ?? 'guest'));
            $router->get('ziggy', fn () => (new \Tighten\Ziggy\Ziggy())->toArray());

            $router->get('posts/{post}', fn (string $post) => 'post:'.$post);
            $router->get('legacy/{item}', fn ($tenant, $item) => 'legacy:'.$item)->name('legacy');
            // Its parameter names are read before the tenant segment is added.
            $router->get('early-names/{item}', fn () => 'item:'.request()->route('item').' tenant:'.Tenant::current())->parameterNames();
            $router->get('bound-posts/{post}', fn (Post $post) => 'title:'.$post->title);
            $router->get('posts-by-title/{post:title}', fn (Post $post) => 'id:'.$post->id)->name('posts.by-title');

            $router->get('links', fn () => [
                'dashboard' => route('dashboard', [], false),
                'pricing_route' => route('pricing', [], false),
                'pricing_url' => url('/pricing'),
                'mailto' => url('mailto:hello@example.com'),
                'fragment' => url('#top'),
                'lookalike' => url('/acme-docs/intro'),
                'already_prefixed' => url('acme/dashboard'),
                'root_with_query' => url('/acme?tab=1'),
                'root_with_fragment' => url('/acme#top'),
            ]);

            $router->prefix('admin')->group(function (Router $router) {
                $router->get('review', fn () => 'review:'.(Tenant::current() ?? 'none'));
            });

            // Responses whose body is written while being sent, after the
            // request went through the middleware.
            $router->get('stream/download', fn () => response()->streamDownload(function () {
                echo Storage::disk('local')->get('report.csv').' posts:'.Post::count();
            }, 'report.csv'));
            $router->get('stream/json', fn () => response()->streamJson(['posts' => Post::query()->lazy()->map(fn (Post $post) => $post->title)]));
            $router->get('stream/file', fn () => Storage::disk('local')->download('report.csv'));
            $router->get('stream/binary', fn () => response()->download(Storage::disk('local')->path('report.csv')));

            // Destinations relative to the page, from the root of the site,
            // and on another site.
            $router->redirect('old-dashboard', 'dashboard');
            $router->redirect('old/account', '/account');
            $router->redirect('docs', 'https://example.com/docs');
            $router->redirect('old-pricing', '/pricing');

            $router->get('jobs/dispatch', function () {
                RecordTenantJob::dispatch();

                return 'dispatched';
            });
            // Work done once the response has been sent.
            $router->get('jobs/after-response', function () {
                RecordTenantJob::dispatchAfterResponse();
                defer(fn () => RecordTenantJob::$seen[] = 'deferred in '.(Tenant::current() ?? 'none'));
                app()->terminating(fn () => RecordTenantJob::$seen[] = 'terminating in '.(Tenant::current() ?? 'none'));

                return 'dispatched';
            })->middleware(RecordTenantOnTerminate::class);
            $router->get('redis-limited', fn () => 'limited')->middleware(ThrottleRequestsWithRedis::class.':1,1');
            $router->get('jobs/sync', function () {
                RecordTenantJob::dispatchSync();
                RecordGlobalJob::dispatchSync();

                return 'after:'.(Tenant::current() ?? 'none');
            });
        });

        // Declared with the tenant segment by the app, the tenant middleware
        // coming from a middleware group.
        $router->middlewareGroup('tenant-web', ['web', 'tenant']);
        $router->middleware('tenant-web')->get('{tenant}/grouped', fn () => 'grouped:'.(Tenant::current() ?? 'none'))->name('grouped');

        // Asset routes registered by packages, left unprefixed by the default
        // "*.js" exclusion.
        $router->get('livewire-3cf89dd2/livewire.js', fn () => 'livewire.js');
        $router->get('flux/flux.js', fn () => 'flux.js');

        Tenant::centralRoutes(function (Router $router) {
            $router->middleware('web')->get('pricing', fn () => 'pricing:'.(Tenant::current() ?? 'none'))->name('pricing');
            $router->middleware('web')->get('recent', fn () => Tenant::getRecentTenants())->name('recent');
            $router->middleware(['web', 'throttle:60,1'])->get('throttled', fn () => 'throttled')->name('throttled');
            $router->middleware('web')->get('central-posts/{post:title}', fn (Post $post) => 'central-id:'.$post->id)->name('central.posts.by-title');
            $router->middleware('web')->get('central-session', fn () => 'session:'.session()->getName().' who='.(session('who') ?? 'null'));
        });
    }

    /**
     * Create a tenant database file and apply a minimal `posts` schema to it.
     */
    protected function createTenant(string $name): void
    {
        $database = Tenant::getDatabasePath($name);

        if (! is_dir(dirname($database))) {
            mkdir(dirname($database), 0755, true);
        }

        touch($database);

        Tenant::identify($name);

        $connection = config('easy-multitenancy.database.connection', 'tenant');
        Schema::connection($connection)->create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
        });

        Tenant::forget();
    }

    protected function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir.'/'.$item;
            // A link is removed, never what it points to.
            is_dir($path) && ! is_link($path) ? $this->deleteDirectory($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
