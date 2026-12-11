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

// After the jobs, an event in a tenant is heard once, by the singleton built
// again for it, and once more when it is built already.
it('hears the events of a singleton of the app once after the tenant jobs', function () {
    workInTenants(ListeningAuditJob::class);
    ListeningAuditor::$heard = [];
    ListeningAuditor::$by = [];
    $listeners = count(app('events')->getRawListeners()['listening.audited']);

    Tenant::identify('globex');
    event('listening.audited');
    $auditor = spl_object_id(app(ListeningAuditor::class));
    event('listening.audited');
    Tenant::forget();

    expect(ListeningAuditor::$heard)->toBe(['globex', 'globex'])
        ->and(ListeningAuditor::$by)->toBe([$auditor, $auditor])
        ->and($listeners)->toBe(1);
});

// Outside tenants (a worker between two jobs, its own events) the singleton
// is not built for its listeners: built there, it would stay for the process
// and serve the tenants that follow. It hears them once the app resolves it.
it('does not build a singleton of the app outside tenants for its listeners', function () {
    workInTenants(ListeningAuditJob::class);
    ListeningAuditor::$heard = [];

    event('listening.audited');
    $built = (fn () => isset($this->instances[ListeningAuditor::class]))->call(app());
    app(ListeningAuditor::class);
    event('listening.audited');

    expect([$built, ListeningAuditor::$heard])->toBe([false, ['central']]);
});

it('does not pile up the listeners [$this, method] of a singleton of the app', function () {
    app()->singleton(ListeningMethodAuditor::class);
    ListeningMethodAuditor::$heard = [];

    workInTenants(ListeningMethodAuditJob::class);

    expect(ListeningMethodAuditor::$heard)->toBe(['acme', 'globex', 'acme']);
});

// Two singletons listening to an event with methods of the same name each
// keep their own listener.
it('keeps the listeners of two singletons of the app listening with methods of the same name', function () {
    app()->singleton(ListeningMethodAuditor::class);
    app()->singleton(OtherMethodAuditor::class);
    ListeningMethodAuditor::$heard = [];
    OtherMethodAuditor::$heard = [];

    workInTenants(BothMethodAuditorsJob::class, ['acme', 'globex']);
    Tenant::identify('acme');
    event('listening.method-audited');
    Tenant::forget();

    expect(ListeningMethodAuditor::$heard)->toBe(['acme', 'globex', 'acme'])
        ->and(OtherMethodAuditor::$heard)->toBe(['acme', 'globex', 'acme']);
});

// A singleton listening to one event in several ways keeps each listener.
it('keeps each listener of a singleton of the app listening to an event in several ways', function () {
    app()->singleton(ManyWaysAuditor::class);
    ManyWaysAuditor::$heard = [];

    workInTenants(ManyWaysAuditJob::class, ['acme', 'globex']);
    ManyWaysAuditor::$heard = [];
    Tenant::identify('acme');
    event('listening.many-ways');
    Tenant::forget();

    expect(ManyWaysAuditor::$heard)->toBe(['first closure', 'second closure', 'first method', 'second method']);
});

// A wildcard listener registered once for the process: each job hears its
// events with the singleton of that job, not with one of an earlier job the
// dispatcher kept for the event.
it('calls a wildcard listener registered once on the singleton of each job', function () {
    app()->singleton(WildcardRecorder::class);
    WildcardRecorder::$seen = [];
    WildcardRecorder::$registered = false;

    workInTenants(WildcardRecordJob::class);

    expect(array_column(WildcardRecorder::$seen, 0))->toBe(['acme', 'globex', 'acme'])
        ->and(array_unique(array_column(WildcardRecorder::$seen, 1)))->toHaveCount(3);
});

