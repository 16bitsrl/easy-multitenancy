<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * A job kept out of tenants with the $tenantAware property.
 */
class RecordOptedOutJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public bool $tenantAware = false;

    /** @var array<int, string|null> */
    public static array $seen = [];

    public function handle(): void
    {
        static::$seen[] = Tenant::current();
    }
}
