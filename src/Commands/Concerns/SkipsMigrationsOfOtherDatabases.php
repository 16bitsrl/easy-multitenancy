<?php

namespace Bit16\EasyMultitenancy\Commands\Concerns;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;

trait SkipsMigrationsOfOtherDatabases
{
    /**
     * Run the migrations of the tenant (in run()) without those naming a
     * connection of their own other than the tenant one: those of Pulse and
     * Telescope, on the central connection, create tables of that database.
     * Run in every tenant, they would create them there once, then fail with
     * "table already exists" from the second tenant on.
     *
     * @template T
     *
     * @param  callable(): T  $run
     * @return T
     */
    protected function withoutMigrationsOfOtherDatabases(callable $run): mixed
    {
        $connection = (string) config('easy-multitenancy.database.connection', 'tenant');
        $skipped = array_values(array_filter(
            (array) (new \ReflectionProperty(Migrator::class, 'withoutMigrations'))->getValue(),
            'is_string',
        ));

        Migrator::withoutMigrations([...$skipped, ...$this->migrationsOfOtherDatabases($connection)]);

        try {
            return $run();
        } finally {
            Migrator::withoutMigrations($skipped);
        }
    }

    /**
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
