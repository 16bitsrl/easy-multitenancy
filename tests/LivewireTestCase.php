<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\RegisterTeam;
use Bit16\EasyMultitenancy\Tests\Fixtures\SaveInTenant;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\View;
use Livewire\LivewireServiceProvider;

/**
 * An app with Livewire full-page components.
 */
class LivewireTestCase extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [LivewireServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        View::addNamespace('fixtures', __DIR__.'/Fixtures/views');
        config()->set('livewire.component_layout', 'fixtures::layout');
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        $router->middleware('web')->get('teams/new', RegisterTeam::class)->name('teams.new');
        $router->middleware('web')->get('save', SaveInTenant::class)->name('save');

        Tenant::centralRoutes(function (Router $router) {
            $router->middleware('web')->get('central-save', SaveInTenant::class)->name('central.save');
        });
    }
}
