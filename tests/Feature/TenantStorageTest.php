<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Storage;

/*
 * Every disk listed in storage.disks is scoped to the current tenant: files
 * land in a tenant folder (or object prefix) of that same disk, and the
 * default disk keeps pointing where the app configured it.
 */

beforeEach(function () {
    config()->set('filesystems.disks.local.root', $this->tenantPath.'/storage/private');
    config()->set('filesystems.disks.public.root', $this->tenantPath.'/storage/public');
    config()->set('filesystems.disks.public.url', 'http://localhost/storage');
    config()->set('filesystems.disks.s3', ['driver' => 's3', 'bucket' => 'files', 'root' => 'uploads']);
    config()->set('easy-multitenancy.storage.disks', ['local', 'public', 's3']);

    $this->createTenant('acme');
    $this->createTenant('contoso');
});

it('stores files of each tenant in its own folder of the same disk', function () {
    Tenant::identify('acme');
    Storage::disk('local')->put('report.txt', 'acme');
    Tenant::forget();

    expect(file_get_contents($this->tenantPath.'/storage/private/tenants/acme/report.txt'))->toBe('acme');

    Tenant::identify('contoso');
    expect(Storage::disk('local')->exists('report.txt'))->toBeFalse();
});

it('keeps the default disk unchanged', function () {
    $default = config('filesystems.default');

    Tenant::identify('acme');

    expect(config('filesystems.default'))->toBe($default)
        ->and(config('filesystems.disks.tenant'))->toBeNull();
});

it('generates public urls inside the tenant folder', function () {
    Tenant::identify('acme');

    expect(Storage::disk('public')->url('logo.png'))->toBe('http://localhost/storage/tenants/acme/logo.png');
});

it('scopes remote disks with an object prefix', function () {
    Tenant::identify('acme');

    expect(config('filesystems.disks.s3.root'))->toBe('uploads/tenants/acme');
});

it('restores every disk on forget', function () {
    Tenant::identify('acme');
    Tenant::forget();

    expect(config('filesystems.disks.local.root'))->toBe($this->tenantPath.'/storage/private')
        ->and(config('filesystems.disks.s3.root'))->toBe('uploads')
        ->and(Storage::disk('public')->url('logo.png'))->toBe('http://localhost/storage/logo.png');
});

// Laravel's "scoped" driver (and drivers wrapping a disk the same way) builds
// its disk from the configuration of the disk it wraps, as it is when the
// disk is first used: it must follow the tenant.
it('keeps the files of each tenant apart on disks wrapping a tenant disk, as scoped disks do', function () {
    // As FilesystemManager::createScopedDriver() does, without the Flysystem
    // adapter it needs: the configuration of the wrapped disk, with a prefix.
    $resolve = function (array $config) use (&$resolve): array {
        if (($config['driver'] ?? null) !== 'scoped-like') {
            return $config;
        }

        $parent = $resolve(config("filesystems.disks.{$config['disk']}"));

        return array_merge($parent, ['root' => rtrim($parent['root'], '/').'/'.$config['prefix']]);
    };
    Storage::extend('scoped-like', fn ($app, array $config) => Storage::build($resolve($config)));
    config()->set('filesystems.disks.exports', ['driver' => 'scoped-like', 'disk' => 'local', 'prefix' => 'exports']);
    config()->set('filesystems.disks.archive', ['driver' => 'scoped-like', 'disk' => 'exports', 'prefix' => 'old']);

    Tenant::identify('acme');
    Storage::disk('exports')->put('old/secret.txt', 'acme-confidential');
    expect(Storage::disk('archive')->get('secret.txt'))->toBe('acme-confidential');
    Tenant::forget();

    expect(Storage::disk('exports')->exists('old/secret.txt'))->toBeFalse()
        ->and(Storage::disk('archive')->exists('secret.txt'))->toBeFalse();

    Tenant::identify('contoso');
    expect(Storage::disk('exports')->exists('old/secret.txt'))->toBeFalse()
        ->and(Storage::disk('archive')->exists('secret.txt'))->toBeFalse();

    // From one tenant straight to another, as a worker or tenant:run may.
    Tenant::identify('acme');
    expect(Storage::disk('archive')->exists('secret.txt'))->toBeTrue();
    Tenant::identify('contoso');
    expect(Storage::disk('archive')->exists('secret.txt'))->toBeFalse();
    Tenant::forget();

    expect(file_get_contents($this->tenantPath.'/storage/private/tenants/acme/exports/old/secret.txt'))->toBe('acme-confidential');
});

describe('deleting or renaming a tenant while another one is active', function () {
    beforeEach(function () {
        config()->set('easy-multitenancy.storage.disks', ['local', 'public']);

        foreach (['acme', 'contoso'] as $tenant) {
            Tenant::identify($tenant);
            Storage::disk('local')->put('file.txt', $tenant);
            Tenant::forget();
        }
    });

    it('deletes the files of the tenant deleted', function () {
        Tenant::identify('contoso');
        Tenant::delete('acme', withFiles: true);

        expect(Storage::disk('local')->get('file.txt'))->toBe('contoso');
        Tenant::forget();

        expect(is_dir($this->tenantPath.'/storage/private/tenants/acme'))->toBeFalse()
            ->and(is_file($this->tenantPath.'/storage/private/tenants/contoso/file.txt'))->toBeTrue();
    });

    it('moves the files of the tenant renamed', function () {
        Tenant::identify('contoso');
        Tenant::rename('acme', 'acme-corp');

        expect(Storage::disk('local')->get('file.txt'))->toBe('contoso');
        Tenant::forget();

        expect(file_get_contents($this->tenantPath.'/storage/private/tenants/acme-corp/file.txt'))->toBe('acme')
            ->and(is_dir($this->tenantPath.'/storage/private/tenants/acme'))->toBeFalse()
            ->and(is_dir($this->tenantPath.'/storage/private/tenants/contoso/tenants'))->toBeFalse();
    });
});
