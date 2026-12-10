<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordGlobalJob;
use Illuminate\Support\Facades\DB;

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
