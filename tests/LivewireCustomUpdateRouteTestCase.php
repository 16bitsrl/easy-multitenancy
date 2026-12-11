<?php

namespace Bit16\EasyMultitenancy\Tests;

use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/**
 * An app with its own update endpoint of Livewire (Livewire::setUpdateRoute()),
 * which Livewire then uses instead of its default one.
 */
class LivewireCustomUpdateRouteTestCase extends LivewireTestCase
{
    protected function defineRoutes($router)
    {
        Livewire::setUpdateRoute(fn ($handle) => Route::post('/custom-livewire/update', $handle)->middleware('web')->name('custom.'));

        parent::defineRoutes($router);
    }
}
