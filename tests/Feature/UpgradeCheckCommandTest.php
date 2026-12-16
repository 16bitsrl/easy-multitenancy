<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\View;

/*
 * tenant:upgrade-check points at the code an app must change when moving to
 * 2.0, and exits with a failure code while anything is left to fix.
 */

beforeEach(function () {
    $this->scanPath = $this->tenantPath.'/app';
    mkdir($this->scanPath, 0755, true);

    // An app upgrading has tenants (a first install has none: see below).
    touch($this->tenantPath.'/acme.sqlite');
});

// Monica, InvoiceShelf: run right after installing the package, before any
// tenant, the check spoke of 1.x and failed.
it('tells a first install what to review, without speaking of 1.x nor failing', function () {
    unlink($this->tenantPath.'/acme.sqlite');

    file_put_contents($this->scanPath.'/Paths.php', "<?php\n\$admin = \$request->is('admin/*');\n");
    app(Schedule::class)->command('reports:send')->daily();
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('first install')
        ->expectsOutputToContain('Paths.php:2 compares the request path')
        ->expectsOutputToContain('Scheduled tasks of the app run in every tenant')
        ->expectsOutputToContain('reports:send')
        ->doesntExpectOutputToContain('1.x')
        ->doesntExpectOutputToContain('Fix the items above')
        ->assertExitCode(0);
});

it('passes when there is nothing to upgrade', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Nothing to upgrade')
        ->assertExitCode(0);
});

it('flags tenant routes whose action still expects the tenant argument', function () {
    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('{tenant}/legacy/{item} → closure in')
        ->assertExitCode(1);
});

it('flags code that reads the tenant from the route or uses removed apis', function () {
    file_put_contents($this->scanPath.'/Legacy.php', <<<'PHP'
        <?php
        $tenant = $request->route('tenant');
        $disk = Storage::disk('tenant');
        app(QueueTenantInjector::class)->cleanupTenant();
        PHP);

    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Legacy.php:2')
        ->expectsOutputToContain('Legacy.php:3')
        ->expectsOutputToContain('Legacy.php:4')
        ->assertExitCode(1);
});

// Neon V2: the URL default of the tenant parameter still holds the tenant
// (Ziggy reads it), as before.
it('does not flag code reading the tenant from the URL defaults', function () {
    file_put_contents($this->scanPath.'/Links.php', <<<'PHP'
        <?php
        $tenant = URL::getDefaultParameters()['tenant'];
        PHP);

    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('Links.php')
        ->assertExitCode(0);
});

// Neon V9: an optional argument of the action is not the tenant, which a
// route of a tenant always has.
it('does not flag an action whose other arguments are optional', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/tab', fn (string $tab = 'all') => $tab);
    app('router')->getRoutes()->refreshNameLookups();

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('{tenant}/tab')
        ->assertExitCode(0);
});

it('flags tenant databases whose name is no longer valid', function () {
    touch($this->tenantPath.'/Old_Name.sqlite');
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Old_Name')
        ->assertExitCode(1);
});

it('flags tenants named like the first segment of the app routes', function () {
    $this->createTenant('dashboard');
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Tenants named like a path the app serves')
        ->expectsOutputToContain("in it, url('/dashboard/x') and redirect('/dashboard/x') give /dashboard/x instead of /dashboard/dashboard/x")
        ->assertExitCode(1);
});

it('notes that broadcast channels now belong to tenants in apps with channels', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    $this->app->setBasePath($this->tenantPath);
    mkdir($this->tenantPath.'/routes', 0755, true);
    touch($this->tenantPath.'/routes/channels.php');

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Tenant::channel(')
        ->assertExitCode(0);
});

function appUsingEcho(string $path, array $files = []): void
{
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    app()->setBasePath($path);
    file_put_contents($path.'/package.json', json_encode(['dependencies' => ['@laravel/echo-react' => '^2.0', 'laravel-echo' => '^2.0', 'pusher-js' => '^8.4']]));

    foreach ($files as $file => $content) {
        @mkdir(dirname($path.'/'.$file), 0755, true);
        file_put_contents($path.'/'.$file, $content);
    }
}

it('flags apps using Echo with channel names the package cannot give the tenant to', function () {
    appUsingEcho($this->tenantPath);
    config()->set('broadcasting.default', 'ably');
    config()->set('broadcasting.connections.ably', ['driver' => 'ably', 'key' => 'key']);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Echo listens to channels without the tenant')
        ->expectsOutputToContain('@laravel/echo-react, laravel-echo, pusher-js')
        ->expectsOutputToContain("Tenant::channel('orders.1')")
        ->assertExitCode(1);
});

