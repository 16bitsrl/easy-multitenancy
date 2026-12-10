<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures\Inertia;

use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * The Inertia middleware of an app, with the asset version of its build.
 */
class HandleInertiaRequests extends Middleware
{
    public static ?string $assetVersion = 'build-1';

    protected $rootView = 'inertia.app';

    public function version(Request $request): ?string
    {
        return static::$assetVersion;
    }
}
