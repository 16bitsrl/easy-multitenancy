<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

/*
 * Shared hosting without cron: schedule:run called from a web request (a
 * route pinged by an external service). The tasks run in every tenant as
 * from the console.
 */

beforeEach(function () {
    $_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';
    putenv('APP_RUNNING_IN_CONSOLE=false');

    $this->refreshApplication();
    // As outside tests, where the console kernel always dispatches them.
    $this->app->make(Kernel::class)->rerouteSymfonyCommandEvents();
    config()->set('easy-multitenancy.database.path', $this->tenantPath);
    config()->set('cache.default', 'array');

    $this->createTenant('acme');
    $this->createTenant('globex');
});

afterEach(function () {
    unset($_ENV['APP_RUNNING_IN_CONSOLE'], $_SERVER['APP_RUNNING_IN_CONSOLE']);
    putenv('APP_RUNNING_IN_CONSOLE');
});

it('runs the scheduled tasks in every tenant when schedule:run is called from a web request', function () {
    expect(app()->runningInConsole())->toBeFalse();

    $seen = [];
    app(Schedule::class)->call(function () use (&$seen) {
        $seen[] = Tenant::current() ?? 'central';
    })->everyMinute();

    // Added after the routes were set up: left central.
    app('router')->middleware('web')->get('cron', fn () => 'exit:'.Artisan::call('schedule:run'));

    $this->get('/cron')->assertOk()->assertSee('exit:0');

    expect($seen)->toBe(['acme', 'globex']);
});
