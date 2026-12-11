<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Storage;

/*
 * A disk replaced with Storage::fake() stays a fake in every tenant, with a
 * folder of its own for each tenant: the files the app stores are where the
 * test looks for them, never in the app's real storage.
 */

beforeEach(function () {
    config()->set('filesystems.disks.local.root', $this->tenantTestPath.'/real/private');
    config()->set('filesystems.disks.public.root', $this->tenantTestPath.'/real/public');
});

it('keeps a disk faked by the test in the requests of its tenant', function () {
    $this->actingAsTenant('acme');
    Storage::fake('public');

    $path = $this->post('/acme/files', ['photo' => UploadedFile::fake()->image('photo.jpg')])->assertOk()->getContent();

    Storage::disk('public')->assertExists($path);
    expect(is_dir($this->tenantTestPath.'/real'))->toBeFalse();
});

it('lets the requests of a tenant read what the test stored in a faked disk', function () {
    $this->actingAsTenant('acme');
    Storage::fake('local');
    Storage::disk('local')->put('import.csv', 'rows');

    $this->get('/acme/files/import.csv')->assertOk()->assertSee('rows');
});

it('keeps the files of each tenant apart in a faked disk', function () {
    Storage::fake('local');

    $this->actingAsTenant('acme');
    Storage::disk('local')->put('report.txt', 'acme');

    $this->actingAsTenant('globex');
    Storage::disk('local')->assertMissing('report.txt');

    $this->get('/acme/files/report.txt')->assertOk()->assertSee('acme');
    $this->get('/globex/files/report.txt')->assertOk()->assertSee('missing');

    Tenant::forget();
    Storage::disk('local')->assertMissing('report.txt');
    expect(is_dir($this->tenantTestPath.'/real'))->toBeFalse();
});

it('shows the context the disk was faked in only its own files', function () {
    $this->actingAsTenant('acme');
    Storage::fake('local');
    $this->createTenant('globex');

    $this->get('/globex/files/x.txt')->assertOk();
    Tenant::identify('globex');
    Storage::disk('local')->put('g.txt', 'globex');
    Tenant::forget();
    Storage::disk('local')->put('central.txt', 'central');
    Tenant::identify('acme');

    Storage::disk('local')->assertDirectoryEmpty('/');
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('shows the central context only its own files when the disk was faked there', function () {
    Storage::fake('public');

    $this->actingAsTenant('acme');
    Storage::disk('public')->put('invoice.pdf', 'acme');
    Tenant::forget();

    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('starts each fake of a context empty when the disk is faked again', function () {
    Storage::fake('local');
    $this->actingAsTenant('acme');
    Storage::disk('local')->put('old.txt', 'old');
    Tenant::forget();

    Storage::fake('local');
    Tenant::identify('acme');

    Storage::disk('local')->assertMissing('old.txt');
});

it('builds temporary URLs in every context of a faked disk', function () {
    Storage::fake('local');
    $this->actingAsTenant('acme');

    expect(Storage::disk('local')->temporaryUrl('a.txt', now()->addMinute()))->toContain('a.txt?expiration=')
        ->and(Storage::disk('local')->temporaryUploadUrl('a.txt', now()->addMinute())['url'])->toContain('a.txt?expiration=');
});

it('keeps a disk faked again in the middle of a test', function () {
    $this->actingAsTenant('acme');
    Storage::fake('local');
    Storage::disk('local')->put('first.txt', 'first');

    Storage::fake('local');
    Storage::disk('local')->put('second.txt', 'second');

    $this->get('/acme/files/second.txt')->assertOk()->assertSee('second');
    $this->get('/acme/files/first.txt')->assertOk()->assertSee('missing');
});

it('follows a disk faked again in another context than the first time', function () {
    Storage::fake('local');

    $this->actingAsTenant('acme');
    Storage::fake('local');
    Storage::disk('local')->put('report.txt', 'acme');

    $this->get('/acme/files/report.txt')->assertOk()->assertSee('acme');
    Storage::disk('local')->assertExists('report.txt');
});

it('keeps a disk faked in a parallel test process in the requests of its tenant', function () {
    ParallelTesting::resolveTokenUsing(fn () => '7');
    $this->actingAsTenant('acme');
    Storage::fake('local');
    Storage::disk('local')->put('import.csv', 'rows');

    $this->get('/acme/files/import.csv')->assertOk()->assertSee('rows');
    expect(is_dir($this->tenantTestPath.'/real'))->toBeFalse();
});

it('keeps the files of each context of a persistent fake when faked again', function () {
    Storage::persistentFake('local');
    $this->actingAsTenant('acme');
    Storage::disk('local')->put('kept.txt', 'kept');
    Tenant::forget();

    Storage::persistentFake('local');
    Tenant::identify('acme');

    Storage::disk('local')->assertExists('kept.txt');

    Tenant::forget();
    (new Illuminate\Filesystem\Filesystem())->deleteDirectory(storage_path('framework/testing/disks/local__contexts'));
});

it('keeps a faked disk wrapping a disk of the tenants', function () {
    config()->set('filesystems.disks.reports', ['driver' => 'scoped', 'disk' => 'local', 'prefix' => 'reports']);
    Storage::fake('reports');
    Storage::disk('reports')->put('summary.txt', 'central');

    $this->actingAsTenant('acme');

    Storage::disk('reports')->assertExists('summary.txt');
    expect(is_dir($this->tenantTestPath.'/real'))->toBeFalse();
});

it('deletes the folder of a tenant from a faked disk, also from another tenant', function () {
    Storage::fake('local');
    Storage::fake('public');
    Storage::disk('local')->put('tenants/acme/report.txt', 'acme');

    $this->actingAsTenant('globex');
    $this->createTenant('acme');
    Tenant::delete('acme', withFiles: true);
    Tenant::forget();

    Storage::disk('local')->assertMissing('tenants/acme/report.txt');
    expect(is_dir($this->tenantTestPath.'/real'))->toBeFalse();
});
