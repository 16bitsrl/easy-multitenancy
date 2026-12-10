<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordingSearchEngine;
use Bit16\EasyMultitenancy\Tests\Fixtures\SearchablePost;

/*
 * Each tenant has its own search indexes: the Scout prefix gets the tenant,
 * so engines keeping indexes by name (Algolia, Meilisearch, Typesense, the
 * files of TNTSearch) keep those of each tenant apart.
 */

beforeEach(function () {
    RecordingSearchEngine::$indexes = [];

    $this->createTenant('acme');
    $this->createTenant('globex');
});

it('indexes the models of each tenant in indexes of their own', function () {
    $this->get('/acme/search/add/first')->assertOk();
    $this->get('/globex/search/add/second')->assertOk();
    (new SearchablePost(['title' => 'central']))->searchable();

    expect(RecordingSearchEngine::$indexes)->toBe([
        'app_acme_|app_acme_posts' => ['first'],
        'app_globex_|app_globex_posts' => ['second'],
        'app_|app_posts' => ['central'],
    ]);
});

it('flushes the index of one tenant only', function () {
    $this->get('/acme/search/add/first')->assertOk();
    $this->get('/globex/search/add/second')->assertOk();

    $this->artisan('tenant:run', ['artisan' => 'scout:flush "'.SearchablePost::class.'"', '--tenant' => ['acme']])
        ->assertExitCode(0);

    expect(RecordingSearchEngine::$indexes)->toBe(['app_globex_|app_globex_posts' => ['second']]);
});

it('gives each tenant its prefix in a process serving many', function () {
    Tenant::identify('acme');
    expect((new SearchablePost())->searchableAs())->toBe('app_acme_posts');

    Tenant::identify('globex');
    expect((new SearchablePost())->searchableAs())->toBe('app_globex_posts');

    Tenant::forget();
    expect((new SearchablePost())->searchableAs())->toBe('app_posts')
        ->and(config('scout.prefix'))->toBe('app_');
});
