<?php

namespace Bit16\EasyMultitenancy\Tests;

use Laravel\Cashier\CashierServiceProvider;

/**
 * An app's own TestCase using the testing trait, in an app billing with
 * Laravel Cashier: the tenant routes, and the central webhook, are set up
 * when a test asks for tenants.
 */
class CashierAppTestCase extends AppTestCase
{
    protected function getPackageProviders($app)
    {
        return [CashierServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        config()->set('cashier.secret', 'sk_test_fake');
        config()->set('cashier.webhook.secret', null);
    }
}
