<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Artisan;

/*
 * State an app keeps in the process (memoized with once(), configuration set
 * at runtime) belongs to the context it was made in: a queue worker, Octane or
 * tenant:run serve many tenants in one process.
 */

function memoizedTenant(): string
{
    return once(fn () => Tenant::current() ?? 'central');
}

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
});

it('does not reuse values memoized with once() in another tenant', function () {
    expect(memoizedTenant())->toBe('central');

    Tenant::identify('acme');
    expect(memoizedTenant())->toBe('acme');

    Tenant::identify('globex');
    expect(memoizedTenant())->toBe('globex');

    Tenant::forget();
    expect(memoizedTenant())->toBe('central');
});

it('runs a command memoizing with once() in each tenant with tenant:run', function () {
    Artisan::command('memoized:show', fn () => $this->line('memoized:'.memoizedTenant()));

    $this->artisan('tenant:run', ['artisan' => 'memoized:show'])
        ->expectsOutputToContain('memoized:acme')
        ->expectsOutputToContain('memoized:globex')
        ->assertExitCode(0);
});
