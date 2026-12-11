<?php

/*
 * tenant:run and the scheduler called from a tenant leave it for a while and
 * give it back as it was, with its transaction open. Round 10, from the
 * final review (L-1): the visit of the calling tenant by the loop closed
 * the connection, and the transaction with it, without an error.
 */

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(WithConsoleEvents::class);

beforeEach(function () {
    config()->set('cache.default', 'array');

    $this->createTenant('acme');
    $this->createTenant('globex');
});

/**
 * The transaction level and the posts of acme after the callback, called in a
 * transaction of acme with one post written.
 *
 * @return array{0: int, 1: int}
 */
function inTransactionOfAcme(Closure $callback): array
{
    Tenant::identify('acme');
    DB::beginTransaction();
    Post::create(['title' => 'written before']);

    try {
        $callback();

        return [DB::transactionLevel(), Post::count()];
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        Tenant::forget();
    }
}

it('keeps the transaction of a tenant calling tenant:run for its own tenant', function () {
    Artisan::command('leave-for-a-while:noop', fn () => null);

    expect(inTransactionOfAcme(fn () => Artisan::call('tenant:run', ['artisan' => 'leave-for-a-while:noop', '--tenant' => ['acme']])))
        ->toBe([1, 1]);
});

// The other tenants are refused (a transaction of another tenant is open).
it('keeps the transaction of a tenant calling tenant:run for every tenant', function () {
    Artisan::command('leave-for-a-while:noop', fn () => null);

    $exitCode = null;

    expect(inTransactionOfAcme(function () use (&$exitCode) {
        $exitCode = Artisan::call('tenant:run', ['artisan' => 'leave-for-a-while:noop']);
    }))->toBe([1, 1])->and($exitCode)->toBe(1);
});

it('keeps the transaction of a tenant calling schedule:run', function () {
    $seen = [];
    app(Schedule::class)->call(function () use (&$seen) {
        $seen[] = Tenant::current();
    })->everyMinute();

    expect(inTransactionOfAcme(fn () => Artisan::call('schedule:run')))->toBe([1, 1])
        ->and($seen)->toContain('acme');
});

// Only the transaction open when the tenant was left is kept: a command
// leaving one of its own open in a tenant has it rolled back, as before.
it('rolls back a transaction a command left open in a tenant', function () {
    Artisan::command('leave-for-a-while:open', function () {
        DB::beginTransaction();
        Post::create(['title' => 'never committed']);
    });

    $this->artisan('tenant:run', ['artisan' => 'leave-for-a-while:open'])->assertExitCode(0);

    foreach (['acme', 'globex'] as $tenant) {
        Tenant::identify($tenant);
        expect(DB::transactionLevel())->toBe(0)->and(Post::count())->toBe(0);
        Tenant::forget();
    }
});

// Once given back, the tenant is left as any other: a transaction still
// open when it is left (a job failing after tenant:run) is rolled back.
it('rolls back the transaction of the calling tenant left after tenant:run', function () {
    Artisan::command('leave-for-a-while:noop', fn () => null);

    Tenant::identify('acme');
    DB::beginTransaction();
    Post::create(['title' => 'never committed']);
    Artisan::call('tenant:run', ['artisan' => 'leave-for-a-while:noop', '--tenant' => ['acme']]);
    Tenant::forget();

    Tenant::identify('globex');
    Tenant::identify('acme');

    expect(DB::transactionLevel())->toBe(0)->and(Post::count())->toBe(0);

    Tenant::forget();
});
