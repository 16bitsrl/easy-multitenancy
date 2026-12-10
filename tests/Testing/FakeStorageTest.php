<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Http\UploadedFile;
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
