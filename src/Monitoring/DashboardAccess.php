<?php

namespace Bit16\EasyMultitenancy\Monitoring;

use Closure;
use Illuminate\Http\Request;

/**
 * Access to the dashboards of Laravel Horizon and Telescope, which are central:
 * they show the jobs and entries of every tenant.
 *
 * Their gates (viewHorizon, viewTelescope) get the user of the central
 * session, as in the app without tenants. The users of tenants never reach
 * them: their session belongs to their tenant, and the email a gate checks can
 * be registered in any tenant by anyone, so a tenant user is never trusted
 * with the data of all tenants. Without central users, `tenant:dashboard-link`
 * gives whoever can run Artisan on the server (and so can read every database
 * already) a single use link opening the dashboards to their browser, in its
 * central session.
 */
class DashboardAccess
{
    /**
     * The key of the central session holding the access given by a link.
     */
    public const SESSION_KEY = 'easy-multitenancy.dashboards';

    /**
     * The callbacks put around the authorization of each dashboard.
     *
     * @var array<string, Closure>
     */
    protected static array $wrappers = [];

    /**
     * The installed dashboards, by name, with their path.
     *
     * @return array<string, string>
     */
    public static function dashboards(): array
    {
        $dashboards = [];

        if (class_exists(\Laravel\Horizon\Horizon::class)) {
            $dashboards['horizon'] = trim((string) config('horizon.path', 'horizon'), '/');
        }

        if (class_exists(\Laravel\Telescope\Telescope::class) && config('telescope.enabled', true)) {
            $dashboards['telescope'] = trim((string) config('telescope.path', 'telescope'), '/');
        }

        return $dashboards;
    }

    /**
     * Whether the central session of the request was given access by a link.
     */
    public static function granted(Request $request): bool
    {
        return $request->hasSession() && $request->session()->get(self::SESSION_KEY) === true;
    }

    /**
     * Let the access given by a link through the authorization of the
     * dashboards, around the one of the app (its gates, or the local
     * environment only by default). Called once the app has booted, after
     * its own providers set theirs.
     */
    public static function wrapAuthorization(): void
    {
        foreach ([\Laravel\Horizon\Horizon::class, \Laravel\Telescope\Telescope::class] as $dashboard) {
            if (! class_exists($dashboard)) {
                continue;
            }

            // Unset until the app sets one.
            /** @var Closure|null $current */
            $current = $dashboard::$authUsing;

            if ($current !== null && $current === (static::$wrappers[$dashboard] ?? null)) {
                continue;
            }

            $dashboard::auth(static::$wrappers[$dashboard] = function ($request) use ($current) {
                if (static::granted($request)) {
                    return true;
                }

                return $current !== null ? (bool) $current($request) : app()->environment('local');
            });
        }
    }
}
