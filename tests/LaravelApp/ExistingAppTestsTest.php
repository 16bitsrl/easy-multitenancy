<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * An app's existing tests, written before the package was installed: they do
 * not use the testing trait and must keep passing unchanged.
 */
uses(RefreshDatabase::class);

it('generates and serves app routes as before', function () {
    Post::create(['title' => 'Hello']);

    expect(route('posts.index', [], false))->toBe('/posts');

    $this->get(route('posts.index'))->assertOk()->assertSee(':Hello');
    $this->get('/posts')->assertOk();
});

it('serves the app root and its links as before', function () {
    $this->get('/')->assertOk()->assertSee('welcome, login at /login');
});

it('still serves central routes', function () {
    $this->get('/pricing')->assertOk()->assertSee('pricing:none');

    expect(Tenant::current())->toBeNull();
});

it('starts each test with a clean database', function () {
    expect(Post::count())->toBe(0);
});
