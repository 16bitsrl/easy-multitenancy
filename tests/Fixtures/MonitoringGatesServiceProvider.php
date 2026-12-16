<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;
use Laravel\Telescope\Telescope;

/**
 * The gates the install commands of Horizon and Telescope give to the app,
 * with the email of an administrator.
 */
class MonitoringGatesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('viewHorizon', fn ($user = null) => in_array($user?->email, ['admin@example.com']));
        Gate::define('viewTelescope', fn ($user) => in_array($user->email, ['admin@example.com']));

        Horizon::auth(fn ($request) => app()->environment('local') || Gate::check('viewHorizon', [$request->user()]));
        Telescope::auth(fn ($request) => app()->environment('local') || Gate::check('viewTelescope', [$request->user()]));
    }
}
