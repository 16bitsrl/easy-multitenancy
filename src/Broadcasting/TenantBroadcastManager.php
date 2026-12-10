<?php

namespace Bit16\EasyMultitenancy\Broadcasting;

use Illuminate\Broadcasting\BroadcastManager;

/**
 * Wraps every broadcaster the app uses (see TenantBroadcaster).
 */
class TenantBroadcastManager extends BroadcastManager
{
    protected function resolve($name)
    {
        $broadcaster = parent::resolve($name);

        return $broadcaster instanceof TenantBroadcaster ? $broadcaster : new TenantBroadcaster($broadcaster);
    }
}
