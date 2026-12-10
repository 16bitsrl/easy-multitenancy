<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordGlobalJob;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * Leaving a tenant used to close its connection, rolling back an open
 * transaction without a word: a global job dispatched synchronously inside
 * DB::transaction() lost what the transaction had written before it.
 */

it('keeps a tenant transaction open across a synchronous global job', function () {
    config()->set('queue.default', 'sync');
    $this->createTenant('acme');
    Tenant::identify('acme');

    DB::transaction(function () {
        Post::create(['title' => 'before']);
        RecordGlobalJob::dispatchSync();
        Post::create(['title' => 'after']);
    });

    Tenant::forget();
    Tenant::identify('acme');

    expect(RecordGlobalJob::$seen)->toBe([null])
        ->and(Post::pluck('title')->all())->toBe(['before', 'after']);
});

it('refuses to switch to another tenant inside a transaction, staying in the tenant', function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
    Tenant::identify('acme');

    DB::transaction(function () {
        Post::create(['title' => 'acme only']);

        expect(fn () => Tenant::identify('globex'))->toThrow(LogicException::class);

        // The refused switch left the tenant and its transaction as they were.
        expect(Tenant::current())->toBe('acme')
            ->and(DB::getDefaultConnection())->toBe(config('easy-multitenancy.database.connection'))
            ->and(DB::transactionLevel())->toBe(1);

        Post::create(['title' => 'still acme']);
    });

    expect(Post::pluck('title')->all())->toBe(['acme only', 'still acme']);

    Tenant::identify('globex');
    expect(Post::count())->toBe(0);
});

it('rolls back a transaction a request left open, so later requests of every tenant persist', function () {
    $this->createTenant('acme');
    $this->createTenant('globex');

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/open-transaction', function () {
        DB::beginTransaction();
        Post::create(['title' => 'never committed']);

        abort(500, 'failed before commit');
    });
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/write', function () {
        Post::create(['title' => 'by '.Tenant::current()]);

        return 'level:'.DB::transactionLevel();
    });

    // Requests served one after the other by the same process (Octane).
    $this->get('/acme/open-transaction')->assertStatus(500);
    $this->get('/globex/write')->assertOk()->assertSee('level:0');
    $this->get('/acme/write')->assertOk()->assertSee('level:0');

    foreach (['acme', 'globex'] as $tenant) {
        $pdo = new PDO('sqlite:'.Tenant::getDatabasePath($tenant));

        expect($pdo->query('select title from posts')->fetchAll(PDO::FETCH_COLUMN))->toBe(['by '.$tenant]);
    }
});

it('keeps a tenant transaction open across a synchronous job of a tenant that is gone', function () {
    config()->set('queue.default', 'sync');
    config()->set('easy-multitenancy.queue.strict_mode', false);
    $this->createTenant('acme');
    Tenant::identify('acme');

    // The job carries a tenant deleted meanwhile: it runs without a tenant.
    Queue::createPayloadUsing(fn () => ['tenant_id' => 'ghost']);

    try {
        DB::transaction(function () {
            Post::create(['title' => 'before']);
            RecordTenantJob::dispatchSync();
            Post::create(['title' => 'after']);
        });
    } finally {
        Queue::createPayloadUsing(null);
    }

    Tenant::forget();
    Tenant::identify('acme');

    expect(RecordTenantJob::$seen)->toBe([null])
        ->and(Post::pluck('title')->all())->toBe(['before', 'after']);
});

it('refuses to switch the database to another tenant inside a transaction', function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
    Tenant::identify('acme');

    DB::transaction(function () {
        Post::create(['title' => 'acme only']);

        expect(fn () => Tenant::switchDatabase('globex', Tenant::getDatabasePath('globex')))
            ->toThrow(LogicException::class);

        Post::create(['title' => 'still acme']);
    });

    expect(Post::pluck('title')->all())->toBe(['acme only', 'still acme']);
});
