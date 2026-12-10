<?php

use Illuminate\Support\Facades\Event;

it('lets the test assert on the session written by a tenant request', function () {
    $this->actingAsTenant('acme');

    $this->from(route('posts.index'))
        ->post(route('posts.validate'), [])
        ->assertRedirect(route('posts.index'))
        ->assertSessionHasErrors('title');

    $this->get(route('session.flash'))->assertSessionHas('status', 'saved in acme');
});

it('passes session data set by the test to tenant requests', function () {
    $this->actingAsTenant('acme');

    $this->withSession(['value' => 'from the test'])
        ->get(route('session.read'))
        ->assertSee('value=from the test');
});

it('does not carry the session of one tenant into another', function () {
    $this->actingAsTenant('acme');
    $this->withSession(['value' => 'acme only'])->get(route('session.read'))->assertSee('value=acme only');

    $this->actingAsTenant('globex');
    $this->get(route('session.read'))->assertSee('value=none');
});

it('continues the session of a tenant from one request to the next', function () {
    $this->actingAsTenant('acme');

    $this->get(route('session.write', ['value' => 'kept']))->assertOk();
    $this->get(route('session.read'))->assertSee('value=kept');
});

it('does not carry the session of a tenant into central requests', function () {
    $this->actingAsTenant('acme');
    $this->get(route('session.write', ['value' => 'acme only']))->assertOk();

    $this->get('/central-session')
        ->assertSee('value=none')
        ->assertDontSee('_acme');

    // As in a browser, which keeps the tenant's session cookie meanwhile.
    $this->get(route('session.read'))->assertSee('value=acme only');
});

it('keeps the session guard on the session the test asserts on', function () {
    $this->actingAsTenant('acme');

    $this->get(route('session.write', ['value' => 'kept']))->assertOk();

    expect(auth()->guard()->getSession())->toBe(app('session.store'))
        ->and(session('value'))->toBe('kept');
});

it('passes session data set by the test to tenant requests with the events faked', function () {
    Event::fake();
    $this->actingAsTenant('acme');

    $this->withSession(['value' => 'from the test'])
        ->get(route('session.read'))
        ->assertSee('value=from the test');
});

it('continues the session of a tenant from one request to the next with the events faked', function () {
    Event::fake();
    $this->actingAsTenant('acme');

    $this->get(route('session.write', ['value' => 'kept']))->assertOk();
    $this->get(route('session.read'))->assertSee('value=kept');
});

it('writes the session data of the test to the tenant it acts as after a request elsewhere', function (string $elsewhere) {
    $this->actingAsTenant('acme');
    $this->createTenant('globex');
    $this->get(route('session.write', ['value' => 'acme initial']))->assertOk();

    $this->get($elsewhere)->assertOk();

    $this->withSession(['value' => 'from the test'])
        ->get(route('session.read'))
        ->assertSee('value=from the test');

    $this->get($elsewhere)->assertOk()->assertDontSee('from the test');
})->with(['a central page' => '/central-session', 'another tenant' => '/globex/session/read']);

it('lets the test assert on the session of a request made elsewhere', function () {
    $this->actingAsTenant('acme');
    $this->createTenant('globex');

    $this->get('/globex/session/flash')->assertSessionHas('status', 'saved in globex');
});

it('keeps the session data set by the test in several steps', function () {
    $this->actingAsTenant('acme');

    $this->withSession(['value' => 'first']);
    $this->withSession(['other' => 'second']);

    $this->get(route('session.read'))->assertSee('value=first');
});
