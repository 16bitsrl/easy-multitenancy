<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Testing\InteractsWithTenants;

/**
 * An application's TestCase (on Laravel's base TestCase) using the testing trait.
 */
abstract class LaravelAppWithTenantsTestCase extends LaravelAppTestCase
{
    use InteractsWithTenants;
}
