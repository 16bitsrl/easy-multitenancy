<?php

namespace Bit16\EasyMultitenancy\Commands;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Commands\Concerns\SeedsTenants;
use Illuminate\Console\Command;

class SeedAllTenantsCommand extends Command
{
    use SeedsTenants;

    protected $signature = 'tenant:seed-all {--class= : The class name of the seeder}';

    protected $description = 'Seed all tenant databases';

    public function handle(): int
    {
        $tenants = Tenant::all();

        if (empty($tenants)) {
            $this->warn('No tenants found.');

            return self::SUCCESS;
        }

        $this->info('Seeding all tenants...');

        foreach ($tenants as $tenant) {
            $this->line("Seeding: {$tenant}");

            Tenant::identify($tenant);

            try {
                if (! $this->seedTenant($tenant, $this->option('class'))) {
                    return self::FAILURE;
                }
            } finally {
                Tenant::forget();
            }
        }

        $this->info('All tenants seeded successfully.');

        return self::SUCCESS;
    }
}
