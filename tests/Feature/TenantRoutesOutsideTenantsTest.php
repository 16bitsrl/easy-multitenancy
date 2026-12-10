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
})->with([
    'another host' => '//evil.example/x',
    'an absolute URL' => 'https://evil.example',
    'a relative path' => 'dashboard',
    'a backslash' => '/\\evil.example',
    'a control character' => "/dash\nboard",
    // The browser resolves dot segments: they would leave the chosen tenant.
    'a parent segment' => '/../pricing',
    'parent segments to another tenant' => '/../../globex/dashboard',
    'a parent segment after a page' => '/dashboard/../../globex',
    'an encoded parent segment' => '/%2e%2e/pricing',
    'a double encoded parent segment' => '/%252E%252E/pricing',
    'a current segment' => '/./dashboard',
]);

it('keeps dots that are not path segments in the destination', function () {
    $this->createTenant('acme');

    $this->post('/', ['tenant' => 'acme', 'to' => '/files/report..v2.pdf?back=../list'])
        ->assertRedirect('/acme/files/report..v2.pdf?back=../list');
});

it('does not offer a destination outside the tenant on the tenant picker', function () {
    $this->get('/?to=%2F..%2Fpricing')->assertOk()->assertDontSee('name="to"', false);
});

it('still requires the tenant for routes that are not pages', function () {
    // A form or an endpoint (such as Livewire's update route) cannot go
    // through the tenant picker.
    route('session.post');
})->throws(UrlGenerationException::class);

it('does not count URL defaults left empty as given parameters', function () {
    URL::defaults(['item' => null]);

    expect(route('legacy', [5], false))->toBe('/?to=%2Flegacy%2F5');
});

it('links a tenant passed positionally straight to its page', function () {
    expect(route('dashboard', 'acme', false))->toBe('/acme/dashboard')
        ->and(route('dashboard', ['acme'], false))->toBe('/acme/dashboard')
        ->and(route('legacy', ['acme', 5], false))->toBe('/acme/legacy/5')
        ->and(to_route('dashboard', 'acme')->getTargetUrl())->toBe('http://localhost/acme/dashboard')
        // Parameters that leave the tenant out still go through the picker.
        ->and(route('legacy', [5], false))->toBe('/?to=%2Flegacy%2F5');
});

it('links the tenant picker when the tenant is given empty', function () {
    expect(route('dashboard', ['tenant' => null], false))->toBe('/?to=%2Fdashboard')
        ->and(route('dashboard', ['tenant' => ''], false))->toBe('/?to=%2Fdashboard')
        ->and(route('legacy', ['tenant' => null, 'item' => 5], false))->toBe('/?to=%2Flegacy%2F5');
});

it('links the tenant picker from an app served from a folder named like the start of the placeholder', function (string $folder) {
    $server = ['SCRIPT_NAME' => "/{$folder}/index.php", 'SCRIPT_FILENAME' => "/var/www/{$folder}/index.php"];

    $this->call('GET', "/{$folder}/.well-known/passkey-endpoints", [], [], [], $server)
        ->assertOk()
        ->assertJson(['enroll' => "http://localhost/{$folder}?to=%2Fdashboard"]);
})->with(['t', 'ten', 'tenant', 'sub']);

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
    $route = app('router')->get($uri, fn () => 'page')->middleware('tenant')->name('elsewhere');

    if ($domain !== null) {
        $route->domain($domain);
    }

    app('router')->getRoutes()->refreshNameLookups();

    route('elsewhere');
})->with([
    'tenant not in the first segment' => ['reports/{tenant}/summary', null],
    'route on another domain' => ['{tenant}/billing', 'billing.example.com'],
])->throws(UrlGenerationException::class);
