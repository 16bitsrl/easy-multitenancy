<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\MailFromPage;
use Bit16\EasyMultitenancy\Tests\Fixtures\RegisterTeam;
use Bit16\EasyMultitenancy\Tests\Fixtures\SaveInTenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\UploadPhoto;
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
        $router->middleware('web')->get('upload', UploadPhoto::class)->name('upload');
        $router->middleware('web')->get('mail-page', MailFromPage::class)->name('mail-page');

        Tenant::centralRoutes(function (Router $router) {
            $router->middleware('web')->get('central-save', SaveInTenant::class)->name('central.save');
            $router->middleware('web')->get('central-upload', UploadPhoto::class)->name('central.upload');
            $router->middleware('web')->get('central-mail-page', MailFromPage::class)->name('central.mail-page');
        });
    }
}
