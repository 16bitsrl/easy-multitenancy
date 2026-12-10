<?php

namespace Bit16\EasyMultitenancy\Inertia;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Inertia\ResponseFactory;

/**
 * Inertia's response factory with an asset version bound to the tenant.
 *
 * Inertia answers 409 with X-Inertia-Location to any visit whose version is
 * not the one of the server, and the browser loads the page in full. With the
 * tenant in the version, a visit from a page of another tenant (or from a
 * central page, or to one) does the same: the frontend never keeps the
 * previous tenant, whatever referer the browser sends. Visits within a tenant
 * are left alone.
 */
class TenantResponseFactory extends ResponseFactory
{
    /**
     * The factory of Inertia, with its state, as one of this class.
     */
    public static function from(ResponseFactory $factory): self
    {
        $tenantFactory = new self();

        foreach (get_object_vars($factory) as $property => $value) {
            $tenantFactory->{$property} = $value;
        }

        return $tenantFactory;
    }

    public function getVersion(): string
    {
        $version = parent::getVersion();
        $tenant = Tenant::current();

        if ($tenant === null) {
            return $version;
        }

        return ($version === '' ? '' : $version.'-').'tenant-'.$tenant;
    }
}
