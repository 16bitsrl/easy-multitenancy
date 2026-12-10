<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
 * Besides the disks listed in storage.disks, the other local disks holding
 * the app's files get a folder for each tenant: those in storage/ and those
 * whose URLs the disk builds. Local disks elsewhere (shipped with the code,
 * or in public/ with URLs the app builds itself) are left as they are.
 */

beforeEach(function () {
    $this->app->useStoragePath($this->tenantPath.'/storage');
    $this->app->usePublicPath($this->tenantPath.'/public');

    config()->set('filesystems.disks.local.root', storage_path('app/private'));
    config()->set('filesystems.disks.images', ['driver' => 'local', 'root' => storage_path('app/images')]);
    config()->set('filesystems.disks.media', ['driver' => 'local', 'root' => public_path('media'), 'url' => 'http://localhost/media']);
    config()->set('filesystems.disks.covers', ['driver' => 'local', 'root' => public_path('covers')]);
    config()->set('filesystems.disks.docs', ['driver' => 'local', 'root' => $this->tenantPath.'/docs']);

    $this->createTenant('acme');
    $this->createTenant('globex');
});

it('gives each tenant a folder in the other local disks of the app', function () {
    Route::middleware('web')->get('{tenant}/disks/write', function () {
        foreach (['images', 'media', 'covers', 'docs'] as $disk) {
            Storage::disk($disk)->put('file.txt', Tenant::current());
        }

        return Storage::disk('media')->url('file.txt');
    })->middleware('tenant');

    $this->get('/acme/disks/write')->assertOk()->assertSee('http://localhost/media/tenants/acme/file.txt');
    $this->get('/globex/disks/write')->assertOk();

    expect(file_get_contents(storage_path('app/images/tenants/acme/file.txt')))->toBe('acme')
        ->and(file_get_contents(storage_path('app/images/tenants/globex/file.txt')))->toBe('globex')
        ->and(file_get_contents(public_path('media/tenants/acme/file.txt')))->toBe('acme')
        // Its URLs are built by the app, which would not find the tenant folder.
        ->and(file_exists(public_path('covers/file.txt')))->toBeTrue()
        // Shipped with the code.
        ->and(file_exists($this->tenantPath.'/docs/file.txt'))->toBeTrue();
});

it('deletes the folder of the tenant in those disks too', function () {
    Tenant::identify('acme');
    Storage::disk('images')->put('file.txt', 'acme');
    Tenant::forget();

    expect(is_file(storage_path('app/images/tenants/acme/file.txt')))->toBeTrue();

    $this->artisan('tenant:delete', ['tenant' => 'acme', '--force' => true, '--files' => true])->assertExitCode(0);

    expect(is_dir(storage_path('app/images/tenants/acme')))->toBeFalse();
});

it('keeps only the listed disks when the other local disks are left out', function () {
    config()->set('easy-multitenancy.storage.other_local_disks', false);

    Tenant::identify('acme');
    Storage::disk('images')->put('file.txt', 'acme');
    Tenant::forget();

    expect(file_exists(storage_path('app/images/file.txt')))->toBeTrue();
});

it('notes in tenant:upgrade-check the local disks now given tenant folders, and those left shared', function () {
    app('router')->getRoutes()->getByName('legacy')->setAction(['uses' => fn ($item) => $item]);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->tenantPath.'/docs']])
        ->expectsOutputToContain('The local disks images, media now have a folder for each tenant')
        ->expectsOutputToContain('are shared by every tenant: covers')
        ->assertExitCode(0);
});