it('notes what Echo keeps doing in apps broadcasting with Pusher or Reverb', function () {
    appUsingEcho($this->tenantPath);
    config()->set('broadcasting.default', 'reverb');
    config()->set('broadcasting.connections.reverb', ['driver' => 'reverb', 'key' => 'reverb-key']);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Echo keeps the channel names of the app on tenant pages')
        ->expectsOutputToContain('Vite::useCspNonce()')
        ->assertExitCode(0);

    // Without the script of tenant pages.
    config()->set('easy-multitenancy.broadcasting.echo_script', false);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Echo listens to channels without the tenant')
        ->assertExitCode(1);
});

it('notes Echo only when the frontend names the channels of the tenant itself', function () {
    appUsingEcho($this->tenantPath, ['resources/js/app.tsx' => "useEcho(document.querySelector('meta[name=\"easy-multitenancy-tenant\"]').content + '.orders.1')"]);
    config()->set('broadcasting.default', 'log');

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('Echo listens to channels without the tenant')
        ->expectsOutputToContain('names the channels of the tenant itself')
        ->assertExitCode(0);
});

it('notes Echo without failing in apps that broadcast nothing (log or null connection), as Koel by default', function (string $connection) {
    appUsingEcho($this->tenantPath);
    config()->set('broadcasting.default', $connection);
    config()->set('broadcasting.connections.log', ['driver' => 'log']);
    config()->set('broadcasting.connections.null', ['driver' => 'null']);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('Echo listens to channels without the tenant')
        ->expectsOutputToContain('broadcasts nothing')
        ->assertExitCode(0);
})->with(['log', 'null']);

it('leaves apps without Echo alone', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    $this->app->setBasePath($this->tenantPath);
    file_put_contents($this->tenantPath.'/package.json', json_encode(['dependencies' => ['react' => '^19']]));

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('Echo')
        ->assertExitCode(0);
});

it('flags files left in the previous tenant storage folder', function () {
    $this->createTenant('acme');
    config()->set('filesystems.disks.local.root', $this->tenantPath.'/storage/app/private');
    $this->app->useStoragePath($this->tenantPath.'/storage');
    mkdir($this->tenantPath.'/storage/app/tenants/acme', 0755, true);
    touch($this->tenantPath.'/storage/app/tenants/acme/report.pdf');
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain(storage_path('app/tenants')." to {$this->tenantPath}/storage/app/private/tenants (e.g. rsync -a")
        ->assertExitCode(1);
});

it('flags published views that predate the translatable texts', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    $published = $this->tenantPath.'/views/vendor/easy-multitenancy';
    mkdir($published, 0755, true);
    file_put_contents($published.'/central-home.blade.php', '<h1>Tenant recenti</h1>');
    View::prependNamespace('easy-multitenancy', $published);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('central-home.blade.php has fixed texts')
        ->assertExitCode(1);
});

it('accepts published views that use the translations', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    $published = $this->tenantPath.'/views/vendor/easy-multitenancy';
    mkdir($published, 0755, true);
    file_put_contents($published.'/central-home.blade.php', "<h1>{{ __('easy-multitenancy::central-home.recent') }}</h1>\n<input type=\"hidden\" name=\"to\" value=\"{{ \$to }}\">");
    View::prependNamespace('easy-multitenancy', $published);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Nothing to upgrade')
        ->assertExitCode(0);
});

it('flags a published tenant picker that cannot continue to the requested page', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    $published = $this->tenantPath.'/views/vendor/easy-multitenancy';
    mkdir($published, 0755, true);
    file_put_contents($published.'/central-home.blade.php', "<h1>{{ __('easy-multitenancy::central-home.recent') }}</h1>");
    View::prependNamespace('easy-multitenancy', $published);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('central-home.blade.php has no "to" field')
        ->assertExitCode(1);
});

it('notes that the app root became the root page of each tenant when the config is not published', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    app('router')->get('{tenant}', fn () => 'welcome')->middleware('tenant')->name('home');
    app('router')->getRoutes()->refreshNameLookups();
    $this->app->useConfigPath($this->tenantPath.'/config');

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('The route "home" is now the page of each tenant at /{tenant}')
        ->expectsOutputToContain('Nothing to upgrade')
        ->assertExitCode(0);
});

it('does not note the app root when the config is published', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    app('router')->get('{tenant}', fn () => 'welcome')->middleware('tenant')->name('home');
    app('router')->getRoutes()->refreshNameLookups();
    mkdir($this->tenantPath.'/config', 0755, true);
    touch($this->tenantPath.'/config/easy-multitenancy.php');
    $this->app->useConfigPath($this->tenantPath.'/config');

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('The route "home"')
        ->assertExitCode(0);
});

it('flags an app root kept central by the previous default route exclusion', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    config()->set('easy-multitenancy.routes.excluded_routes', ['home']);
    app('router')->get('/', fn () => 'welcome')->name('home');
    app('router')->getRoutes()->refreshNameLookups();

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('excluded_routes keeps the route "home" (/) central')
        ->assertExitCode(1);
});

