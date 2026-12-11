<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordGlobalJob;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordOptedOutJob;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantJob;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\ProcessUtils;

/*
 * In the app before the package, every scheduled task worked on the app's
 * database, which is now the database of each tenant: schedule:run runs them
 * in every tenant. Tasks of the infrastructure (queues, Horizon, backups...)
 * and tasks marked with inCentral() run once, outside tenants.
 */

// The schedule is set up when a schedule:* command starts, as in a real console run.
uses(WithConsoleEvents::class);

beforeEach(function () {
    config()->set('cache.default', 'array');
    $this->createTenant('acme');
    $this->createTenant('globex');

    $this->seen = [];
});

function schedule(): Schedule
{
    return app(Schedule::class);
}

it('runs scheduled callbacks in every tenant', function () {
    schedule()->call(fn () => $this->seen[] = Tenant::current() ?? 'central')->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['acme', 'globex'])
        ->and(Tenant::current())->toBeNull();
});

it('runs callbacks marked as central once outside tenants', function () {
    schedule()->call(fn () => $this->seen[] = Tenant::current() ?? 'central')->everyMinute()->inCentral();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['central']);
});

it('dispatches scheduled jobs in every tenant, global jobs once', function () {
    config()->set('queue.default', 'sync');
    schedule()->job(new RecordTenantJob())->everyMinute();
    schedule()->job(new RecordGlobalJob())->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect(RecordTenantJob::$seen)->toBe(['acme', 'globex'])
        ->and(RecordGlobalJob::$seen)->toBe([null]);
});

it('dispatches global jobs once also when named or described', function () {
    config()->set('queue.default', 'sync');
    schedule()->job(new RecordGlobalJob())->everyMinute()->name('nightly-cleanup');
    schedule()->job(RecordGlobalJob::class)->everyMinute()->description('Clean up every tenant');

    $this->artisan('schedule:run')->assertExitCode(0);

    expect(RecordGlobalJob::$seen)->toBe([null, null]);
});

it('dispatches once the jobs kept out of tenants with $tenantAware = false', function () {
    config()->set('queue.default', 'sync');
    RecordOptedOutJob::$seen = [];
    schedule()->job(new RecordOptedOutJob())->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect(RecordOptedOutJob::$seen)->toBe([null]);
});

it('dispatches once the jobs given by class with $tenantAware = false', function () {
    config()->set('queue.default', 'sync');
    RecordOptedOutJob::$seen = [];
    schedule()->job(RecordOptedOutJob::class)->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect(RecordOptedOutJob::$seen)->toBe([null]);
});

it('dispatches once the jobs of queue.excluded_jobs and queue.excluded_patterns', function (string $key, string $value) {
    config()->set('queue.default', 'sync');
    config()->set('easy-multitenancy.queue.'.$key, [$value]);
    schedule()->job(new RecordTenantJob())->everyMinute();
    schedule()->job(RecordTenantJob::class)->everyMinute()->name('by class');

    $this->artisan('schedule:run')->assertExitCode(0);

    expect(RecordTenantJob::$seen)->toBe([null, null]);
})->with([
    'class name' => ['excluded_jobs', RecordTenantJob::class],
    'pattern' => ['excluded_patterns', 'Bit16\\EasyMultitenancy\\Tests\\Fixtures\\Record*'],
]);

// A task written for the previous releases, looping over the tenants itself
// (the only way to run a callback in tenants in 1.x).
it('runs once a callback entering the tenants itself, and warns', function () {
    $this->createTenant('initech');
    Log::spy();

    schedule()->call(function () {
        foreach (Tenant::all() as $tenant) {
            Tenant::identify($tenant);
            $this->seen[] = $tenant;
            Tenant::forget();
        }
    })->everyMinute()->name('digest');

    $this->artisan('schedule:run');

    expect($this->seen)->toBe(['acme', 'globex', 'initech'])
        ->and(Tenant::current())->toBeNull();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, '->inCentral()') && $context['task'] === 'digest')->once();
});

