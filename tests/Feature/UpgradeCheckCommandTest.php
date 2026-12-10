<?php

use Illuminate\Support\Facades\View;

/*
 * tenant:upgrade-check points at the code an app must change when moving to
 * v1, and exits with a failure code while anything is left to fix.
 */

beforeEach(function () {
    $this->scanPath = $this->tenantPath.'/app';
    mkdir($this->scanPath, 0755, true);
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

it('flags code that reads the tenant from the URL defaults', function () {
    file_put_contents($this->scanPath.'/Links.php', <<<'PHP'
        <?php
        $tenant = URL::getDefaultParameters()['tenant'];
        $tenant = url()->getDefaultParameters() [ "tenant" ] ?? null;
        $team = URL::getDefaultParameters()['team'];
        PHP);

    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Links.php:2 reads the tenant from the URL defaults')
        ->expectsOutputToContain('Links.php:3 reads the tenant from the URL defaults')
        ->doesntExpectOutputToContain('Links.php:4')
        ->assertExitCode(1);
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
        ->expectsOutputToContain('dashboard')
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