it('notes jobs queued before the installation, which run outside tenants', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    \Illuminate\Support\Facades\Schema::connection('testing')->create('jobs', function (\Illuminate\Database\Schema\Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    config()->set('queue.default', 'database');

    $this->createTenant('acme');
    \Bit16\EasyMultitenancy\Facades\Tenant::identify('acme');
    \Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantJob::dispatch();
    \Bit16\EasyMultitenancy\Facades\Tenant::forget();

    // As queued before the package: no tenant in the payload.
    \Illuminate\Support\Facades\DB::connection('testing')->table('jobs')->insert([
        'queue' => 'default', 'payload' => json_encode(['displayName' => 'App\\Jobs\\SendInvoice']), 'attempts' => 0,
        'available_at' => time(), 'created_at' => time(),
    ]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('1 job waiting in the queue "database" has no tenant')
        ->assertExitCode(0);
});

it('reads bootstrap/app.php, where Laravel apps compare the request path of their API', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    app('router')->middleware(['api', 'tenant'])->get('{tenant}/api/items', fn () => []);
    app('router')->getRoutes()->refreshNameLookups();
    $this->app->setBasePath($this->tenantPath);
    mkdir($this->tenantPath.'/bootstrap', 0755, true);
    file_put_contents($this->tenantPath.'/bootstrap/app.php', <<<'PHP'
        <?php
        return Application::configure(basePath: dirname(__DIR__))
            ->withMiddleware(function (Middleware $middleware) {
                $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/login');
            })->create();
        PHP);

    $this->artisan('tenant:upgrade-check')
        ->expectsOutputToContain('bootstrap/app.php:4 compares the request path')
        ->expectsOutputToContain('use $request->expectsJson() or routeIs()')
        ->doesntExpectOutputToContain('*/api/*')
        ->assertExitCode(1);
});

// The callback deciding which errors are JSON is also asked with the path
// of the request without the tenant (tests/ApiClients/JsonErrorsTest.php).
it('leaves the request path compared by shouldRenderJsonWhen()', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    app('router')->middleware(['api', 'tenant'])->get('{tenant}/api/items', fn () => []);
    app('router')->getRoutes()->refreshNameLookups();
    $this->app->setBasePath($this->tenantPath);
    mkdir($this->tenantPath.'/bootstrap', 0755, true);
    file_put_contents($this->tenantPath.'/bootstrap/app.php', <<<'PHP'
        <?php
        return Application::configure(basePath: dirname(__DIR__))
            ->withExceptions(function (Exceptions $exceptions) {
                $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*')
                    || str_starts_with($request->path(), 'api/'));
            })->create();
        PHP);

    $this->artisan('tenant:upgrade-check')
        ->doesntExpectOutputToContain('bootstrap/app.php')
        ->assertExitCode(0);
});

it('accepts request path comparisons that have the pattern with the tenant segment', function () {
    file_put_contents($this->scanPath.'/Paths.php', <<<'PHP'
        <?php
        $request->is('api/*', '*/api/*');
        $request->is('*/api/*', 'api/*');
        request()->is(['api/*', '*/api/*']);
        $request->is('admin/*');
        PHP);

    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('Paths.php:2')
        ->doesntExpectOutputToContain('Paths.php:3')
        ->doesntExpectOutputToContain('Paths.php:4')
        ->expectsOutputToContain('Paths.php:5 compares the request path')
        ->assertExitCode(1);
});

// Neon V5: a call over several lines is read whole; a path of a central
// route is left alone; a path of no route is only noted.
it('reads the request path comparisons over several lines, and blocks only those of tenant routes', function () {
    file_put_contents($this->scanPath.'/Paths.php', <<<'PHP'
        <?php
        $central = $request->is('pricing');
        $fixed = $request->is('admin/*',
            '*/admin/*');
        $broken = $request->is(
            'admin/*'
        );
        $unknown = request()->is('somewhere/*');
        PHP);

    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('Paths.php:2')
        ->doesntExpectOutputToContain('Paths.php:3')
        ->expectsOutputToContain('Paths.php:5 compares the request path')
        ->expectsOutputToContain('Paths.php:8 compares the request path with patterns of no route')
        ->assertExitCode(1);

    file_put_contents($this->scanPath.'/Paths.php', "<?php\n\$unknown = request()->is('somewhere/*');\n");

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Paths.php:2 compares the request path with patterns of no route')
        ->assertExitCode(0);
});

