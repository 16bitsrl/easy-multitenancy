<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Tests\Fixtures\RecordingSearchEngine;
use Bit16\EasyMultitenancy\Tests\Fixtures\SearchablePost;
use Illuminate\Routing\Router;
use Laravel\Scout\EngineManager;
use Laravel\Scout\ScoutServiceProvider;

/**
 * An app searching its models with Laravel Scout.
 */
class ScoutTestCase extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [ScoutServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        config()->set('scout.driver', 'recording');
        config()->set('scout.prefix', 'app_');

        $app->afterResolving(EngineManager::class, function (EngineManager $manager) {
            $manager->extend('recording', fn () => new RecordingSearchEngine((string) config('scout.prefix')));
        });
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        $router->middleware('web')->get('search/add/{title}', function (string $title) {
            SearchablePost::create(['title' => $title]);

            return 'indexed';
        });
    }
}
