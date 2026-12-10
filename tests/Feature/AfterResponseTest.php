<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantJob;

/*
 * Work a tenant request leaves for after its response (defer(), jobs
 * dispatched after the response, terminable middleware) runs in its tenant,
 * as it would run in the app without tenants: on the tenant's database.
 */

beforeEach(function () {
    $this->createTenant('acme');
});

it('runs deferred work and jobs dispatched after the response in the tenant of the request', function () {
    $this->get('/acme/jobs/after-response')->assertOk();

    expect(RecordTenantJob::$seen)->toContain('acme', 'deferred in acme', 'terminated in acme')
        ->and(Tenant::current())->toBeNull();

    Tenant::identify('acme');
    expect(Post::where('title', 'from-job')->count())->toBe(1);
});

it('leaves the tenant once the work after the response is done', function () {
    $this->get('/acme/jobs/after-response')->assertOk();

    expect(Tenant::current())->toBeNull()
        ->and(config('database.default'))->toBe('testing');

    $this->get('/pricing')->assertOk()->assertSee('pricing:none');

    // Later requests do not run it again in their tenant.
    $this->get('/acme/dashboard')->assertOk();
    expect(Tenant::current())->toBeNull();
});
