<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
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

it('links a tenant passed positionally straight to its page', function () {
    expect(route('dashboard', 'acme', false))->toBe('/acme/dashboard')
        ->and(route('dashboard', ['acme'], false))->toBe('/acme/dashboard')
        ->and(route('legacy', ['acme', 5], false))->toBe('/acme/legacy/5')
        ->and(to_route('dashboard', 'acme')->getTargetUrl())->toBe('http://localhost/acme/dashboard')
        // Parameters that leave the tenant out still go through the picker.
        ->and(route('legacy', [5], false))->toBe('/?to=%2Flegacy%2F5');
});

it('signs URLs of tenant pages given the tenant positionally', function () {
    $this->createTenant('acme');
    app('router')->middleware(['web', 'tenant', 'signed'])->get('{tenant}/invitation', fn () => 'invited to '.Tenant::current())->name('invitation');
    app('router')->getRoutes()->refreshNameLookups();

    $url = URL::signedRoute('invitation', ['acme']);

    expect($url)->toStartWith('http://localhost/acme/invitation?signature=');

    $this->get($url)->assertOk()->assertSee('invited to acme');
});

it('links the tenant picker under the path of a forced root URL', function () {
    $this->createTenant('acme');
    URL::forceRootUrl('http://example.com/app');

    expect(route('dashboard'))->toBe('http://example.com/app?to=%2Fdashboard')
        ->and(route('legacy', ['item' => 5], false))->toBe('/app?to=%2Flegacy%2F5');

    // The proxy removes the folder: the app is requested at its root.
    $this->call('POST', 'http://example.com/', ['tenant' => 'acme', 'to' => '/dashboard'])
        ->assertRedirect('http://example.com/app/acme/dashboard');
});

it('still requires the tenant for routes the tenant picker cannot continue to', function (string $uri, ?string $domain) {
    // The picker continues to "/{tenant}/..." on the current host.
    $route = app('router')->get($uri, fn () => 'page')->name('elsewhere');

    if ($domain !== null) {
        $route->domain($domain);
    }

    app('router')->getRoutes()->refreshNameLookups();

    route('elsewhere');
})->with([
    'tenant not in the first segment' => ['reports/{tenant}/summary', null],
    'route on another domain' => ['{tenant}/billing', 'billing.example.com'],
])->throws(UrlGenerationException::class);
