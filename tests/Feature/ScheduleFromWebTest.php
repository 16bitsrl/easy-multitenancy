<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

use function Illuminate\Support\defer;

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

// R7-8: what the cron request deferred (a middleware of the app,
// Cache::flexible()...) belongs to the request, never to a tenant. Laravel
// itself drops it when a command called from a web request finishes
// (Artisan::call() outside the console), with or without the package.
it('never runs in a tenant what the request calling schedule:run deferred', function () {
    $seen = [];

    app(Schedule::class)->call(function () use (&$seen) {
        defer(function () use (&$seen) {
            $seen[] = 'task deferred in '.Tenant::current();
        });
    })->everyMinute();

    app('router')->middleware('web')->get('cron', function () use (&$seen) {
        defer(function () use (&$seen) {
            $seen[] = 'request deferred in '.(Tenant::current() ?? 'central');
        });

        Artisan::call('schedule:run');
        $seen[] = 'schedule done';

        return 'ok';
    });

    $this->get('/cron')->assertOk();

    expect(array_slice($seen, 0, 3))->toBe(['task deferred in acme', 'task deferred in globex', 'schedule done'])
        ->and($seen)->not->toContain('request deferred in acme');
});

// R7-8b: the scoped services of the request (the Context, Livewire, the
// app's own).
it('keeps the scoped services of the request calling schedule:run or tenant:run', function (string $command) {
    app()->scoped('request.state', fn () => new stdClass());
    app(Schedule::class)->call(fn () => app('request.state')->user = 'a task')->everyMinute();
    Artisan::command('touch-state', fn () => app('request.state')->user = 'a command');

    app('router')->middleware('web')->get('cron', function () use ($command) {
        app('request.state')->user = 'the cron user';

        Artisan::call($command);

        return app('request.state')->user ?? 'lost';
    });

    $this->get('/cron')->assertOk()->assertSee('the cron user');
})->with(['schedule:run', 'tenant:run touch-state']);

// R7-9: a page of a tenant calling schedule:run or tenant:run goes on in
// its tenant, as it configured it.
it('gives the request of a tenant its tenant back as the request configured it', function (string $command) {
    $identified = 0;
    Event::listen(TenantIdentified::class, function () use (&$identified) {
        $identified++;
    });

    app(Schedule::class)->call(fn () => null)->everyMinute();
    Artisan::command('noop', fn () => 0);

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/cron', function () use ($command) {
        config()->set('mail.from.address', 'set-by-the-request@acme.example');

        Artisan::call($command);

        return [
            'tenant' => Tenant::current(),
            'from' => config('mail.from.address'),
        ];
    });

    expect($this->get('/acme/cron')->assertOk()->json())->toBe([
        'tenant' => 'acme',
        'from' => 'set-by-the-request@acme.example',
    ]);

    // acme for the request, then acme and globex for the tasks.
    expect($identified)->toBe(3);
})->with(['schedule:run', 'tenant:run noop']);
