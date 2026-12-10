<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Foundation\Testing\RefreshDatabase;

// An app TestCase using RefreshDatabase on an in-memory database, as Laravel's
// skeleton does, together with the testing trait: every test must start clean.
uses(RefreshDatabase::class);

it('acts as a tenant in a first test using RefreshDatabase', function () {
    $this->actingAsTenant('acme');
    Post::create(['title' => 'First']);

    $this->get(route('posts.index'))->assertOk()->assertSee('acme:First');
});

it('acts as a tenant in a second test using RefreshDatabase', function () {
    $this->actingAsTenant('acme');
    Post::create(['title' => 'Second']);

    $this->get(route('posts.index'))->assertOk()->assertSee('acme:Second');
});

it('keeps the in-memory central database usable between tests', function () {
    expect(Tenant::current())->toBeNull()
        ->and(Post::count())->toBe(0);

    Post::create(['title' => 'Central']);

    expect(Post::count())->toBe(1);
});
