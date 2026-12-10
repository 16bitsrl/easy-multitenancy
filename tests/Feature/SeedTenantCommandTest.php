<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Bit16\EasyMultitenancy\Tests\Fixtures\Seeders\LinkingPostSeeder;

beforeEach(function () {
    $this->createTenant('acme');
});

it('links tenant pages from a seeder passing the tenant parameter empty', function () {
    $this->artisan('tenant:seed', ['tenant' => 'acme', '--class' => LinkingPostSeeder::class])
        ->assertExitCode(0);

    Tenant::identify('acme');

    expect(Post::pluck('title')->all())->toBe(['/acme/legacy/5']);
});

it('fills the tenant parameter passed empty inside a tenant', function () {
    Tenant::identify('acme');

    expect(route('dashboard', ['tenant' => null], false))->toBe('/acme/dashboard')
        ->and(route('legacy', ['tenant' => '', 'item' => 5], false))->toBe('/acme/legacy/5');
});
