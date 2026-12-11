<?php

namespace Bit16\EasyMultitenancy\Tests;

use Laravel\Pulse\PulseServiceProvider;
use Livewire\LivewireServiceProvider;

/**
 * An app with the real Laravel Pulse, its dashboard on the central database.
 */
class PulseTestCase extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [LivewireServiceProvider::class, PulseServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('pulse.storage.database.connection', null);
        $app['config']->set('pulse.ingest.trim.lottery', [0, 1]);
    }
}
