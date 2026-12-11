<?php

namespace Bit16\EasyMultitenancy\Commands;

use Bit16\EasyMultitenancy\Managers\ContainerScopes;
use Bit16\EasyMultitenancy\Commands\Concerns\SkipsMigrationsOfOtherDatabases;
use Bit16\EasyMultitenancy\Console\CommandLine;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Console\Application;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Runs an Artisan command inside each tenant, e.g. from the scheduler:
 * Schedule::command('tenant:run "reports:send --daily"')->daily().
 */
class RunCommand extends Command
{
    use SkipsMigrationsOfOtherDatabases;

    protected $signature = 'tenant:run
        {artisan : The command to run, with its arguments, in quotes}
        {--tenant=* : Run only in these tenants (default: all)}';

    protected $description = 'Run an Artisan command in every tenant';

    public function handle(): int
    {
        $tenants = array_values(array_filter((array) $this->option('tenant'), fn ($tenant) => is_string($tenant) && $tenant !== '')) ?: Tenant::all();

        foreach ($tenants as $tenant) {
            if (! Tenant::exists($tenant)) {
                $this->error("Tenant '{$tenant}' does not exist.");

                return self::FAILURE;
            }
        }

        // Read as a shell does: Artisan::call() would drop the backslashes
        // of class names ("App\Models\Song" became "AppModelsSong").
        $arguments = CommandLine::split((string) $this->argument('artisan'));
        $command = CommandLine::forArtisan($arguments);

        // Each tenant gets the command as the app registered it, as when it
        // ran in a process of its own: what the command object keeps from a
        // tenant (a property memoized in handle()) is not served to the next.
        $application = $this->getApplication();
        $application = $application instanceof Application ? $application : null;
        $registered = null;

        try {
            $registered = $application?->find($arguments[0] ?? '');
        } catch (\Throwable) {
            // Artisan::call() reports it below.
        }

        // The app's migrations run by hand in each tenant ("migrate",
        // "migrate:fresh") leave out those of the central database, as
        // tenant:migrate does.
        $migrates = preg_match('/^migrate(:|$)/', (string) ($arguments[0] ?? '')) === 1;

        $failed = [];

        // Called from a tenant (a job, a page): it is left for a while, and
        // given back as it was.
        $giveBack = Tenant::leaveForAWhile();

        try {
            foreach ($tenants as $tenant) {
                $this->components->info("Running in tenant '{$tenant}'");

                if ($registered !== null && $registered !== $this) {
                    $application?->add(clone $registered);
                }

                $exitCode = self::FAILURE;

                // What the command resolves in the tenant (scoped services,
                // the app's singletons) is the tenant's own.
                app(ContainerScopes::class)->begin();

                try {
                    Tenant::identify($tenant);

                    $exitCode = $migrates
                        ? $this->withoutMigrationsOfOtherDatabases(fn () => Artisan::call($command, [], $this->output), $arguments)
                        : Artisan::call($command, [], $this->output);
                } catch (\Throwable $e) {
                    $this->error($e->getMessage());
                } finally {
                    app(ContainerScopes::class)->end($exitCode === self::SUCCESS);
                    Tenant::forget();
                }

                if ($exitCode !== self::SUCCESS) {
                    $failed[] = $tenant;
                }
            }
        } finally {
            if ($registered !== null && $registered !== $this) {
                $application?->add($registered);
            }

            $giveBack();
        }

        if ($failed !== []) {
            $this->components->error('Failed in: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
