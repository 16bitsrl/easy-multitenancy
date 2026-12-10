<?php

namespace Bit16\EasyMultitenancy\Tests;

/**
 * An app turning off the limit of the tenant picker (TENANT_PICKER_ATTEMPTS=0).
 */
class PickerWithoutLimitTestCase extends TestCase
{
    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        config()->set('easy-multitenancy.central.picker_attempts', 0);
    }
}