it('runs in every tenant a callback running a global job synchronously', function () {
    config()->set('queue.default', 'sync');

    schedule()->call(function () {
        RecordGlobalJob::dispatchSync();
        $this->seen[] = Tenant::current();
    })->everyMinute();

    $this->artisan('schedule:run');

    expect($this->seen)->toBe(['acme', 'globex'])
        ->and(RecordGlobalJob::$seen)->toBe([null, null]);
});

it('collects the garbage of the sessions once, unless they are in the tenant databases', function () {
    $event = schedule()->command('session:garbage-collect')->daily();
    $this->artisan('schedule:list')->assertExitCode(0);

    expect($event->command)->toBe(Application::formatCommandString('session:garbage-collect'));

    config()->set('easy-multitenancy.session.use_tenant_db', true);
    $inTenants = schedule()->command('session:garbage-collect')->hourly();
    $this->artisan('schedule:list')->assertExitCode(0);

    expect($inTenants->command)->toBe(Application::formatCommandString('tenant:run '.ProcessUtils::escapeArgument('session:garbage-collect')));
});

it('keeps running in the other tenants when a callback fails in one, and reports the failure', function () {
    schedule()->call(function () {
        $this->seen[] = Tenant::current();

        throw_if(Tenant::current() === 'acme', new RuntimeException('failed in acme'));
    })->everyMinute()->name('flaky');

    $this->artisan('schedule:run');

    expect($this->seen)->toBe(['acme', 'globex']);
});

it('runs scheduled artisan commands through tenant:run, central ones as they are', function () {
    $tenantCommand = schedule()->command('cachet:publish-scheduled', ['--model' => 'App\Models\Incident'])->everyMinute();
    $central = schedule()->command('queue:prune-failed')->daily();
    $marked = schedule()->command('reports:send')->daily()->inCentral();
    $shell = schedule()->exec('touch /tmp/never')->daily();
    $explicit = schedule()->command('tenant:run "reports:send"')->daily();

    $this->artisan('schedule:list')->assertExitCode(0);

    // As the scheduler writes it: in single quotes, or double quotes on Windows.
    $inner = 'cachet:publish-scheduled --model='.ProcessUtils::escapeArgument('App\\Models\\Incident');

    expect($tenantCommand->command)->toBe(Application::formatCommandString('tenant:run '.ProcessUtils::escapeArgument($inner)))
        ->and($central->command)->toBe(Application::formatCommandString('queue:prune-failed'))
        ->and($marked->command)->toBe(Application::formatCommandString('reports:send'))
        ->and($shell->command)->toBe('touch /tmp/never')
        ->and($explicit->command)->toBe(Application::formatCommandString('tenant:run "reports:send"'));

    // Another schedule:* command (schedule:finish of a background task) sees
    // the same command, and so the same mutex.
    $mutex = $tenantCommand->mutexName();
    $this->artisan('schedule:list')->assertExitCode(0);

    expect($tenantCommand->mutexName())->toBe($mutex);
});

it('runs a scheduled artisan command in a process for every tenant', function () {
    $log = $this->tenantPath.'/schedule.log';
    // The command runs in a process of its own, which finds the tenants of
    // this test through the environment.
    // The process boots the skeleton of Testbench, which finds the classes
    // and the package through its own vendor folder: a link to the
    // package's one, which the testbench command removes once done (absent
    // on a fresh install, as in CI). With the link in place, package:discover
    // keeps it and lists the package for the skeleton.
    if (! is_file(base_path('vendor/autoload.php'))) {
        $root = dirname(__DIR__, 2);
        (new Filesystem())->link($root.DIRECTORY_SEPARATOR.'vendor', base_path('vendor'));
        Process::path($root)->run([PHP_BINARY, 'vendor/bin/testbench', 'package:discover'])->throw();
    }

    putenv('TENANT_DB_PATH='.$this->tenantPath);
    $_SERVER['TENANT_DB_PATH'] = $this->tenantPath;

    try {
        schedule()->command('env')->everyMinute()->sendOutputTo($log);

        $this->artisan('schedule:run')->assertExitCode(0);
    } finally {
        putenv('TENANT_DB_PATH');
        unset($_SERVER['TENANT_DB_PATH']);
    }

    expect(file_get_contents($log))
        ->toContain("Running in tenant 'acme'")
        ->toContain("Running in tenant 'globex'")
        ->toContain('The application environment is');
});

