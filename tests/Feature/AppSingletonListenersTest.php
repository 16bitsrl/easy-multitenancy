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
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config()->set('cache.default', 'array');

    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
    }

    app()->singleton(ListeningAuditor::class);
    ListeningAuditor::$heard = [];
});

it('does not pile up the listeners of a singleton of the app built again in every tenant job', function () {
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

    foreach (['acme', 'globex', 'acme'] as $tenant) {
        Tenant::identify($tenant);
        ListeningAuditJob::dispatch();
        Tenant::forget();
    }

    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

    expect(ListeningAuditor::$heard)->toBe(['acme', 'globex', 'acme']);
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
