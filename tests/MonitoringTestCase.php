<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Tests\Fixtures\MonitoringGatesServiceProvider;
use Illuminate\Support\Facades\View;
use Laravel\Horizon\HorizonServiceProvider;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeServiceProvider;

/**
 * An app with the real Laravel Telescope and Horizon, as their install
 * commands leave it: Telescope records on the central database.
 */
class MonitoringTestCase extends TestCase
{
    protected function getPackageProviders($app)
    {
        // Discovered in this order in an app: the package first.
        return [...parent::getPackageProviders($app), TelescopeServiceProvider::class, HorizonServiceProvider::class, MonitoringGatesServiceProvider::class];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('telescope.enabled', true);
        $app['config']->set('telescope.storage.database.connection', 'testing');
    }

    protected function setUp(): void
    {
        parent::setUp();

        View::addNamespace('fixtures', __DIR__.'/Fixtures/views');
    }

    protected function tearDown(): void
    {
        // Telescope keeps the entries it has not stored yet in a static
        // property: those of this test would be stored by the next one.
        Telescope::flushEntries();

        parent::tearDown();
    }
}