it('runs a command of the infrastructure in every tenant when marked', function () {
    $event = schedule()->command('cache:prune-stale-tags')->hourly()->everyTenant();
    $central = schedule()->command('queue:prune-batches')->daily()->everyTenant()->inCentral();

    $this->artisan('schedule:list')->assertExitCode(0);

    expect($event->command)->toBe(Application::formatCommandString('tenant:run '.ProcessUtils::escapeArgument('cache:prune-stale-tags')))
        ->and($central->command)->toBe(Application::formatCommandString('queue:prune-batches'));
});

// Pulse records the tasks run in each tenant on the central connection, and
// its own commands (pulse:check, pulse:work, pulse:clear) stay central.
it('keeps the commands and the entries of Pulse central', function () {
    config()->set('pulse.storage.database', ['connection' => null]);
    $central = app('db')->getDefaultConnection();
    $check = schedule()->command('pulse:check')->everyMinute()->skip(fn () => true);
    $clear = schedule()->command('pulse:clear --force')->everyMinute()->skip(fn () => true);
    schedule()->call(fn () => $this->seen[] = (Tenant::current() ?? 'central').' '.config('pulse.storage.database.connection'))->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($check->command)->toBe(Application::formatCommandString('pulse:check'))
        ->and($clear->command)->toBe(Application::formatCommandString('pulse:clear --force'))
        ->and($this->seen)->toBe(["acme {$central}", "globex {$central}"])
        ->and(config('pulse.storage.database.connection'))->toBeNull();
});

it('leaves the schedule as it is when tenant scheduling is turned off', function () {
    config()->set('easy-multitenancy.schedule.tenant_aware', false);
    schedule()->call(fn () => $this->seen[] = Tenant::current() ?? 'central')->everyMinute();
    $command = schedule()->command('reports:send')->daily();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['central'])
        ->and($command->command)->toBe(Application::formatCommandString('reports:send'));
});

it('fails tenant:upgrade-check until the tasks of the app now run in every tenant are marked', function () {
    schedule()->command('reports:send')->daily();
    schedule()->command('queue:prune-failed')->daily();
    schedule()->call(fn () => null)->daily()->name('cleanup')->inCentral();
    schedule()->call(fn () => null)->daily()->name('refresh-stats');
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath]])
        ->expectsOutputToContain('Scheduled tasks of the app now run in every tenant')
        ->expectsOutputToContain('reports:send')
        ->expectsOutputToContain('refresh-stats')
        ->expectsOutputToContain('->everyTenant()')
        ->doesntExpectOutputToContain('2>&1')
        ->doesntExpectOutputToContain('queue:prune-failed')
        ->doesntExpectOutputToContain('cleanup')
        ->assertExitCode(1);
});

it('passes tenant:upgrade-check once the tasks of the app are marked', function () {
    schedule()->command('reports:send')->daily()->everyTenant();
    schedule()->call(fn () => null)->daily()->name('cleanup')->inCentral();
    schedule()->job(new RecordTenantJob())->daily()->everyTenant();
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath]])
        ->doesntExpectOutputToContain('Scheduled tasks')
        ->assertExitCode(0);
});

