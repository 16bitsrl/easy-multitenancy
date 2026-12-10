<?php

use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\URL;

/*
 * A central page (or a well-known URL) linking a tenant page cannot know the
 * tenant: the link goes through the tenant picker, which continues there.
 */

it('serves well-known URLs at the root of the site', function () {
    $this->createTenant('acme');

    $this->get('/.well-known/passkey-endpoints')
        ->assertOk()
        ->assertJson(['enroll' => 'http://localhost?to=%2Fdashboard']);

    $this->get('/acme/.well-known/passkey-endpoints')->assertNotFound();
});

it('links tenant routes to the tenant picker when no tenant is active', function () {
    expect(route('dashboard'))->toBe('http://localhost?to=%2Fdashboard')
        ->and(route('dashboard', [], false))->toBe('/?to=%2Fdashboard')
        ->and(route('legacy', ['item' => 5, 'page' => 2], false))->toBe('/?to=%2Flegacy%2F5%3Fpage%3D2');
});

it('still requires the tenant for signed URLs', function () {
    URL::signedRoute('dashboard');
})->throws(UrlGenerationException::class);

it('continues from the tenant picker to the requested page', function () {
    $this->createTenant('acme');

    $this->get('/?to=%2Fdashboard')->assertOk()->assertSee('name="to" value="/dashboard"', false);

    $this->post('/', ['tenant' => 'acme', 'to' => '/dashboard'])->assertRedirect('/acme/dashboard');
});

it('ignores a destination that is not a path of the site', function (string $to) {
    $this->createTenant('acme');

    $this->post('/', ['tenant' => 'acme', 'to' => $to])->assertRedirect('/acme');
})->with(['//evil.example/x', 'https://evil.example', 'dashboard', '/\\evil.example']);

it('still requires the tenant for routes that are not pages', function () {
    // A form or an endpoint (such as Livewire's update route) cannot go
    // through the tenant picker.
    route('session.post');
})->throws(UrlGenerationException::class);
