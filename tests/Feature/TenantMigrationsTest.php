<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Schema;

/*
 * Packages such as Pulse and Telescope ship migrations that name the
 * connection of their own tables (the central one). They belong to that
 * database: tenant:migrate leaves them out instead of running them there once
 * per tenant, which fails from the second tenant on ("table already exists").
 */

beforeEach(function () {
    $this->migrations = $this->tenantPath.'/migrations';
    mkdir($this->migrations, 0755, true);

    file_put_contents($this->migrations.'/2026_01_01_000000_create_monitor_entries_table.php', <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class () extends Migration {
            public function getConnection(): ?string
            {
                return config('monitor.connection');
            }

            public function up(): void
            {
                Schema::connection($this->getConnection())->create('monitor_entries', fn (Blueprint $table) => $table->id());
            }

            public function down(): void
            {
                Schema::connection($this->getConnection())->dropIfExists('monitor_entries');
            }
        };
        PHP);

    file_put_contents($this->migrations.'/2026_01_01_000001_create_notes_table.php', <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class () extends Migration {
            protected $connection = 'tenant';

            public function up(): void
            {
                Schema::connection($this->connection)->create('notes', fn (Blueprint $table) => $table->id());
            }

            public function down(): void
            {
                Schema::connection($this->connection)->dropIfExists('notes');
            }
        };
        PHP);

    app('migrator')->path($this->migrations);
    config()->set('monitor.connection', 'testing');

    $this->createTenant('acme');
    $this->createTenant('globex');
    Tenant::forget();
});

it('leaves the migrations of the central database out of the tenants', function () {
    $this->artisan('tenant:migrate', ['tenant' => 'acme'])->assertExitCode(0);
    $this->artisan('tenant:migrate', ['tenant' => 'globex'])->assertExitCode(0);

    expect(Schema::connection('testing')->hasTable('monitor_entries'))->toBeFalse();

    foreach (['acme', 'globex'] as $tenant) {
        Tenant::identify($tenant);

        expect(Schema::hasTable('notes'))->toBeTrue()
            ->and(Schema::hasTable('monitor_entries'))->toBeFalse();

        Tenant::forget();
    }

    expect((fn () => static::$withoutMigrations)->bindTo(null, Migrator::class)())->toBe([]);
});

// The migrations of the app, run by hand in every tenant.
it('leaves the migrations of the central database out of migrate run by tenant:run', function () {
    $this->artisan('tenant:run', ['artisan' => 'migrate --force'])->assertExitCode(0);

    expect(Schema::connection('testing')->hasTable('monitor_entries'))->toBeFalse();

    foreach (['acme', 'globex'] as $tenant) {
        Tenant::identify($tenant);

        expect(Schema::hasTable('notes'))->toBeTrue()
            ->and(Schema::hasTable('monitor_entries'))->toBeFalse();

        Tenant::forget();
    }

    expect((fn () => static::$withoutMigrations)->bindTo(null, Migrator::class)())->toBe([]);
});

it('runs the migrations without a connection of their own in the tenant', function () {
    config()->set('monitor.connection', null);

    $this->artisan('tenant:migrate', ['tenant' => 'acme'])->assertExitCode(0);

    Tenant::identify('acme');

    expect(Schema::hasTable('monitor_entries'))->toBeTrue();

    Tenant::forget();

    expect(Schema::connection('testing')->hasTable('monitor_entries'))->toBeFalse();
});