// Libraries register their own tasks (Cachet's notifications, the
// framework's model:prune): the app cannot mark them, and they work on the
// data the app had, now in each tenant.
it('only notes in tenant:upgrade-check the tasks of libraries now run in every tenant', function () {
    schedule()->command('model:prune')->daily();
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath]])
        ->expectsOutputToContain('Scheduled tasks of libraries now run in every tenant')
        ->expectsOutputToContain('model:prune')
        ->assertExitCode(0);
});

it('names once in tenant:upgrade-check the scheduled jobs of the same class', function () {
    schedule()->job(new RecordTenantJob())->daily();
    schedule()->job(new RecordTenantJob())->hourly();
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath]])
        ->expectsOutputToContain(RecordTenantJob::class.' (2 tasks)')
        ->assertExitCode(1);
});

it('tells in tenant:upgrade-check to keep central the callbacks entering the tenants themselves', function () {
    schedule()->call(function () {
        foreach (Tenant::all() as $tenant) {
            Tenant::identify($tenant);
            Tenant::forget();
        }
    })->daily()->name('digest');
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath]])
        ->expectsOutputToContain('digest (enters the tenants itself: mark it ->inCentral())')
        ->assertExitCode(1);
});

// R7-6: a task marked to run in every tenant, reporting to the central
// database from each tenant (leaving its tenant for a moment).
it('runs in every tenant a task marked everyTenant() that leaves its tenant for a moment', function () {
    $this->createTenant('initech');
    Illuminate\Support\Facades\Schema::create('usage', function ($table) {
        $table->string('tenant');
    });

    schedule()->call(function () {
        $tenant = Tenant::current();

        Tenant::forget();
        Illuminate\Support\Facades\DB::table('usage')->insert(['tenant' => $tenant]);
        Tenant::identify($tenant);
    })->everyMinute()->everyTenant();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect(Illuminate\Support\Facades\DB::table('usage')->pluck('tenant')->all())->toBe(['acme', 'globex', 'initech']);
});

// R7-6b: a task deleting the expired tenants, one at a time.
it('runs in every tenant a task marked everyTenant() that deletes its tenant', function () {
    $this->createTenant('initech');

    schedule()->call(function () {
        $this->seen[] = $tenant = Tenant::current();

        if (in_array($tenant, ['acme', 'globex'], true)) {
            Tenant::delete($tenant);
        }
    })->everyMinute()->everyTenant();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['acme', 'globex', 'initech'])
        ->and(Tenant::all())->toBe(['initech']);
});

it('runs in every tenant a task marked everyTenant() that enters another tenant', function () {
    $this->createTenant('initech');

    schedule()->call(function () {
        $this->seen[] = $tenant = Tenant::current();

        // Reads the defaults of a template tenant.
        Tenant::identify($tenant === 'acme' ? 'globex' : 'acme');
        Tenant::identify($tenant);
    })->everyMinute()->everyTenant();

    $this->artisan('schedule:run');

    expect($this->seen)->toBe(['acme', 'globex', 'initech']);
});

it('runs the callbacks a task deferred in a tenant, and only those marked always() where it failed', function () {
    schedule()->call(function () {
        $tenant = Tenant::current();
        Illuminate\Support\defer(fn () => $this->seen[] = "{$tenant} deferred");
        Illuminate\Support\defer(fn () => $this->seen[] = "{$tenant} always")->always();

        if ($tenant === 'acme') {
            throw new RuntimeException('failed in acme');
        }
    })->everyMinute();

    $this->artisan('schedule:run');

    expect($this->seen)->toBe(['acme always', 'globex deferred', 'globex always']);
});

// Not marked: only entering another tenant tells a task looping over the
// tenants itself.
it('runs in every tenant a task leaving its tenant for a moment, or deleting it', function () {
    $this->createTenant('initech');

    schedule()->call(function () {
        $this->seen[] = $tenant = Tenant::current();

        Tenant::forget();
        Tenant::identify($tenant);

        if ($tenant === 'acme') {
            Tenant::delete($tenant);
        }
    })->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['acme', 'globex', 'initech']);
});