// BookStack: str_starts_with($request->path(), 'api/') decides that the
// errors of its API are JSON.
it('reads the other comparisons of the request path', function () {
    file_put_contents($this->scanPath.'/Paths.php', <<<'PHP'
        <?php
        if (str_starts_with($request->path(), 'admin/')) {}
        if (Str::startsWith(request()->path(), ['admin/', 'other/'])) {}
        if ($request->path() === 'admin/review' || 'admin/review' == Request::path()) {}
        if (str_starts_with($request->path(), 'pricing')) {}
        if (str_starts_with($request->path(), 'dist/')) {}
        if (Str::is('admin/*', $request->path())) {}
        if (str_starts_with($request->path(), $prefix)) {}
        PHP);

    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Paths.php:2 compares the request path')
        ->expectsOutputToContain('Paths.php:3 compares the request path')
        ->expectsOutputToContain('Paths.php:4 compares the request path')
        ->doesntExpectOutputToContain('Paths.php:5')
        ->expectsOutputToContain('Paths.php:6 compares the request path with patterns of no route')
        ->expectsOutputToContain('Paths.php:7 compares the request path')
        ->doesntExpectOutputToContain('Paths.php:8')
        ->assertExitCode(1);
});

// BookStack: "ALTER TABLE ... ENGINE = InnoDB", "ADD FULLTEXT" in its
// migrations, which SQLite refuses. Only SQL clearly written for MySQL or
// PostgreSQL is noted, and not when the migration checks the driver.
it('notes the migrations running SQL that SQLite does not understand', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    $this->app->setBasePath($this->tenantPath);
    mkdir($this->tenantPath.'/database/migrations', 0755, true);

    $migration = fn (string $up) => "<?php\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n{$up}\n    }\n};\n";

    file_put_contents($this->tenantPath.'/database/migrations/2016_01_01_000000_engine.php', $migration(
        "        DB::statement(\"ALTER TABLE {\$prefix}pages ENGINE = InnoDB;\");"
    ));
    file_put_contents($this->tenantPath.'/database/migrations/2016_01_02_000000_fulltext.php', $migration(
        "        Schema::table('pages', fn (\$table) => \$table->string('slug'));\n        DB::statement('ALTER TABLE pages ADD FULLTEXT search(name)');"
    ));
    file_put_contents($this->tenantPath.'/database/migrations/2016_01_03_000000_checked.php', $migration(
        "        if (DB::getDriverName() === 'mysql') {\n            DB::statement('ALTER TABLE pages ENGINE = InnoDB');\n        }"
    ));
    file_put_contents($this->tenantPath.'/database/migrations/2016_01_04_000000_portable.php', $migration(
        "        DB::statement('UPDATE pages SET name = upper(name)');"
    ));
    // Commented out, tried, or undoing it.
    file_put_contents($this->tenantPath.'/database/migrations/2016_01_05_000000_unused.php', $migration(
        "        // DB::statement('ALTER TABLE pages ENGINE = InnoDB');\n        try {\n            DB::statement('ALTER TABLE pages ENGINE = InnoDB');\n        } catch (Exception \$e) {\n        }\n        /* DB::statement('ALTER TABLE pages ADD FULLTEXT search(name)'); */\n    }\n\n    public function down(): void\n    {\n        if (true) { DB::statement(\"ALTER TABLE {\$prefix}pages DROP FOREIGN KEY x\"); }\n        DB::statement('ALTER TABLE pages ENGINE = MyISAM');"
    ));

    $this->artisan('tenant:upgrade-check')
        ->expectsOutputToContain('2016_01_01_000000_engine.php:7, database/migrations/2016_01_02_000000_fulltext.php:8')
        ->doesntExpectOutputToContain('2016_01_03_000000_checked.php')
        ->doesntExpectOutputToContain('2016_01_04_000000_portable.php')
        ->doesntExpectOutputToContain('2016_01_05_000000_unused.php')
        ->assertExitCode(0);
});

it('does not take the routes generated by Wayfinder for a frontend naming the channels of the tenant', function () {
    appUsingEcho($this->tenantPath, ['resources/js/wayfinder/index.ts' => "export const queryParams = () => ''\n\n// easy-multitenancy: tenant prefix: added by 16bit/easy-multitenancy after each generation.\ndocument.querySelector('meta[name=\"easy-multitenancy-tenant\"]')"]);
    config()->set('broadcasting.default', 'ably');
    config()->set('broadcasting.connections.ably', ['driver' => 'ably', 'key' => 'key']);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('names the channels of the tenant itself')
        ->expectsOutputToContain('Echo listens to channels without the tenant')
        ->assertExitCode(1);
});

it('notes Echo without failing in apps without a broadcasting connection', function () {
    appUsingEcho($this->tenantPath);
    config()->set('broadcasting.default', null);
    config()->set('broadcasting.connections', []);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('Echo listens to channels without the tenant')
        ->expectsOutputToContain('broadcasts nothing')
        ->assertExitCode(0);
});

