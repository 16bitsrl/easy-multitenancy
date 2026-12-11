<?php

/*
 * Livewire posts the updates of its components to the endpoint the app set
 * with Livewire::setUpdateRoute(), and refuses them on its default one.
 */

beforeEach(function () {
    $this->createTenant('acme');
});

function customUpdateUri(string $html): string
{
    preg_match('/data-update-uri="([^"]+)"/', $html, $matches);

    return parse_url(html_entity_decode($matches[1]), PHP_URL_PATH);
}

function saveThrough($test, string $html)
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $snapshot);

    return $test->withHeaders(['X-Livewire' => '1'])->postJson(customUpdateUri($html), [
        'components' => [['snapshot' => html_entity_decode($snapshot[1]), 'updates' => [], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]]]],
    ]);
}

it('updates the pages of tenants through the endpoint of the app', function (bool $cached) {
    if ($cached) {
        app('router')->setCompiledRoutes(app('router')->getRoutes()->compile());
    }

    $html = $this->get('/acme/save')->assertOk()->getContent();

    expect(customUpdateUri($html))->toBe('/acme/custom-livewire/update');
    saveThrough($this, $html)->assertOk();
})->with(['routes' => false, 'routes cached' => true]);

it('updates central pages through a central copy of the endpoint of the app', function (bool $cached) {
    if ($cached) {
        app('router')->setCompiledRoutes(app('router')->getRoutes()->compile());
    }

    $html = $this->get('/central-save')->assertOk()->getContent();

    expect(customUpdateUri($html))->toBe('/custom-livewire/update');
    saveThrough($this, $html)->assertOk();
})->with(['routes' => false, 'routes cached' => true]);

// With routes cached, Livewire keeps the route object it registered while
// booting, without the tenant segment.
it('updates the pages of tenants with the route of the app Livewire kept while booting with the routes cached', function () {
    app('router')->setCompiledRoutes(app('router')->getRoutes()->compile());
    app(Livewire\Mechanisms\HandleRequests\HandleRequests::class)->setUpdateRoute(
        fn ($handle) => (new Illuminate\Routing\Route(['POST'], 'custom-livewire/update', $handle))->name('custom.livewire.update')
    );

    $html = $this->get('/acme/save')->assertOk()->getContent();

    expect(customUpdateUri($html))->toBe('/acme/custom-livewire/update');
    saveThrough($this, $html)->assertOk();
});

// With routes cached, the route Livewire kept while booting has no tenant
// segment: in a tenant, the tenant route of the same endpoint is given.
function urlOfKeptRoute(string $uri, string $name): string
{
    return app('url')->toRoute((new Illuminate\Routing\Route(['POST'], $uri, fn () => null))->name($name), [], false);
}

it('gives in a tenant the tenant route of the endpoint Livewire kept, of the same name, with the routes cached', function () {
    $router = app('router');
    $router->middleware(['web', 'tenant'])->post('{tenant}/admin-livewire/update', fn () => 'ok')->name('admin.livewire.update');
    $router->middleware('web')->post('central-livewire/update', fn () => 'ok')->name('central.livewire.update');
    $router->getRoutes()->refreshNameLookups();
    $router->setCompiledRoutes($router->getRoutes()->compile());

    Bit16\EasyMultitenancy\Facades\Tenant::identify('acme');

    expect(urlOfKeptRoute('admin-livewire/update', 'admin.livewire.update'))->toBe('/acme/admin-livewire/update')
        ->and(urlOfKeptRoute('custom-livewire/update', 'custom.livewire.update'))->toBe('/acme/custom-livewire/update')
        ->and(parse_url(urlOfKeptRoute('livewire/update', 'default-livewire.update'), PHP_URL_PATH))->toStartWith('/acme/livewire-')
        // A route of that name outside tenants is not an endpoint of the tenant.
        ->and(urlOfKeptRoute('central-livewire/update', 'central.livewire.update'))->toBe('/acme/custom-livewire/update');
});

it('gives in a tenant the tenant routes of the uploads of Livewire for their central copies', function () {
    Bit16\EasyMultitenancy\Facades\Tenant::identify('acme');

    expect(parse_url(route('easy-multitenancy.central-livewire-upload-file'), PHP_URL_PATH))->toStartWith('/acme/livewire-')->toEndWith('/upload-file')
        ->and(parse_url(route('easy-multitenancy.central-livewire-preview-file', ['filename' => 'photo.png']), PHP_URL_PATH))->toStartWith('/acme/livewire-')->toEndWith('/preview-file/photo.png');
});