it('runs once a callback entering the other tenants without leaving its own', function () {
    $this->createTenant('initech');
    Log::spy();

    schedule()->call(function () {
        foreach (Tenant::all() as $tenant) {
            Tenant::identify($tenant);
            $this->seen[] = $tenant;
        }
    })->everyMinute()->name('digest');

    $this->artisan('schedule:run');

    expect($this->seen)->toBe(['acme', 'globex', 'initech']);
    Log::shouldHaveReceived('warning')->once();
});

// Round 10 (H-1): a task reading something of one other tenant (the
// catalogue of a "template" tenant) and coming back is not a loop over the
// tenants: only entering every other tenant is.
it('runs in every tenant a task reading one other tenant and coming back', function () {
    $this->createTenant('initech');
    Log::spy();

    schedule()->call(function () {
        $tenant = Tenant::current();

        Tenant::identify('acme');
        Tenant::identify($tenant);

        $this->seen[] = $tenant;
    })->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['acme', 'globex', 'initech']);
    Log::shouldNotHaveReceived('warning');
});

// Round 11 (H-2): a loop of 1.x over the tenants but one (a demo tenant, the
// suspended ones) does not enter every other tenant, but does not come back
// to the tenant it was run in either: written for 2.0, a task does.
it('runs once a callback of 1.x looping over the tenants but one', function () {
    $this->createTenant('demo');
    $this->createTenant('initech');
    Log::spy();

    schedule()->call(function () {
        foreach (Tenant::all() as $tenant) {
            if ($tenant === 'demo') {
                continue;
            }

            Tenant::identify($tenant);
            $this->seen[] = $tenant;
        }

        Tenant::forget();
    })->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['acme', 'globex', 'initech']);
    Log::shouldHaveReceived('warning')->once();
});

// Round 11 (H-3): the loop over every tenant, failing in one of them.
it('runs once a callback of 1.x looping over the tenants and failing in one', function () {
    $this->createTenant('demo');
    $this->createTenant('initech');

    schedule()->call(function () {
        foreach (Tenant::all() as $tenant) {
            Tenant::identify($tenant);

            if ($tenant === 'globex') {
                throw new RuntimeException('The database of globex is locked.');
            }

            $this->seen[] = $tenant;
        }
    })->everyMinute();

    $this->artisan('schedule:run');

    expect($this->seen)->toBe(['acme', 'demo']);
});

// Marked to run in every tenant, a task entering another tenant and not
// coming back (what a loop of 1.x looks like) runs in every tenant.
it('runs in every tenant a task marked everyTenant() that enters another tenant and stays there', function () {
    $this->createTenant('initech');
    Log::spy();

    schedule()->call(function () {
        $this->seen[] = Tenant::current();

        Tenant::identify('acme');
    })->everyMinute()->everyTenant();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['acme', 'globex', 'initech']);
    Log::shouldNotHaveReceived('warning');
});

it('runs once a callback of 1.x leaving its tenant and entering all of them', function () {
    $this->createTenant('initech');

    schedule()->call(function () {
        Tenant::forget();

        foreach (Tenant::all() as $tenant) {
            Tenant::identify($tenant);
            $this->seen[] = $tenant;
            Tenant::forget();
        }
    })->everyMinute();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['acme', 'globex', 'initech']);
});

it('gives the scheduled callbacks the tenant they were run from back', function () {
    schedule()->call(fn () => $this->seen[] = Tenant::current())->everyMinute();

    Tenant::identify('globex');
    $this->artisan('schedule:run');
    $after = Tenant::current();
    Tenant::forget();

    expect($this->seen)->toBe(['acme', 'globex'])
        ->and($after)->toBe('globex');
});

