<?php

namespace Bit16\EasyMultitenancy\Inertia;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;
use Closure;
use Inertia\Ssr\ConfiguresSsrRequests;
use Inertia\Ssr\DisablesSsr;
use Inertia\Ssr\ExcludesSsrPaths;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\HasHealthCheck;
use Inertia\Ssr\Response;

/**
 * Server-side rendering of tenant pages with Inertia v3 (only registered when
 * its SSR interfaces exist).
 *
 * One Node server renders the pages of every tenant, and the generated
 * Wayfinder routes cannot know the tenant there. So the server never sees it:
 * the URL of the page gets a placeholder instead of the tenant, which the
 * generated routes write in their URLs too (links and the URL of the page
 * match, as in the browser), and the placeholder becomes the tenant in the
 * rendered HTML. Nothing is kept in Node between requests.
 */
class TenantSsrGateway implements ConfiguresSsrRequests, DisablesSsr, ExcludesSsrPaths, Gateway, HasHealthCheck
{
    public function __construct(
        protected Gateway $inner,
    ) {
    }

    /**
     * @param  array<string, mixed>  $page
     */
    public function dispatch(array $page): ?Response
    {
        $tenant = Tenant::current();
        $placeholder = WayfinderIntegration::SSR_PLACEHOLDER;

        if ($tenant !== null && is_string($page['url'] ?? null)) {
            $page['url'] = $this->withPlaceholder($page['url'], $tenant);
        }

        $response = $this->inner->dispatch($page);

        if ($response === null) {
            return null;
        }

        return new Response(
            $this->withTenant($response->head, $tenant, $placeholder),
            $this->withTenant($response->body, $tenant, $placeholder),
        );
    }

    protected function withPlaceholder(string $url, string $tenant): string
    {
        $base = rtrim(request()->getBasePath(), '/');
        $prefix = $base.'/'.$tenant;

        if (! str_starts_with($url, $prefix) || ! in_array(substr($url, strlen($prefix), 1), ['', '/', '?', '#'], true)) {
            return $url;
        }

        return $base.'/'.WayfinderIntegration::SSR_PLACEHOLDER.substr($url, strlen($prefix));
    }

    protected function withTenant(string $html, ?string $tenant, string $placeholder): string
    {
        if (! str_contains($html, $placeholder)) {
            return $html;
        }

        if ($tenant !== null) {
            return str_replace($placeholder, $tenant, $html);
        }

        // A page outside tenants: its links have no tenant segment.
        return str_replace(
            ['/'.$placeholder.'/', '\\/'.$placeholder.'\\/', '/'.$placeholder, '\\/'.$placeholder],
            ['/', '\\/', '/', '\\/'],
            $html,
        );
    }

    public function disable(Closure|bool $condition): void
    {
        if ($this->inner instanceof DisablesSsr) {
            $this->inner->disable($condition);
        }
    }

    /**
     * @param  array<int, string>|string  $paths
     */
    public function except(array|string $paths): void
    {
        if ($this->inner instanceof ExcludesSsrPaths) {
            $this->inner->except($paths);
        }
    }

    public function configureRequestUsing(?Closure $callback = null): void
    {
        if ($this->inner instanceof ConfiguresSsrRequests) {
            $this->inner->configureRequestUsing($callback);
        }
    }

    public function isHealthy(): bool
    {
        return $this->inner instanceof HasHealthCheck && $this->inner->isHealthy();
    }
}