it('says why local disks are shared when the other local disks are left shared by the config', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    config()->set('easy-multitenancy.storage.other_local_disks', false);
    config()->set('filesystems.disks.invoices', ['driver' => 'local', 'root' => storage_path('app/invoices'), 'url' => 'http://localhost/invoices']);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('storage.other_local_disks is false')
        ->doesntExpectOutputToContain('They are outside storage/')
        ->assertExitCode(0);
});

it('starts each run afresh', function () {
    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('{tenant}/legacy/{item}')
        ->assertExitCode(1);

    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('{tenant}/legacy/{item}')
        ->assertExitCode(0);
});



// Merge of round 8: a listener giving a tenant the removed option is not
// configuration put back when the tenant is left, but an option gone.
it('flags the removed option sharing the channels when a listener of a tenant sets it', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    Illuminate\Support\Facades\Event::listen(Bit16\EasyMultitenancy\Events\TenantIdentified::class, function () {
        config(['easy-multitenancy.broadcasting.tenant_channels' => false]);
        config(['services.stripe.secret' => 'sk_tenant']);
    });

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('broadcasting.tenant_channels (TENANT_BROADCASTING_CHANNELS) is set by a listener of TenantIdentified or DatabaseSwitched, but the option is gone')
        ->expectsOutputToContain('set for a tenant (services.stripe.secret) is now put back')
        ->assertExitCode(1);
});

it('flags the removed option sharing the channels of every tenant', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);
    config()->set('easy-multitenancy.broadcasting.tenant_channels', false);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('broadcasting.tenant_channels (TENANT_BROADCASTING_CHANNELS) is set to false')
        ->assertExitCode(1);
});

// R7-1c: the configuration a listener sets for each tenant is now put back.
it('notes the configuration the listeners of a tenant set, now put back when it is left', function () {
    Illuminate\Support\Facades\Event::listen(Bit16\EasyMultitenancy\Events\TenantIdentified::class, StripeKeyOfTenant::class);
    Illuminate\Support\Facades\Event::listen(Bit16\EasyMultitenancy\Events\DatabaseSwitched::class, function () {
        config()->set('filesystems.disks.exports.root', '/exports');
        Illuminate\Support\Facades\Config::set("app.name", 'Tenant');
    });
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('services.stripe.secret, services.stripe.key, filesystems.disks.exports.root, app.name) is now put back when the tenant is left')
        ->assertExitCode(0);
});

class StripeKeyOfTenant
{
    public function handle(Bit16\EasyMultitenancy\Events\TenantIdentified $event): void
    {
        config([
            'services.stripe.secret' => 'sk_live_'.$event->tenant,
            'services.stripe.key' => 'pk_live_'.$event->tenant,
        ]);
    }
}

it('lists five routes and counts the others', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    foreach (range(1, 7) as $i) {
        app('router')->middleware('tenant')->get("{tenant}/api/listed{$i}", fn () => 'ok');
    }

    app('router')->getRoutes()->refreshNameLookups();

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('/{tenant}/api/listed1, /{tenant}/api/listed2')
        ->doesntExpectOutputToContain('/{tenant}/api/listed7')
        ->expectsOutputToContain(' more. API clients')
        ->assertExitCode(0);
});

it('lists five routes with their own tenant parameter and counts the others', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    foreach (range(1, 7) as $i) {
        app('router')->get("{_tenant}/panel{$i}/{tenant}", fn () => 'ok')->setAction([
            'uses' => fn () => 'ok',
            Bit16\EasyMultitenancy\Routing\TenantParameter::ACTION_KEY => '_tenant',
        ]);
    }

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('/{_tenant}/panel1/{tenant}, /{_tenant}/panel2/{tenant}')
        ->doesntExpectOutputToContain('/{_tenant}/panel7/{tenant}')
        ->expectsOutputToContain('/{_tenant}/panel5/{tenant} and 2 more')
        ->assertExitCode(0);
});

it('gives the paths of the app relative to its folder', function () {
    $this->app->setBasePath(dirname(__DIR__, 2));

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('{tenant}/legacy/{item} → closure in tests/TestCase.php:')
        ->assertExitCode(1);
});

