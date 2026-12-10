<?php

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
