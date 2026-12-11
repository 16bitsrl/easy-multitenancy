<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Http\UploadedFile;

/*
 * Livewire's file uploads (WithFileUploads) post the file to a signed URL of
 * Livewire's upload endpoint, then show it through its preview endpoint: on
 * central pages, central copies of these tenant routes.
 */

beforeEach(function () {
    $this->createTenant('acme');

    // Livewire's disk for uploads in tests.
    config()->set('filesystems.disks.tmp-for-tests', ['driver' => 'local', 'root' => sys_get_temp_dir().'/easy-multitenancy-uploads-'.getmypid()]);
});

function livewireCall($test, string $html, string $method, array $params)
{
    preg_match('/data-update-uri="([^"]+)"/', $html, $uri);
    preg_match('/wire:snapshot="([^"]+)"/', $html, $snapshot);

    return $test->withHeaders(['X-Livewire' => '1'])->postJson(html_entity_decode($uri[1]), [
        'components' => [['snapshot' => html_entity_decode($snapshot[1]), 'updates' => [], 'calls' => [['method' => $method, 'params' => $params, 'metadata' => []]]]],
    ])->assertOk();
}

function uploadPhoto($test, string $page): array
{
    $html = $test->get($page)->assertOk()->getContent();

    $started = livewireCall($test, $html, '_startUpload', ['photo', [['name' => 'photo.png', 'size' => 100, 'type' => 'image/png']], false]);
    $url = collect($started->json('components.0.effects.dispatches'))->firstWhere('name', 'upload:generatedSignedUrl')['params']['url'];

    $paths = $test->post($url, ['files' => [UploadedFile::fake()->image('photo.png')]])->assertOk()->json('paths');

    $snapshot = $started->json('components.0.snapshot');
    $finished = $test->withHeaders(['X-Livewire' => '1'])->postJson(livewireUpdateUri($html), [
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '_finishUpload', 'params' => ['photo', $paths, false], 'metadata' => []]]]],
    ])->assertOk();

    preg_match('/<img src="([^"]+)"/', $finished->json('components.0.effects.html'), $preview);

    return ['upload' => $url, 'preview' => html_entity_decode($preview[1])];
}

function livewireUpdateUri(string $html): string
{
    preg_match('/data-update-uri="([^"]+)"/', $html, $uri);

    return html_entity_decode($uri[1]);
}

it('uploads and previews files on a livewire page of a central route', function () {
    $urls = uploadPhoto($this, '/central-upload');

    expect(parse_url($urls['upload'], PHP_URL_PATH))->toStartWith('/livewire-')->toEndWith('/upload-file')
        ->and(parse_url($urls['preview'], PHP_URL_PATH))->toStartWith('/livewire-')->toContain('/preview-file/');

    $this->get($urls['preview'])->assertOk();
    expect(Tenant::current())->toBeNull();
});

it('keeps the endpoints of the tenant for the uploads of its pages', function () {
    $urls = uploadPhoto($this, '/acme/upload');

    expect(parse_url($urls['upload'], PHP_URL_PATH))->toStartWith('/acme/livewire-')
        ->and(parse_url($urls['preview'], PHP_URL_PATH))->toStartWith('/acme/livewire-');

    $this->get($urls['preview'])->assertOk();
});