// Round 9: what changed in 2.0 that the check can find in the code of the app.
it('flags app classes overriding methods of the package that changed and calls to beginJob() alone', function () {
    file_put_contents($this->scanPath.'/Manager.php', <<<'PHP'
        <?php
        class Manager extends \Bit16\EasyMultitenancy\Managers\TenantManager
        {
            protected function setCachePrefix(string $tenant): void {}
            public function forget(): void {}
        }
        PHP);
    file_put_contents($this->scanPath.'/Worker.php', <<<'PHP'
        <?php
        app(QueueTenantInjector::class)->beginJob($job);
        PHP);
    file_put_contents($this->scanPath.'/StrictWorker.php', <<<'PHP'
        <?php
        $injector->beginJob($job);
        $injector->failJobWithoutTenant($job);
        PHP);
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Manager.php:4 overrides TenantManager::setCachePrefix(), which 2.0 no longer has nor calls')
        ->expectsOutputToContain('Manager.php:5 overrides TenantManager::forget(), whose signature changed in 2.0: forget(bool $keepOpenTransaction = false): void')
        ->expectsOutputToContain('Worker.php:2 calls QueueTenantInjector::beginJob()')
        ->doesntExpectOutputToContain('StrictWorker.php')
        ->assertExitCode(1);
});

// Round 10 (Neon N1): an override already written for 2.0 passes, also with
// other names for the parameters, types written with their namespace, a
// return type narrower than the package's, or an optional parameter more.
it('passes app classes overriding the methods that changed once their signatures are those of 2.0', function () {
    file_put_contents($this->scanPath.'/Manager.php', <<<'PHP'
        <?php
        class Manager extends \Bit16\EasyMultitenancy\Managers\TenantManager
        {
            public function forget(bool $keep = false): void { parent::forget($keep); }
        }
        PHP);
    file_put_contents($this->scanPath.'/Injector.php', <<<'PHP'
        <?php
        use Bit16\EasyMultitenancy\Queue\QueueTenantInjector;
        class Injector extends QueueTenantInjector
        {
            protected function leaveTenant(
                bool $keepOpenTransaction = false,
            ): void {
                parent::leaveTenant($keepOpenTransaction);
            }
        }
        PHP);
    file_put_contents($this->scanPath.'/Urls.php', <<<'PHP'
        <?php
        class Urls extends \Bit16\EasyMultitenancy\TenantUrlGenerator
        {
            protected function resolveTenant(): ?string { return null; }
            protected function prefixGeneratedUrl(string $url, string $tenant, bool $absolute, ?string $extra = null): string { return $url; }
        }
        PHP);
    file_put_contents($this->scanPath.'/Create.php', <<<'PHP'
        <?php
        class Create extends \Bit16\EasyMultitenancy\Commands\CreateTenantCommand
        {
            protected function createDefaultUser(string $tenant, string $email, ?string $password = null): array { return []; }
        }
        PHP);
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('overrides')
        ->assertExitCode(0);
});

it('flags the overrides still written for 1.x', function (string $class, string $method, string $declaration) {
    file_put_contents($this->scanPath.'/Overriding.php', "<?php\nclass Overriding extends {$class}\n{\n    {$declaration} {}\n}\n");
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain("Overriding.php:4 overrides {$method}(), whose signature changed in 2.0")
        ->assertExitCode(1);
})->with([
    'leaveTenant()' => ['\\Bit16\\EasyMultitenancy\\Queue\\QueueTenantInjector', 'QueueTenantInjector::leaveTenant', 'protected function leaveTenant(): void'],
    'resolveTenant($parameter)' => ['\\Bit16\\EasyMultitenancy\\TenantUrlGenerator', 'TenantUrlGenerator::resolveTenant', 'protected function resolveTenant(string $parameter): ?string'],
    'prefixGeneratedUrl() without $absolute' => ['\\Bit16\\EasyMultitenancy\\TenantUrlGenerator', 'TenantUrlGenerator::prefixGeneratedUrl', 'protected function prefixGeneratedUrl(string $url, string $tenant): string'],
    'createDefaultUser(): ?array' => ['\\Bit16\\EasyMultitenancy\\Commands\\CreateTenantCommand', 'CreateTenantCommand::createDefaultUser', 'protected function createDefaultUser(string $tenant, string $email, ?string $password = null): ?array'],
    'forget(string)' => ['\\Bit16\\EasyMultitenancy\\Managers\\TenantManager', 'TenantManager::forget', 'public function forget(string $keep = \'\'): void'],
]);

