<?php

namespace Bit16\EasyMultitenancy\Http\Controllers;

use Bit16\EasyMultitenancy\Monitoring\DashboardAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Opens the dashboards of Horizon and Telescope to the browser following a
 * link given by `tenant:dashboard-link`, once per link (see DashboardAccess).
 */
class DashboardLinkController
{
    public function __invoke(Request $request, string $dashboard): RedirectResponse
    {
        $path = DashboardAccess::dashboards()[$dashboard] ?? null;
        $link = $request->query('link');
        $expires = (int) $request->query('expires');

        abort_unless(
            $path !== null && is_string($link) && $request->hasValidSignature()
                // Used once: a link left in a history or a log opens nothing.
                && Cache::add('easy-multitenancy:dashboard-link:'.hash('sha256', $link), true, Carbon::createFromTimestamp($expires)),
            403,
            __('easy-multitenancy::dashboards.invalid_link'),
        );

        $request->session()->regenerate();
        $request->session()->put(DashboardAccess::SESSION_KEY, true);

        return redirect('/'.$path);
    }
}
