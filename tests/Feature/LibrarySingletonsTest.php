<?php

/*
 * The limit documented in the README ("Limitations"): a singleton bound by a
 * library is shared by the tenants a long-running process serves in turn, and
 * the two ways out it gives (forget it when a tenant is entered, or bind it in
 * the app) give each tenant its own instance.
 */

use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Fluent;

beforeEach(function () {
    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
    }

    LibrarySingletonJob::$seen = [];
});

/**
 * Dispatch the job in acme and in globex, and work both in one worker.
 */
function workLibrarySingletonJobs(): void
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

    foreach (['acme', 'globex'] as $tenant) {
        Tenant::identify($tenant);
        LibrarySingletonJob::dispatch();
        Tenant::forget();
    }

    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
}

// Fluent lives in vendor/: bound by name, it stands for the client of a
// library, built the first time it is used with a setting of the tenant.
it('shares a singleton bound by a library between the tenants of a worker', function () {
    app()->singleton(Fluent::class);

    workLibrarySingletonJobs();

    expect(LibrarySingletonJob::$seen)->toBe(['acme', 'acme']);
});

it('gives each tenant its own instance of a library singleton forgotten when a tenant is entered', function () {
    app()->singleton(Fluent::class);
    Event::listen(TenantIdentified::class, fn () => app()->forgetInstance(Fluent::class));

    workLibrarySingletonJobs();

    expect(LibrarySingletonJob::$seen)->toBe(['acme', 'globex']);
});

it('gives each tenant its own instance of a library singleton bound again by the app', function () {
    app()->singleton(Fluent::class, fn () => new Fluent());

    workLibrarySingletonJobs();

    expect(LibrarySingletonJob::$seen)->toBe(['acme', 'globex']);
});

class LibrarySingletonJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** @var list<string|null> */
    public static array $seen = [];

    public function handle(): void
    {
        $client = app(Fluent::class);
        $client['tenant'] ??= Tenant::current();

        static::$seen[] = $client['tenant'];
    }
}
