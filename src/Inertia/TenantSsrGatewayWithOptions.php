<?php

namespace Bit16\EasyMultitenancy\Inertia;

use Closure;
use Inertia\Ssr\ConfiguresSsrRequests;
use Inertia\Ssr\DisablesSsr;
use Inertia\Ssr\ExcludesSsrPaths;

/**
 * The SSR gateway of tenant pages with Inertia v3, keeping the options of its
 * gateway (only registered when their interfaces exist).
 */
class TenantSsrGatewayWithOptions extends TenantSsrGateway implements ConfiguresSsrRequests, DisablesSsr, ExcludesSsrPaths
{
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
}
