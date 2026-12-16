<?php

use Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider;
use Bit16\EasyMultitenancy\Tests\Fixtures\BootSettings\BootSettingsServiceProvider;
use Illuminate\Foundation\Application;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        EasyMultitenancyServiceProvider::class,
        BootSettingsServiceProvider::class,
    ])
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withMiddleware(function () {
    })
    ->withExceptions(function () {
    })
    ->create();