// An instance kept (resolved before the jobs) is not taken for a dropped one
// of the same class.
it('keeps the listener of a kept instance of the class of a dropped one', function () {
    app()->singleton('auditor.kept', fn () => new ListeningMethodAuditor());
    app()->singleton('auditor.of-jobs', fn () => new ListeningMethodAuditor());
    app('auditor.kept');
    ListeningMethodAuditor::$heard = [];

    workInTenants(AuditorOfJobsJob::class, ['acme']);
    ListeningMethodAuditor::$heard = [];
    Tenant::identify('globex');
    event('listening.method-audited');
    Tenant::forget();

    expect(ListeningMethodAuditor::$heard)->toBe(['globex', 'globex']);
});

// A singleton registering one listener itself, and given another one once
// for the process by other code: both are heard in each job.
it('keeps the listener given once to a singleton of the app that registers another one itself', function () {
    app()->singleton(MixedAuditor::class);
    MixedAuditor::$heard = [];
    MixedAuditor::$given = false;

    workInTenants(MixedAuditJob::class, ['acme', 'globex']);

    $inJobs = MixedAuditor::$heard;

    // Built again by the first stand-in, in an event of a tenant.
    MixedAuditor::$heard = [];
    Tenant::identify('acme');
    event('listening.mixed');
    Tenant::forget();

    // The listener registered again by the singleton comes after the others.
    expect($inJobs)->toEqualCanonicalizing(['own in acme', 'given in acme', 'own in globex', 'given in globex'])
        ->and(MixedAuditor::$heard)->toEqualCanonicalizing(['own in acme', 'given in acme']);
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

    /** @var array<int, int> */
    public static array $by = [];

    public function __construct()
    {
        Event::listen('listening.audited', function () {
            self::$heard[] = Tenant::current() ?? 'central';
            self::$by[] = spl_object_id($this);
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

class OtherMethodAuditor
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

class BothMethodAuditorsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(ListeningMethodAuditor $one, OtherMethodAuditor $other): void
    {
        event('listening.method-audited');
    }
}

class ManyWaysAuditor
{
    /** @var array<int, string> */
    public static array $heard = [];

    public function __construct()
    {
        Event::listen('listening.many-ways', function () {
            self::$heard[] = 'first closure';
        });
        Event::listen('listening.many-ways', function () {
            self::$heard[] = 'second closure';
        });
        Event::listen('listening.many-ways', [$this, 'first']);
        Event::listen('listening.many-ways', [$this, 'second']);
    }

    public function first(): void
    {
        self::$heard[] = 'first method';
    }

    public function second(): void
    {
        self::$heard[] = 'second method';
    }
}

class ManyWaysAuditJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(ManyWaysAuditor $auditor): void
    {
    }
}

class WildcardRecorder
{
    /** @var array<int, array{0: string, 1: int}> */
    public static array $seen = [];

    public static bool $registered = false;

    public function record(string $event): void
    {
        self::$seen[] = [(string) Tenant::current(), spl_object_id($this)];
    }
}

class WildcardRecordJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        if (! WildcardRecorder::$registered) {
            WildcardRecorder::$registered = true;
            Event::listen('wildcard-recorded.*', [app(WildcardRecorder::class), 'record']);
        }

        event('wildcard-recorded.done');
    }
}

class AuditorOfJobsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        app('auditor.of-jobs');
    }
}

class MixedAuditor
{
    /** @var array<int, string> */
    public static array $heard = [];

    public static bool $given = false;

    public function __construct()
    {
        Event::listen('listening.mixed', [$this, 'own']);
    }

    public function own(): void
    {
        self::$heard[] = 'own in '.Tenant::current();
    }

    public function given(): void
    {
        self::$heard[] = 'given in '.Tenant::current();
    }
}

class MixedAuditJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(MixedAuditor $auditor): void
    {
        if (! MixedAuditor::$given) {
            MixedAuditor::$given = true;
            Event::listen('listening.mixed', [$auditor, 'given']);
        }

        event('listening.mixed');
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

    // The singleton is resolved before the model is created.
    public function handle(CreatedRecorder $recorder): void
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
