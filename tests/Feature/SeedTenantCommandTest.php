<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Bit16\EasyMultitenancy\Tests\Fixtures\Seeders\FailingPostSeeder;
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

it('reports a failed seeding and what it left in the tenant database', function (string $command) {
    $arguments = $command === 'tenant:seed' ? ['tenant' => 'acme'] : [];

    $this->artisan($command, $arguments + ['--class' => FailingPostSeeder::class])
        ->expectsOutputToContain("Seeding failed for tenant 'acme': The seeder broke.")
        ->expectsOutputToContain('php artisan tenant:migrate acme --fresh && php artisan tenant:seed acme --class=')
        ->assertExitCode(1);

    expect(Tenant::current())->toBeNull();
})->with(['tenant:seed', 'tenant:seed-all']);

it('gives the file of the failed seeder relative to the folder of the app', function () {
    $this->app->setBasePath(dirname(__DIR__, 2));

    $this->artisan('tenant:seed', ['tenant' => 'acme', '--class' => FailingPostSeeder::class])
        ->expectsOutputToContain('  at tests/Fixtures/Seeders/FailingPostSeeder.php:15')
        ->assertExitCode(1);
});
