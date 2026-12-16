<?php

use Bit16\EasyMultitenancy\Facades\Tenant;

it('rejects invalid tenant create names instead of stripping characters', function () {
    $this->artisan('tenant:create', [
        'name' => '../../etc/passwd',
        '--no-user' => true,
    ])->assertExitCode(1);

    expect(Tenant::exists('etcpasswd'))->toBeFalse();
});

it('rejects tenant names that collide with reserved paths', function (string $name) {
    $this->artisan('tenant:create', [
        'name' => $name,
        '--no-user' => true,
    ])->assertExitCode(1);

    expect(Tenant::exists($name))->toBeFalse();
})->with(['horizon', 'up', 'pricing']);

it('rejects tenant names taken by the first segment of the app routes', function (string $name) {
    // "/settings/profile" would read as the "profile" page of a tenant named
    // "settings", and the frontend could not tell its paths apart.
    $this->artisan('tenant:create', [
        'name' => $name,
        '--no-user' => true,
    ])->expectsOutputToContain('reserved')->assertExitCode(1);

    expect(Tenant::exists($name))->toBeFalse()
        ->and(Tenant::isReserved($name))->toBeTrue();
})->with(['dashboard', 'login', 'session', 'admin', 'posts', 'stream']);

it('rejects tenant names taken by routes left unprefixed or by public files', function (string $name) {
    // Asset routes such as Livewire's "livewire-<hash>/livewire.js" or Flux's
    // "flux/flux.js" stay central, as do the folders of public/.
    $this->app->usePublicPath($this->tenantPath.'/public');
    mkdir($this->tenantPath.'/public/build', 0755, true);
    mkdir($this->tenantPath.'/public/storage', 0755, true);

    $this->artisan('tenant:create', [
        'name' => $name,
        '--no-user' => true,
    ])->expectsOutputToContain('reserved')->assertExitCode(1);

    expect(Tenant::exists($name))->toBeFalse();
})->with(['livewire-3cf89dd2', 'flux', 'build', 'storage']);

it('rejects renaming a tenant to a name taken by a public folder', function () {
    $this->createTenant('acme');
    $this->app->usePublicPath($this->tenantPath.'/public');
    mkdir($this->tenantPath.'/public/build', 0755, true);

    $this->artisan('tenant:rename', ['from' => 'acme', 'to' => 'build', '--force' => true])->assertExitCode(1);

    expect(Tenant::exists('acme'))->toBeTrue();
});

it('does not overwrite an existing tenant database', function () {
    $this->createTenant('acme');

    $this->artisan('tenant:create', [
        'name' => 'acme',
        '--no-user' => true,
    ])->assertExitCode(1);

    expect(Tenant::exists('acme'))->toBeTrue();
});

it('creates the tenant without a user when the configured user model is not an Eloquent model', function () {
    config()->set('auth.providers.users.model', \stdClass::class);

    $this->artisan('tenant:create', ['name' => 'acme'])
        ->expectsQuestion('Admin email address', 'admin@acme.test')
        ->expectsQuestion('Admin password (leave blank to generate)', '')
        ->expectsOutputToContain('User model not found')
        ->assertExitCode(0);

    expect(Tenant::exists('acme'))->toBeTrue();
});

it('creates the default admin user in the new tenant database', function () {
    app('migrator')->path(\Orchestra\Testbench\default_migration_path());

    $this->artisan('tenant:create', ['name' => 'acme'])
        ->expectsQuestion('Admin email address', 'admin@acme.test')
        ->expectsQuestion('Admin password (leave blank to generate)', 'secret-password')
        ->assertExitCode(0);

    Tenant::identify('acme');

    $user = \Illuminate\Foundation\Auth\User::query()->where('email', 'admin@acme.test')->first();

    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('Acme')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(\Illuminate\Support\Facades\Hash::check('secret-password', $user->password))->toBeTrue();
});

it('keeps the tenant when its login URL cannot be shown', function () {
    app('migrator')->path(\Orchestra\Testbench\default_migration_path());
    // A login route with a parameter of its own (a panel of Filament with
    // tenancy), in an app with its own central home.
    $routes = new Illuminate\Routing\RouteCollection();

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if ($route->getName() !== 'login' && $route->getActionName() !== Bit16\EasyMultitenancy\Http\Controllers\CentralHomeController::class.'@show') {
            $routes->add($route);
        }
    }

    app('router')->setRoutes($routes);
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/app/{team}/login', fn () => 'login')->name('login');
    app('router')->getRoutes()->refreshNameLookups();

    $this->artisan('tenant:create', ['name' => 'acme'])
        ->expectsQuestion('Admin email address', 'admin@acme.test')
        ->expectsQuestion('Admin password (leave blank to generate)', 'secret-password')
        ->expectsOutputToContain('Tenant created successfully')
        ->doesntExpectOutputToContain('Rolled back')
        ->assertExitCode(0);

    expect(Tenant::exists('acme'))->toBeTrue();
});

it('creates the default user in a users table without the columns of the starter kits', function () {
    app('migrator')->path(__DIR__.'/../Fixtures/migrations-users-unverified');

    $this->artisan('tenant:create', ['name' => 'acme'])
        ->expectsQuestion('Admin email address', 'admin@acme.test')
        ->expectsQuestion('Admin password (leave blank to generate)', 'secret-password')
        ->expectsOutputToContain('Tenant created successfully!')
        ->assertExitCode(0);

    Tenant::identify('acme');

    $user = \Illuminate\Foundation\Auth\User::query()->where('email', 'admin@acme.test')->first();

    expect($user)->not->toBeNull()
        ->and(\Illuminate\Support\Facades\Hash::check('secret-password', $user->password))->toBeTrue();
});

it('says at the end how to add a user when the app needs more to create one', function () {
    app('migrator')->path(__DIR__.'/../Fixtures/migrations-users-strict');

    $this->artisan('tenant:create', ['name' => 'acme'])
        ->expectsQuestion('Admin email address', 'admin@acme.test')
        ->expectsQuestion('Admin password (leave blank to generate)', 'secret-password')
        ->expectsOutputToContain("Tenant 'acme' was created without a user")
        ->expectsOutputToContain('NOT NULL constraint failed: users.organization_id')
        ->doesntExpectOutputToContain('insert into')
        ->expectsOutputToContain('php artisan tenant:run "<command>" --tenant=acme')
        ->assertExitCode(0);

    expect(Tenant::exists('acme'))->toBeTrue();
});

// BookStack: its migrations are written for MySQL, and tenant:create failed
// on the first one with nothing but the error of SQLite.
it('tells why tenant:create fails on migrations SQLite does not run', function () {
    app('migrator')->path(dirname(__DIR__).'/Fixtures/migrations-mysql');

    $this->artisan('tenant:create', ['name' => 'acme', '--no-user' => true])
        ->expectsOutputToContain('Each tenant has a SQLite database')
        ->assertExitCode(1);

    expect(Tenant::exists('acme'))->toBeFalse();
});
