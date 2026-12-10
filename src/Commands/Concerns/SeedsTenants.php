<?php

namespace Bit16\EasyMultitenancy\Commands\Concerns;

use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Seeding a tenant database, reporting a failure with what it left behind.
 */
trait SeedsTenants
{
    /**
     * Run the seeders in the current tenant. A failure is reported, never
     * thrown: the seeding stops there, and the rows written before it stay
     * (seeders are not run in a transaction, as with db:seed: what they queue
     * or store elsewhere could not be undone).
     */
    protected function seedTenant(string $tenant, ?string $class): bool
    {
        $options = ['--force' => true];

        if ($class !== null && $class !== '') {
            $options['--class'] = $class;
        }

        try {
            $exitCode = Artisan::call('db:seed', $options, $this->output);
        } catch (Throwable $e) {
            report($e);

            $this->components->error("Seeding failed for tenant '{$tenant}': {$e->getMessage()}");
            $this->line('  at '.$this->relativeSeederPath($e->getFile()).':'.$e->getLine());
            $this->reportPartialSeeding($tenant, $class);

            return false;
        }

        if ($exitCode !== self::SUCCESS) {
            $this->components->error("Seeding failed for tenant '{$tenant}'.");
            $this->reportPartialSeeding($tenant, $class);

            return false;
        }

        return true;
    }

    protected function reportPartialSeeding(string $tenant, ?string $class): void
    {
        $again = $class !== null && $class !== ''
            ? "php artisan tenant:migrate {$tenant} --fresh && php artisan tenant:seed {$tenant} --class=".escapeshellarg($class)
            : "php artisan tenant:migrate {$tenant} --fresh --seed";

        $this->line("  The rows written before the error are still in the database of '{$tenant}'. To seed it again from an empty database (this deletes all its data):");
        $this->line('  '.$again);
    }

    protected function relativeSeederPath(string $path): string
    {
        return str_starts_with($path, base_path().'/') ? substr($path, strlen(base_path()) + 1) : $path;
    }
}
