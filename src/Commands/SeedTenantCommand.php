<?php

namespace Bit16\EasyMultitenancy\Commands;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Commands\Concerns\SeedsTenants;
use Illuminate\Console\Command;

class SeedTenantCommand extends Command
{
    use SeedsTenants;

    protected $signature = 'tenant:seed {tenant} {--class= : The class name of the seeder}';

    protected $description = 'Seed a specific tenant database';

    public function handle(): int
    {
        $tenant = $this->argument('tenant');

        if (! Tenant::exists($tenant)) {
            $this->error("Tenant '{$tenant}' does not exist.");

            return self::FAILURE;
        }

        Tenant::identify($tenant);

        try {
            $this->info("Seeding tenant: {$tenant}");

            if (! $this->seedTenant($tenant, $this->option('class'))) {
                return self::FAILURE;
            }
        } finally {
            Tenant::forget();
        }

        $this->info("Tenant '{$tenant}' seeded successfully.");

        return self::SUCCESS;
    }
}