// Round 11: PHP itself says whether an override is compatible with the
// method of 2.0 (the class is declared in a process of its own). The check
// flags what PHP refuses, and only that: a wider parameter type, an
// attribute, a comment in the signature are taken.
it('flags the overrides PHP refuses, and only those', function (string $class, string $declaration, bool $taken) {
    $method = (string) preg_replace('/^.*function (\w+)\(.*$/', '$1', $declaration);
    file_put_contents($this->scanPath.'/Overriding.php', "<?php\nclass Overriding extends \\Bit16\\EasyMultitenancy\\".match ($class) {
        'TenantManager' => 'Managers\\',
        'QueueTenantInjector' => 'Queue\\',
        'CreateTenantCommand' => 'Commands\\',
        default => '',
    }."{$class}\n{\n    const KEEP = false;\n\n    {$declaration} {}\n}\n");
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $exitCode = Artisan::call('tenant:upgrade-check', ['--path' => [$this->scanPath]]);
    $output = Artisan::output();

    expect([str_contains($output, "Overriding.php:6 overrides {$class}::{$method}(), whose signature changed in 2.0"), $exitCode])
        ->toBe([! $taken, $taken ? 0 : 1]);
})->with([
    'forget: 2.0' => ['TenantManager', 'public function forget(bool $keepOpenTransaction = false): void', true],
    'forget: 1.x' => ['TenantManager', 'public function forget(): void', false],
    'forget: required' => ['TenantManager', 'public function forget(bool $keep): void', false],
    'forget: no return type' => ['TenantManager', 'public function forget(bool $keep = false)', false],
    'forget: untyped' => ['TenantManager', 'public function forget($keep = false): void', true],
    'forget: mixed' => ['TenantManager', 'public function forget(mixed $keep = false): void', true],
    'forget: nullable (wider)' => ['TenantManager', 'public function forget(?bool $keep = false): void', true],
    'forget: union (wider)' => ['TenantManager', 'public function forget(bool|int $keep = false): void', true],
    'forget: narrower (true)' => ['TenantManager', 'public function forget(true $keep = true): void', false],
    'forget: variadic more' => ['TenantManager', 'public function forget(bool $keep = false, string ...$more): void', true],
    'forget: constant default' => ['TenantManager', 'public function forget(bool $keep = self::KEEP): void', true],
    'forget: attribute' => ['TenantManager', 'public function forget(#[\\SensitiveParameter] bool $keep = false): void', true],
    'forget: comment with a comma' => ['TenantManager', 'public function forget(bool $keep = false /* kept, or not */): void', true],
    'forget: protected' => ['TenantManager', 'protected function forget(bool $keep = false): void', false],
    'forget: static' => ['TenantManager', 'public static function forget(bool $keep = false): void', false],
    'forget: by reference' => ['TenantManager', 'public function forget(bool &$keep = false): void', false],
    'leaveTenant: public' => ['QueueTenantInjector', 'public function leaveTenant(bool $keepOpenTransaction = false): void', true],
    'leaveTenant: 1.x' => ['QueueTenantInjector', 'protected function leaveTenant(): void', false],
    'resolveTenant: 1.x' => ['TenantUrlGenerator', 'protected function resolveTenant(string $parameter): ?string', false],
    'resolveTenant: 1.x made optional' => ['TenantUrlGenerator', 'protected function resolveTenant(string $parameter = \'tenant\'): ?string', true],
    'resolveTenant: string' => ['TenantUrlGenerator', 'protected function resolveTenant(): string', true],
    'resolveTenant: null|string' => ['TenantUrlGenerator', 'protected function resolveTenant(): null|string', true],
    'resolveTenant: mixed' => ['TenantUrlGenerator', 'protected function resolveTenant(): mixed', false],
    'prefixGeneratedUrl: 1.x' => ['TenantUrlGenerator', 'protected function prefixGeneratedUrl(string $url, string $tenant): string', false],
    'prefixGeneratedUrl: optional' => ['TenantUrlGenerator', 'protected function prefixGeneratedUrl(string $url, string $tenant, bool $absolute = true): string', true],
    'prefixGeneratedUrl: wider' => ['TenantUrlGenerator', 'protected function prefixGeneratedUrl(string|\\Stringable $url, string $tenant, bool $absolute): string', true],
    'prefixGeneratedUrl: other order' => ['TenantUrlGenerator', 'protected function prefixGeneratedUrl(string $url, bool $absolute, string $tenant): string', false],
    'prefixGeneratedUrl: ?string returned' => ['TenantUrlGenerator', 'protected function prefixGeneratedUrl(string $url, string $tenant, bool $absolute): ?string', false],
    'createDefaultUser: 1.x' => ['CreateTenantCommand', 'protected function createDefaultUser(string $tenant, string $email, ?string $password = null): ?array', false],
    'createDefaultUser: array' => ['CreateTenantCommand', 'protected function createDefaultUser(string $tenant, string $email, ?string $password = null): array', true],
    'createDefaultUser: string|array' => ['CreateTenantCommand', 'protected function createDefaultUser(string $tenant, string $email, string|null $password = null): string|array', true],
    'createDefaultUser: implicit nullable' => ['CreateTenantCommand', 'protected function createDefaultUser(string $tenant, string $email, string $password = null): array|string', true],
    'createDefaultUser: not nullable' => ['CreateTenantCommand', 'protected function createDefaultUser(string $tenant, string $email, string $password = \'\'): array|string', false],
    'createDefaultUser: default with a comma' => ['CreateTenantCommand', 'protected function createDefaultUser(string $tenant, string $email, ?string $password = null, string $roles = \'admin,editor\'): array|string', true],
    'createDefaultUser: default array' => ['CreateTenantCommand', 'protected function createDefaultUser(string $tenant, string $email, ?string $password = null, array $roles = [\'admin\', \'editor\']): array|string', true],
]);

