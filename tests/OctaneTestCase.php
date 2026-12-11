<?php

namespace Bit16\EasyMultitenancy\Tests;

use Laravel\Octane\OctaneServiceProvider;

/**
 * The app served by the real worker of Laravel Octane (its request loop,
 * sandbox and listeners), with Octane's fake client in place of
 * Swoole/RoadRunner/FrankenPHP.
 */
class OctaneTestCase extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [OctaneServiceProvider::class, ...parent::getPackageProviders($app)];
    }
}
