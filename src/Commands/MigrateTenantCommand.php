<?php

namespace Bit16\EasyMultitenancy\Commands;

use Bit16\EasyMultitenancy\Commands\Concerns\SeedsTenants;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;

class MigrateTenantCommand extends Command
{
    use SeedsTenants;

    protected $signature = 'tenant:migrate {tenant : The tenant identifier} {--fresh : Drop all tables and re-run migrations} {--seed : Seed the database after migration}';

    protected $description = 'Run migrations for a specific tenant';

    public function handle(): int
    {
        $name = $this->argument('tenant');

        if (! Tenant::exists($name)) {
            $this->error("Tenant '{$name}' does not exist.");

            return self::FAILURE;
        }

        Tenant::identify($name);

        try {
            $this->info("Running migrations for tenant '{$name}'...");

            $connection = config('easy-multitenancy.database.connection', 'tenant');
            $skipped = array_values(array_filter(
                (array) (new \ReflectionProperty(Migrator::class, 'withoutMigrations'))->getValue(),
                'is_string',
            ));

            Migrator::withoutMigrations([...$skipped, ...$this->migrationsOfOtherDatabases($connection)]);

            try {
                $exitCode = Artisan::call($this->option('fresh') ? 'migrate:fresh' : 'migrate', [
                    '--database' => $connection,
                    '--force' => true,
                ]);
            } finally {
                Migrator::withoutMigrations($skipped);
            }

            $this->line(Artisan::output());

            if ($exitCode !== self::SUCCESS) {
                $this->error("Migration failed for tenant '{$name}'.");

                return self::FAILURE;
            }

            if ($this->option('seed')) {
                $this->info("Seeding database for tenant '{$name}'...");

                if (! $this->seedTenant($name, null)) {
                    return self::FAILURE;
                }
            }
        } finally {
            Tenant::forget();
        }

        $this->info("Migration completed for tenant '{$name}'!");

        return self::SUCCESS;
    }

    /**
     * Migrations naming a connection of their own other than the tenant one
     * (those of Pulse and Telescope, on the central connection) create tables
     * of that database. Run in every tenant, they would create them there
     * once, then fail with "table already exists" from the second tenant on.
     *
     * @return array<int, string>
     */
    protected function migrationsOfOtherDatabases(string $connection): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);
        $names = [];

        foreach ($files as $name => $path) {
            $migration = (fn () => $this->resolvePath($path))->call($migrator);

            if (! $migration instanceof Migration) {
                continue;
            }

            $own = $migration->getConnection();

            if ($own !== null && $own !== '' && $own !== $connection) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
