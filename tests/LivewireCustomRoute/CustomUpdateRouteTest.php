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
