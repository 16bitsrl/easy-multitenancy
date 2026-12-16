<?php

namespace Bit16\EasyMultitenancy\Commands;

use Bit16\EasyMultitenancy\Monitoring\DashboardAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class DashboardLinkCommand extends Command
{
    protected $signature = 'tenant:dashboard-link
        {dashboard? : The dashboard to open first (horizon or telescope)}
        {--minutes=15 : How long the link can be used}';

    protected $description = 'Give a single use link opening the Horizon and Telescope dashboards to a browser';

    public function handle(): int
    {
        $dashboards = DashboardAccess::dashboards();

        if ($dashboards === []) {
            $this->components->error(__('easy-multitenancy::dashboards.none'));

            return self::FAILURE;
        }

        $dashboard = (string) ($this->argument('dashboard') ?? array_key_first($dashboards));

        if (! isset($dashboards[$dashboard])) {
            $this->components->error(__('easy-multitenancy::dashboards.unknown', [
                'dashboard' => $dashboard,
                'dashboards' => implode(', ', array_keys($dashboards)),
            ]));

            return self::FAILURE;
        }

        $minutes = max(1, (int) $this->option('minutes'));

        $url = URL::temporarySignedRoute('easy-multitenancy.dashboard-link', now()->addMinutes($minutes), [
            'dashboard' => $dashboard,
            'link' => Str::random(40),
        ]);

        $this->components->info(__('easy-multitenancy::dashboards.link', ['minutes' => $minutes]));
        $this->line($url);
        $this->newLine();
        $this->line(__('easy-multitenancy::dashboards.session'));

        return self::SUCCESS;
    }
}