it('reports every failure of a callback, not the first one only', function () {
    $this->createTenant('initech');
    $handler = Mockery::mock(Illuminate\Contracts\Debug\ExceptionHandler::class)->shouldIgnoreMissing();
    $handler->shouldReceive('report')->withArgs(fn (Throwable $e) => $e->getMessage() === 'failed in initech')->once();
    $this->app->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, $handler);

    schedule()->call(function () {
        throw_if(Tenant::current() !== 'acme', new RuntimeException('failed in '.Tenant::current()));
    })->everyMinute()->name('flaky');

    $this->artisan('schedule:run');
});

// R7-19b: a singleton of the app reading "the settings of the app" once,
// valid in an app without tenants. Each tenant gets its own, as each request
// does with Octane.
it('does not serve the singletons resolved in a tenant to the next ones in scheduled callbacks', function () {
    foreach (['acme', 'globex'] as $tenant) {
        Tenant::identify($tenant);
        Bit16\EasyMultitenancy\Tests\Fixtures\Post::create(['title' => "Settings of {$tenant}"]);
        Tenant::forget();
    }

    app()->singleton('settings', fn () => (object) ['site' => Bit16\EasyMultitenancy\Tests\Fixtures\Post::query()->value('title')]);
    app()->singleton('central.settings', fn () => (object) ['site' => 'central']);
    app('central.settings');

    schedule()->call(fn () => $this->seen[] = Tenant::current().' => '.app('settings')->site.' '.app('central.settings')->site)->everyMinute()->everyTenant();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect($this->seen)->toBe(['acme => Settings of acme central', 'globex => Settings of globex central']);
});

// Neon V6: commands of the infrastructure an app schedules itself.
it('keeps central the monitoring commands the app schedules', function (string $command) {
    $event = schedule()->command($command)->everyMinute();

    $this->artisan('schedule:list')->assertExitCode(0);

    expect($event->command)->toBe(Application::formatCommandString($command));
})->with(['db:monitor --databases=mysql', 'health:check', 'health:schedule-check-heartbeat', 'schedule-monitor:sync', 'nightwatch:agent']);

it('fails tenant:upgrade-check for the commands of libraries the app schedules itself', function () {
    file_put_contents($this->tenantPath.'/console.php', "<?php\n\nSchedule::command(\\Illuminate\\Database\\Console\\PruneCommand::class, ['--model' => 'App\\\\Models\\\\Flight'])->hourly();\nSchedule::command('db:seed')->daily();\n");
    schedule()->command(Illuminate\Database\Console\PruneCommand::class, ['--model' => 'App\\Models\\Flight'])->hourly();
    schedule()->command('db:seed')->daily();
    schedule()->command('cache:prune-stale-tags')->hourly();
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath]])
        ->expectsOutputToContain('Scheduled tasks of libraries now run in every tenant (schedule:run runs Artisan commands through tenant:run, callbacks and jobs in each tenant): cache:prune-stale-tags.')
        ->expectsOutputToContain('Scheduled tasks of the app now run in every tenant')
        ->expectsOutputToContain('Prune models that are no longer needed')
        ->expectsOutputToContain('db:seed')
        ->assertExitCode(1);
});

it('tells in tenant:upgrade-check each way a callback enters the tenants itself', function (string $code) {
    file_put_contents($file = $this->tenantPath.'/task.php', "<?php\n\nreturn function () {\n    {$code}\n};\n");
    schedule()->call(require $file)->daily()->name('digest');
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath]])
        ->expectsOutputToContain('digest (enters the tenants itself: mark it ->inCentral())')
        ->assertExitCode(1);
})->with([
    'all' => 'foreach (\\Bit16\\EasyMultitenancy\\Facades\\Tenant::all() as $t) {}',
    'identify' => '\\Bit16\\EasyMultitenancy\\Facades\\Tenant::identify("acme");',
    'forget' => '\\Bit16\\EasyMultitenancy\\Facades\\Tenant::forget();',
]);
