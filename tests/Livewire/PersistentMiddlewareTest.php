<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Livewire\Mechanisms\HandleComponents\Checksum;

/*
 * A Livewire update request replays the middleware marked as persistent on
 * the route of the page. The tenant parameter must be gone by then, as in the
 * request of the page: a component property named like it would be bound to it.
 */

beforeEach(function () {
    $this->createTenant('acme');
});

function livewireUpdate($test, string $tenant, string $page, array $calls)
{
    $html = $test->get("/{$tenant}/{$page}")->assertOk()->getContent();

    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
    $snapshot = html_entity_decode($matches[1]);

    Tenant::identify($tenant);
    $endpoint = route('default-livewire.update', [], false);
    Tenant::forget();

    return $test->withHeaders(['X-Livewire' => '1'])->postJson($endpoint, [
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => $calls]],
    ]);
}

it('runs the update of a page with a property named like the tenant parameter inside the tenant', function () {
    $response = livewireUpdate($this, 'acme', 'teams/new', [['method' => 'save', 'params' => [], 'metadata' => []]]);

    $response->assertOk();
    expect(json_decode($response->json('components.0.snapshot'), true)['data']['savedIn'])->toBe('acme')
        ->and(Tenant::current())->toBeNull();
});

it('refuses the update of a page of another tenant', function () {
    $this->createTenant('globex');

    $html = $this->get('/acme/save')->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    Tenant::identify('globex');
    $endpoint = route('default-livewire.update', [], false);
    Tenant::forget();

    $this->withHeaders(['X-Livewire' => '1'])->postJson($endpoint, [
        'components' => [['snapshot' => html_entity_decode($matches[1]), 'updates' => [], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]]]],
    ])->assertNotFound();
});

it('refuses the update of a page of another tenant even when the snapshot names the endpoint of the current one', function () {
    // Livewire binds a snapshot to the update URL it was rendered with (since
    // 4.4.12). Signed for the update URL of globex but describing a page of
    // acme (as an older Livewire, or a stolen key, would let through), the
    // update is refused by the tenant middleware replayed on the page route.
    $this->createTenant('globex');

    $html = $this->get('/acme/save')->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
    $snapshot = json_decode(html_entity_decode($matches[1]), true);

    Tenant::identify('globex');
    $endpoint = route('default-livewire.update', [], false);
    Tenant::forget();

    unset($snapshot['checksum']);
    $snapshot['memo']['update'] = $endpoint;
    $snapshot['checksum'] = Checksum::generate($snapshot);

    expect($snapshot['memo']['path'])->toBe('acme/save');

    $this->withHeaders(['X-Livewire' => '1'])->postJson($endpoint, [
        'components' => [['snapshot' => json_encode($snapshot), 'updates' => [], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]]]],
    ])->assertNotFound();
});
