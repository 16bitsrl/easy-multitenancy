<?php

namespace Bit16\EasyMultitenancy\Http\Controllers;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Default central (landlord) home: a tenant picker placeholder shown when the
 * host application has not defined its own `/` central route. Override it by
 * registering your own central `/` route, or publish and edit the view.
 */
class CentralHomeController
{
    public function show(Request $request): View
    {
        $to = $this->destination($request->query('to'));

        $recentTenants = collect(Tenant::getRecentTenants())
            ->map(fn ($timestamp, $name) => [
                'name' => $name,
                'url' => url('/'.$name.$to),
                'when' => Carbon::createFromTimestamp($timestamp)->diffForHumans(['locale' => app()->getLocale()]),
            ])
            ->values()
            ->all();

        return view()->make($this->view(), [
            'appName' => config('app.name', 'Laravel'),
            'recentTenants' => $recentTenants,
            'error' => session('error'),
            'prefill' => old('tenant'),
            'to' => $to,
        ]);
    }

    public function submit(Request $request): RedirectResponse
    {
        // A name, not a list ("tenant[]=acme"): anything else is no tenant.
        $input = $request->input('tenant');
        $input = is_string($input) ? $input : '';
        $candidate = strtolower(trim($input));
        $to = $this->destination($request->input('to'));

        if ($candidate !== '' && Tenant::isValid($candidate) && Tenant::exists($candidate)) {
            return redirect('/'.$candidate.$to);
        }

        return redirect('/'.($to !== '' ? '?'.http_build_query(['to' => $to]) : ''))
            ->withInput(['tenant' => $input])
            ->with('error', __('easy-multitenancy::central-home.not_found'));
    }

    /**
     * The page to continue to inside the chosen tenant, when a link to a
     * tenant page was generated outside any tenant: a path of this site
     * ("/dashboard"), never another site. Empty for the tenant root.
     */
    protected function destination(mixed $to): string
    {
        if (! is_string($to)
            || ! str_starts_with($to, '/')
            || str_starts_with($to, '//')
            || str_contains($to, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $to)
            || $this->leavesTheTenant($to)) {
            return '';
        }

        return $to === '/' ? '' : $to;
    }

    /**
     * Whether the path has "." or ".." segments, even percent-encoded:
     * browsers resolve them, so "/acme" + "/../globex" would land outside
     * the chosen tenant.
     */
    protected function leavesTheTenant(string $to): bool
    {
        $path = explode('?', explode('#', $to, 2)[0], 2)[0];

        for ($i = 0; $i < 3 && str_contains($path, '%'); $i++) {
            $path = rawurldecode($path);
        }

        $segments = explode('/', str_replace('\\', '/', $path));

        return in_array('.', $segments, true) || in_array('..', $segments, true);
    }

    /**
     * @return view-string
     */
    protected function view(): string
    {
        return 'easy-multitenancy::central-home';
    }
}
