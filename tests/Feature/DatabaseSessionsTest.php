<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Database sessions stay in the database of the app (where its sessions
 * table is, and where session:garbage-collect runs once), unless
 * session.use_tenant_db keeps them in the tenant databases. Monica: without
 * a central connection (central.enabled, off by default) they went to the
 * tenant database, as the default connection of the tenant.
 */

function createSessionsTable(): void
{
    Schema::create('sessions', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->foreignId('user_id')->nullable();
        $table->string('ip_address', 45)->nullable();
        $table->text('user_agent')->nullable();
        $table->longText('payload');
        $table->integer('last_activity');
    });
}

beforeEach(function () {
    config()->set('session.driver', 'database');
    createSessionsTable();

    $this->createTenant('acme');
    Tenant::identify('acme');
    createSessionsTable();
    Tenant::forget();
});

it('keeps the database sessions of the tenants in the database of the app', function () {
    $this->get('/acme/session/put')->assertOk();

    expect(DB::connection('testing')->table('sessions')->count())->toBe(1);

    Tenant::identify('acme');
    expect(DB::table('sessions')->count())->toBe(0);
});

it('keeps them in the tenant database with session.use_tenant_db', function () {
    config()->set('easy-multitenancy.session.use_tenant_db', true);

    $this->get('/acme/session/put')->assertOk();

    expect(DB::connection('testing')->table('sessions')->count())->toBe(0);

    Tenant::identify('acme');
    expect(DB::table('sessions')->count())->toBe(1);
});

it('notes in tenant:upgrade-check that the database sessions of the tenants moved', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath.'/none']])
        ->expectsOutputToContain('Database sessions of the tenants are now kept in the database of the app')
        ->assertExitCode(0);

    config()->set('easy-multitenancy.session.use_tenant_db', true);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath.'/none']])
        ->doesntExpectOutputToContain('Database sessions')
        ->assertExitCode(0);
});
