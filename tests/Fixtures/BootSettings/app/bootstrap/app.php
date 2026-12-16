<?php

use Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider;
use Bit16\EasyMultitenancy\Tests\Fixtures\BootSettings\BootSettingsServiceProvider;
use Illuminate\Foundation\Application;
use Laravel\Telescope\TelescopeServiceProvider;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        EasyMultitenancyServiceProvider::class,
        BootSettingsServiceProvider::class,
        ...(getenv('BOOT_SETTINGS_TELESCOPE') ? [TelescopeServiceProvider::class] : []),
    ])
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withMiddleware(function () {
    })
    ->withExceptions(function () {
    })
    ->create();
