<?php

/*
 * A singleton of the app registering a listener on itself when built (an
 * auditor, a metrics collector) is built again in each tenant of a process
 * serving many: the listeners of the instances dropped go with them, instead
 * of piling up. Round 10, from the final review (F-5).
 */

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;

beforeEach(function () {
    config()->set('cache.default', 'array');

    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
    }

    app()->singleton(ListeningAuditor::class);
    ListeningAuditor::$heard = [];
});

function singletonListenersQueue(): void
{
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
}

/**
 * Dispatch a job in each tenant, in turn, and work the queue.
 */
function workInTenants(string $job, array $tenants = ['acme', 'globex', 'acme']): void
{
    singletonListenersQueue();

    foreach ($tenants as $tenant) {
        Tenant::identify($tenant);
        $job::dispatch();
        Tenant::forget();
    }

    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
}

it('does not pile up the listeners of a singleton of the app built again in every tenant job', function () {
    workInTenants(ListeningAuditJob::class);

    expect(ListeningAuditor::$heard)->toBe(['acme', 'globex', 'acme']);
});

// After the jobs, an event of the central context is heard once, by the
// singleton built again for it, and once more when it is built already.
it('hears the events of a singleton of the app once after the tenant jobs', function () {
    workInTenants(ListeningAuditJob::class);
    ListeningAuditor::$heard = [];

    event('listening.audited');
    app(ListeningAuditor::class);
    event('listening.audited');

    expect(ListeningAuditor::$heard)->toBe(['central', 'central']);
});

it('does not pile up the listeners [$this, method] of a singleton of the app', function () {
    app()->singleton(ListeningMethodAuditor::class);
    ListeningMethodAuditor::$heard = [];

    workInTenants(ListeningMethodAuditJob::class);

    expect(ListeningMethodAuditor::$heard)->toBe(['acme', 'globex', 'acme']);
});

it('does not pile up the wildcard listeners of a singleton of the app', function () {
    app()->singleton(ListeningWildcardAuditor::class);
    ListeningWildcardAuditor::$heard = [];

    workInTenants(ListeningWildcardAuditJob::class);

    expect(ListeningWildcardAuditor::$heard)->toBe(['acme', 'globex', 'acme']);
});

// Round 11 (E-3): an invokable object is a listener too (Event::listen($event, $this)).
it('does not pile up the invokable listeners of a singleton of the app', function () {
    app()->singleton(InvokableAuditor::class);
    InvokableAuditor::$heard = [];

    workInTenants(InvokableAuditJob::class);
    $inJobs = InvokableAuditor::$heard;

    InvokableAuditor::$heard = [];
    app(InvokableAuditor::class);
    event('invokable.audited');

    expect($inJobs)->toBe(['acme', 'globex', 'acme'])
        ->and(InvokableAuditor::$heard)->toBe(['central']);
});

// Round 11 (E-1): the listener is registered once for the process by other
// code than the singleton (a model's booted(), run in the first job): it
// keeps working in the jobs that follow, with the singleton of each job.
it('keeps the listener [singleton, method] a model registered once in booted()', function () {
    app()->singleton(CreatedRecorder::class);
    CreatedRecorder::$seen = [];

    workInTenants(RecordedPostJob::class);

    expect(CreatedRecorder::$seen)->toBe(['acme', 'globex', 'acme'])
        ->and(array_unique(CreatedRecorder::$instances))->toHaveCount(3);
});

// Round 11 (E-2), told in UPGRADE: a singleton of the app lives for one job.
// One collecting the work of many jobs is resolved before the worker starts
// (in a service provider): then it is kept.
it('keeps a singleton of the app resolved before the worker, with its listeners', function () {
    app()->singleton(WorkBuffer::class);
    WorkBuffer::$flushed = [];
    app(WorkBuffer::class);

    workInTenants(WorkBufferJob::class, ['acme', 'globex']);

    expect(WorkBuffer::$flushed)->toBe(['job of acme', 'job of globex']);
});

it('does not pile up the listeners of a singleton of the app built again in every tenant of tenant:run', function () {
    Artisan::command('listening-auditor:audit', function () {
        app(ListeningAuditor::class);
        event('listening.audited');
    });

    $this->artisan('tenant:run', ['artisan' => 'listening-auditor:audit'])->assertExitCode(0);

    expect(ListeningAuditor::$heard)->toBe(['acme', 'globex']);
});

it('keeps the listeners of the instances kept, and the other listeners', function () {
    $heard = [];
    Event::listen('listening.audited', function () use (&$heard) {
        $heard[] = 'app';
    });
    app(ListeningAuditor::class);

    Artisan::command('listening-auditor:audit', function () {
        event('listening.audited');
    });
    $this->artisan('tenant:run', ['artisan' => 'listening-auditor:audit'])->assertExitCode(0);

    expect(ListeningAuditor::$heard)->toBe(['acme', 'globex'])
        ->and($heard)->toBe(['app', 'app']);
});

class ListeningAuditor
{
    /** @var array<int, string> */
    public static array $heard = [];

    public function __construct()
    {
        Event::listen('listening.audited', function () {
            self::$heard[] = Tenant::current() ?? 'central';
        });
    }
}

class ListeningMethodAuditor
{
    /** @var array<int, string> */
    public static array $heard = [];

    public function __construct()
    {
        Event::listen('listening.method-audited', [$this, 'audit']);
    }

    public function audit(): void
    {
        self::$heard[] = Tenant::current() ?? 'central';
    }
}

class ListeningMethodAuditJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(ListeningMethodAuditor $auditor): void
    {
        event('listening.method-audited');
    }
}

class ListeningWildcardAuditor
{
    /** @var array<int, string> */
    public static array $heard = [];

    public function __construct()
    {
        Event::listen('listening-wildcard.*', function (string $event) {
            self::$heard[] = Tenant::current() ?? 'central';
        });
    }
}

class ListeningWildcardAuditJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(ListeningWildcardAuditor $auditor): void
    {
        event('listening-wildcard.audited');
    }
}

class InvokableAuditor
{
    /** @var array<int, string> */
    public static array $heard = [];

    public function __construct()
    {
        Event::listen('invokable.audited', $this);
    }

    public function __invoke(): void
    {
        self::$heard[] = Tenant::current() ?? 'central';
    }
}

class InvokableAuditJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(InvokableAuditor $auditor): void
    {
        event('invokable.audited');
    }
}

class CreatedRecorder
{
    /** @var array<int, string> */
    public static array $seen = [];

    /** @var array<int, int> */
    public static array $instances = [];

    public function record(): void
    {
        self::$seen[] = (string) Tenant::current();
        self::$instances[] = spl_object_id($this);
    }
}

class RecordedPost extends Post
{
    protected $table = 'posts';

    protected static function booted(): void
    {
        static::created([app(CreatedRecorder::class), 'record']);
    }
}

class RecordedPostJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        RecordedPost::create(['title' => 'recorded']);
    }
}

class WorkBuffer
{
    /** @var array<int, string> */
    public static array $flushed = [];

    /** @var array<int, string> */
    public array $lines = [];

    public function __construct()
    {
        Event::listen(WorkerStopping::class, function () {
            array_push(self::$flushed, ...$this->lines);
            $this->lines = [];
        });
    }
}

class WorkBufferJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(WorkBuffer $buffer): void
    {
        $buffer->lines[] = 'job of '.Tenant::current();
    }
}

class ListeningAuditJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(ListeningAuditor $auditor): void
    {
        event('listening.audited');
    }
}
