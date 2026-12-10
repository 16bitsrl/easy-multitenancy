<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Support\Facades\Storage;

/*
 * A streamed response writes its body while it is sent, once the request has
 * gone through the middleware (in tests, even after the kernel terminated):
 * it still reads the files and the database of its tenant.
 */

beforeEach(function () {
    config()->set('filesystems.disks.local.root', $this->tenantPath.'/storage/private');

    $this->createTenant('acme');

    Tenant::identify('acme');
    Storage::disk('local')->put('report.csv', 'acme-report');
    Post::create(['title' => 'First']);
    Post::create(['title' => 'Second']);
    Tenant::forget();
});

it('streams a download from the files and the database of the tenant', function () {
    $response = $this->get('/acme/stream/download')->assertOk();

    expect($response->streamedContent())->toBe('acme-report posts:2')
        ->and(Tenant::current())->toBeNull();
});

it('streams json from the database of the tenant', function () {
    $response = $this->get('/acme/stream/json')->assertOk();

    expect(json_decode($response->streamedContent(), true))->toBe(['posts' => ['First', 'Second']]);
});

it('downloads a file of the tenant', function (string $uri) {
    $response = $this->get($uri)->assertOk();

    $content = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
        ? $response->streamedContent()
        : file_get_contents($response->baseResponse->getFile()->getPathname());

    expect($content)->toBe('acme-report');
})->with(['storage download' => '/acme/stream/file', 'file download' => '/acme/stream/binary']);
