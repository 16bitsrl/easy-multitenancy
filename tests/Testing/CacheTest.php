<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/*
 * Apps test with the array cache store (CACHE_STORE=array in phpunit.xml).
 * The test and its requests share it, as without tenants: throttles and
 * rate limiters count across requests, and what the test caches the requests
 * read. Each context (central, each tenant) keeps its own content.
 */

beforeEach(function () {
    config()->set('cache.default', 'array');
});

it('throttles consecutive requests to a tenant', function () {
    $this->actingAsTenant('acme');

    $this->get(route('limited'))->assertOk();
    $this->get(route('limited'))->assertOk();
    $this->get(route('limited'))->assertTooManyRequests();
});

it('lets the requests see the rate limiter hits made by the test', function () {
    $this->actingAsTenant('acme');

    // As the starter kits do: RateLimiter::increment(...) then a login attempt.
    RateLimiter::increment('probe', amount: 2);

    $this->get(route('limiter.read'))->assertSee('attempts=2');
});

it('shares the cache between the test and the requests of its tenant', function () {
    $this->actingAsTenant('acme');
    Cache::put('greeting', 'from the test');

    $this->get(route('cache.read'))->assertSee('cached=from the test');

    $this->get(route('cache.write'))->assertOk();
    expect(Cache::get('greeting'))->toBe('from the request');
});

it('keeps the cache of each tenant to itself', function () {
    $this->actingAsTenant('acme');
    Cache::put('greeting', 'from acme');
    $this->createTenant('globex');

    $this->get('/globex/cache/read')->assertSee('cached=none');
    $this->get('/pricing')->assertOk();

    expect(Cache::get('greeting'))->toBe('from acme');
});
