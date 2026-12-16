<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Database sessions hold the user id, the IP address and the browser of each
 * session, and user ids repeat from one tenant database to another. Without
 * a central connection they stay in the tenant database, so pages listing
 * or logging out the sessions of a user (Jetstream, Filament Breezy) see
 * only the tenant's. With a central connection they are kept there, and with
 * session.use_tenant_db always in the tenant database.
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

    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
        Tenant::identify($tenant);
        createSessionsTable();
        Tenant::forget();
    }
});

it('keeps the database sessions of a tenant in its database without a central connection', function () {
    $this->get('/acme/session/put')->assertOk();
    $this->flushSession();
    $this->get('/globex/session/put')->assertOk();

    expect(DB::connection('testing')->table('sessions')->count())->toBe(0);

    foreach (['acme', 'globex'] as $tenant) {
        Tenant::identify($tenant);
        expect(DB::table('sessions')->count())->toBe(1)
            ->and(base64_decode((string) DB::table('sessions')->value('payload')))->toContain('"'.$tenant.'"');
        Tenant::forget();
    }
});

it('keeps them in the tenant database with session.use_tenant_db', function () {
    config()->set('easy-multitenancy.session.use_tenant_db', true);

    $this->get('/acme/session/put')->assertOk();

    expect(DB::connection('testing')->table('sessions')->count())->toBe(0);

    Tenant::identify('acme');
    expect(DB::table('sessions')->count())->toBe(1);
});

it('notes nothing about database sessions in tenant:upgrade-check', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath.'/none']])
        ->doesntExpectOutputToContain('Database sessions')
        ->assertExitCode(0);
});
