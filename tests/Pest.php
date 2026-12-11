<?php

use Bit16\EasyMultitenancy\Tests\AppTestCase;
use Bit16\EasyMultitenancy\Tests\BroadcastingTestCase;
use Bit16\EasyMultitenancy\Tests\CentralTestCase;
use Bit16\EasyMultitenancy\Tests\CustomParameterTestCase;
use Bit16\EasyMultitenancy\Tests\InertiaTestCase;
use Bit16\EasyMultitenancy\Tests\LaravelAppTestCase;
use Bit16\EasyMultitenancy\Tests\LaravelAppWithTenantsTestCase;
use Bit16\EasyMultitenancy\Tests\LivewireCustomUpdateRouteTestCase;
use Bit16\EasyMultitenancy\Tests\LivewireTestCase;
use Bit16\EasyMultitenancy\Tests\NoAutoPrefixTestCase;
use Bit16\EasyMultitenancy\Tests\ParameterCollisionTestCase;
use Bit16\EasyMultitenancy\Tests\PasskeysTestCase;
use Bit16\EasyMultitenancy\Tests\PickerWithoutLimitTestCase;
use Bit16\EasyMultitenancy\Tests\RootRouteTestCase;
use Bit16\EasyMultitenancy\Tests\SanctumTestCase;
use Bit16\EasyMultitenancy\Tests\ScoutTestCase;
use Bit16\EasyMultitenancy\Tests\TestCase;
use Bit16\EasyMultitenancy\Tests\WayfinderTestCase;

uses(CentralTestCase::class)->in(__DIR__.'/Central');
uses(RootRouteTestCase::class)->in(__DIR__.'/RootRoute');
uses(CustomParameterTestCase::class)->in(__DIR__.'/CustomParameter');
uses(NoAutoPrefixTestCase::class)->in(__DIR__.'/NoAutoPrefix');
uses(ParameterCollisionTestCase::class)->in(__DIR__.'/ParameterCollision');
uses(LivewireTestCase::class)->in(__DIR__.'/Livewire');
uses(LivewireCustomUpdateRouteTestCase::class)->in(__DIR__.'/LivewireCustomRoute');
uses(AppTestCase::class)->in(__DIR__.'/Testing');
uses(LaravelAppTestCase::class)->in(__DIR__.'/LaravelApp');
uses(LaravelAppWithTenantsTestCase::class)->in(__DIR__.'/LaravelAppWithTenants');
uses(WayfinderTestCase::class)->in(__DIR__.'/Wayfinder');
uses(BroadcastingTestCase::class)->in(__DIR__.'/Broadcasting');
uses(InertiaTestCase::class)->in(__DIR__.'/Inertia');
uses(PasskeysTestCase::class)->in(__DIR__.'/Passkeys');
uses(PickerWithoutLimitTestCase::class)->in(__DIR__.'/PickerWithoutLimit');
uses(SanctumTestCase::class)->in(__DIR__.'/Sanctum');
uses(ScoutTestCase::class)->in(__DIR__.'/Scout');
uses(TestCase::class)->in(__DIR__.'/Feature');