// The declaration PHP reads, not a comment quoting the signature of 2.0.
it('reads the declaration of the method, not a comment quoting it', function () {
    file_put_contents($this->scanPath.'/Manager.php', <<<'PHP'
        <?php
        class Manager extends \Bit16\EasyMultitenancy\Managers\TenantManager
        {
            // 2.0: public function forget(bool $keepOpenTransaction = false): void
            public function forget(): void {}
        }
        PHP);
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Manager.php:5 overrides TenantManager::forget(), whose signature changed')
        ->assertExitCode(1);
});

// PHP stops at the first override it refuses: only that one is flagged, the
// others are checked once it is fixed.
it('flags only the override PHP refuses in a class overriding two methods', function () {
    file_put_contents($this->scanPath.'/Urls.php', <<<'PHP'
        <?php
        class Urls extends \Bit16\EasyMultitenancy\TenantUrlGenerator
        {
            protected function resolveTenant(string $parameter): ?string { return null; }
            protected function prefixGeneratedUrl(string $url, string $tenant, bool $absolute): string { return $url; }
        }
        PHP);
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Urls.php:4 overrides TenantUrlGenerator::resolveTenant()')
        ->doesntExpectOutputToContain('prefixGeneratedUrl')
        ->assertExitCode(1);
});

// A class PHP cannot declare alone (an interface missing) is not known to be
// compatible: flagged, as without the check.
it('flags the overrides of a class PHP cannot declare for another reason', function () {
    file_put_contents($this->scanPath.'/Manager.php', <<<'PHP'
        <?php
        class Manager extends \Bit16\EasyMultitenancy\Managers\TenantManager implements \App\Missing\Contract
        {
            public function forget(bool $keep = false): void {}
        }
        PHP);
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Manager.php:4 overrides TenantManager::forget(), whose signature changed')
        ->assertExitCode(1);
});

it('notes the uses of once(), of paths left out of the CSRF check, of the route of Cashier and of a Content Security Policy', function () {
    file_put_contents($this->scanPath.'/app.php', <<<'PHP'
        <?php
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
        $settings = once(fn () => Setting::all());
        $url = route('cashier.webhook');
        $response->headers->set('Content-Security-Policy', "default-src 'self'");
        PHP);
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('app.php use once()')
        ->expectsOutputToContain('The paths left out of the CSRF check (')
        ->expectsOutputToContain("link route('cashier.webhook')")
        ->expectsOutputToContain('does not call Vite::useCspNonce()')
        ->assertExitCode(0);

    file_put_contents($this->scanPath.'/AppServiceProvider.php', "<?php\nVite::useCspNonce();\n");

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('useCspNonce')
        ->assertExitCode(0);
});

it('notes the scheduled commands whose locks take new names', function () {
    app(\Illuminate\Console\Scheduling\Schedule::class)->command('reports:send')->daily()->withoutOverlapping()->everyTenant();
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('the locks of withoutOverlapping() and onOneServer() take new names: reports:send')
        ->assertExitCode(0);
});

it('flags well-known URLs served in each tenant by a published config', function () {
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/.well-known/passkey-endpoints', fn () => '{}');
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain("add '.well-known/*' to routes.excluded_patterns")
        ->assertExitCode(1);
});

it('notes the tests of the app using tenants without the testing trait', function () {
    config()->set('easy-multitenancy.testing.tenants_only_with_trait', true);
    $this->app->setBasePath($this->tenantPath);
    mkdir($this->tenantPath.'/tests/Feature', 0755, true);
    file_put_contents($this->tenantPath.'/tests/Feature/OrdersTest.php', "<?php\nTenant::identify('acme');\n");
    file_put_contents($this->tenantPath.'/tests/Feature/InvoicesTest.php', "<?php\nuse InteractsWithTenants;\nTenant::identify('acme');\n");
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('without the InteractsWithTenants trait: tests/Feature/OrdersTest.php.')
        ->assertExitCode(0);

    file_put_contents($this->tenantPath.'/tests/Pest.php', "<?php\nuses(InteractsWithTenants::class)->in('Feature');\n");

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->doesntExpectOutputToContain('InteractsWithTenants')
        ->assertExitCode(0);
});

it('speaks the language of the app', function () {
    app()->setLocale('it');

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Azioni delle rotte che si aspettano ancora il tenant come argomento')
        ->expectsOutputToContain('{tenant}/legacy/{item} → closure in')
        ->assertExitCode(1);
});
