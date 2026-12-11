<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\FailingTenantJob;
use Bit16\EasyMultitenancy\Tests\Fixtures\LeavesTransactionOpenJob;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordGlobalJob;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantJob;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * End-to-end queue behaviour: jobs are dispatched through the real Laravel
 * queue (database driver on the central connection, left unconfigured as in
 * a stock app) and processed by a real worker.
 */

beforeEach(function () {
    Schema::connection('testing')->create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.connection', null);
    config()->set('queue.failed.driver', 'null');

    $this->createTenant('acme');
});

function work(int $maxJobs = 10): void
{
    Artisan::call('queue:work', [
        'connection' => 'database',
        '--stop-when-empty' => true,
        '--max-jobs' => $maxJobs,
        '--sleep' => 0,
        '--backoff' => 0,
        // The worker stops past 128 MB, which the test process reaches late in the suite.
        '--memory' => 4096,
    ]);
}

function centralJobs()
{
    return DB::connection('testing')->table('jobs');
}

it('queues tenant jobs on the central connection with the tenant id', function () {
    $this->get('/acme/jobs/dispatch')->assertOk();

    expect(centralJobs()->count())->toBe(1);

    $payload = json_decode(centralJobs()->first()->payload, true);
    expect($payload['tenant_id'])->toBe('acme');
});

it('runs a queued job inside the tenant it was dispatched from', function () {
    $this->get('/acme/jobs/dispatch')->assertOk();

    work();

    expect(RecordTenantJob::$seen)->toBe(['acme'])
        ->and(Tenant::current())->toBeNull();

    Tenant::identify('acme');
    expect(Post::where('title', 'from-job')->count())->toBe(1);
});

it('does not leak a tenant into the next job after a released attempt', function () {
    Tenant::identify('acme');
    FailingTenantJob::dispatch();
    Tenant::forget();
    RecordGlobalJob::dispatch();

    work(maxJobs: 2);

    expect(RecordGlobalJob::$seen)->toBe([null]);
});

it('fails a job whose tenant no longer exists in strict mode', function () {
    config()->set('easy-multitenancy.queue.strict_mode', true);

    $this->get('/acme/jobs/dispatch')->assertOk();
    unlink(Tenant::getDatabasePath('acme'));

    work();

    expect(RecordTenantJob::$seen)->toBe([])
        ->and(centralJobs()->count())->toBe(0);
});

it('reports a real duration in the worker output for a job failed in strict mode', function (bool $once) {
    config()->set('easy-multitenancy.queue.strict_mode', true);

    $this->get('/acme/jobs/dispatch')->assertOk();
    unlink(Tenant::getDatabasePath('acme'));

    Artisan::call('queue:work', ['connection' => 'database', '--sleep' => 0, '--memory' => 4096]
        + ($once ? ['--once' => true] : ['--stop-when-empty' => true]));

    $output = Artisan::output();

    // The job shows as started, then failed after a few milliseconds, not
    // after the time elapsed since 1970 ("61yrs 10mos ... FAIL").
    expect($output)->toContain('RUNNING')
        ->toMatch('/\d+(\.\d+)?ms[ .]*FAIL/')
        ->not->toContain('yrs')
        ->and(RecordTenantJob::$seen)->toBe([])
        ->and(centralJobs()->count())->toBe(0);
})->with(['once' => true, 'daemon' => false]);

it('runs a job for a missing tenant without tenant context when not strict', function () {
    config()->set('easy-multitenancy.queue.strict_mode', false);

    $this->get('/acme/jobs/dispatch')->assertOk();
    unlink(Tenant::getDatabasePath('acme'));

    work();

    expect(RecordTenantJob::$seen)->toBe([null]);
});

it('keeps the request tenant after running sync jobs', function () {
    config()->set('queue.default', 'sync');

    $this->get('/acme/jobs/sync')->assertOk()->assertSee('after:acme');

    expect(RecordTenantJob::$seen)->toBe(['acme'])
        ->and(RecordGlobalJob::$seen)->toBe([null]);
});

// A job without tenant run synchronously leaves the tenant and comes back:
// what the request configured (a middleware applying the settings of the
// tenant) is still there for the rest of the request.
it('keeps the configuration of the request after a global job run synchronously', function () {
    config()->set('queue.default', 'sync');

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/sync-global', function () {
        config()->set('app.name', 'Acme Inc.');
        config()->set('mail.from.address', 'request@acme.example');

        RecordGlobalJob::dispatchSync();

        return 'name:'.config('app.name').' from:'.config('mail.from.address').' tenant:'.Tenant::current();
    });

    $this->get('/acme/sync-global')->assertOk()->assertSee('name:Acme Inc. from:request@acme.example tenant:acme');

    expect(RecordGlobalJob::$seen)->toBe([null]);
});

it('rolls back a transaction a job left open, so later jobs of every tenant run and persist', function () {
    $this->createTenant('globex');

    Tenant::identify('acme');
    LeavesTransactionOpenJob::dispatch();
    Tenant::forget();
    Tenant::identify('globex');
    RecordTenantJob::dispatch();
    Tenant::forget();
    Tenant::identify('acme');
    RecordTenantJob::dispatch();
    Tenant::forget();

    work();

    expect(RecordTenantJob::$seen)->toBe(['globex', 'acme']);

    // Read through new connections: what was committed to the files.
    foreach (['acme', 'globex'] as $tenant) {
        $pdo = new PDO('sqlite:'.Tenant::getDatabasePath($tenant));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 100');

        expect($pdo->query('select title from posts')->fetchAll(PDO::FETCH_COLUMN))->toBe(['from-job']);

        // Nothing keeps the database locked once the jobs are done.
        expect($pdo->exec("insert into posts (title) values ('another process')"))->toBe(1);
    }
});
