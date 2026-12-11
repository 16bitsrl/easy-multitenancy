<?php

namespace Bit16\EasyMultitenancy\Commands\Concerns;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;

trait SkipsMigrationsOfOtherDatabases
{
    /**
     * Run the migrations of the tenant (in run()) without those naming a
     * connection of their own other than the tenant one (or the one given
     * with --database): those of Pulse and Telescope, on the central
     * connection, create tables of that database. Run in every tenant, they
     * would create them there once, then fail with "table already exists"
     * from the second tenant on.
     *
     * @template T
     *
     * @param  callable(): T  $run
     * @param  array<int, string>  $command  the migrate command line run, with its options
     * @return T
     */
    protected function withoutMigrationsOfOtherDatabases(callable $run, array $command = []): mixed
    {
        $skipped = array_values(array_filter(
            (array) (new \ReflectionProperty(Migrator::class, 'withoutMigrations'))->getValue(),
            'is_string',
        ));

        Migrator::withoutMigrations([...$skipped, ...$this->migrationsOfOtherDatabases($command)]);

        try {
            return $run();
        } finally {
            Migrator::withoutMigrations($skipped);
        }
    }

    /**
     * @param  array<int, string>  $command
     * @return array<int, string>
     */
    protected function migrationsOfOtherDatabases(array $command = []): array
    {
        $own = [(string) config('easy-multitenancy.database.connection', 'tenant')];
        $paths = [];
        $realPath = false;

        // The options of the command line, as migrate reads them.
        foreach ($command as $i => $word) {
            foreach (['database', 'path'] as $option) {
                $value = match (true) {
                    str_starts_with($word, "--{$option}=") => substr($word, strlen($option) + 3),
                    $word === "--{$option}" => $command[$i + 1] ?? null,
                    default => null,
                };

                if (is_string($value) && $value !== '') {
                    $option === 'database' ? $own[] = $value : $paths[] = $value;
                }
            }

            $realPath = $realPath || $word === '--realpath';
        }

        $migrator = app('migrator');
        $paths = $paths === []
            ? [database_path('migrations'), ...$migrator->paths()]
            : array_map(fn (string $path) => $realPath ? $path : base_path($path), $paths);
        $names = [];

        foreach ($migrator->getMigrationFiles($paths) as $name => $path) {
            $migration = (fn () => $this->resolvePath($path))->call($migrator);

            if (! $migration instanceof Migration) {
                continue;
            }

            $connection = $migration->getConnection();

            if ($connection !== null && $connection !== '' && ! in_array($connection, $own, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
