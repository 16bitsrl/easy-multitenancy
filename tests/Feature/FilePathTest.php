<?php

use Bit16\EasyMultitenancy\Support\FilePath;

/*
 * Paths compared with the folders of the app (base_path(), storage_path()).
 * On Windows they mix "\" and "/" (storage_path('app/images') gives
 * C:\app\storage\app/images) and the case of a letter does not matter: the
 * Windows cases run on every system, with the separator given.
 */

it('gives a path relative to a folder, with "/" on every system', function (string $path, string $folder, bool $windows, string $relative) {
    expect(FilePath::relativeTo($path, $folder, $windows))->toBe($relative);
})->with([
    'unix' => ['/srv/app/tests/Fixtures/Seeder.php', '/srv/app', false, 'tests/Fixtures/Seeder.php'],
    'unix, folder with a trailing slash' => ['/srv/app/routes/web.php', '/srv/app/', false, 'routes/web.php'],
    'windows' => ['D:\a\app\tests\Fixtures\Seeder.php', 'D:\a\app', true, 'tests/Fixtures/Seeder.php'],
    'windows, both separators' => ['C:\Temp/app\bootstrap\app.php', 'C:\Temp/app', true, 'bootstrap/app.php'],
    'windows, folder written with "/"' => ['C:\Temp\app\bootstrap\app.php', 'C:/Temp/app/', true, 'bootstrap/app.php'],
    'windows, another case' => ['c:\temp\APP\routes\web.php', 'C:\Temp\app', true, 'routes/web.php'],
]);

it('leaves a path outside the folder as it is', function (string $path, string $folder, bool $windows) {
    expect(FilePath::relativeTo($path, $folder, $windows))->toBe($path);
})->with([
    'unix' => ['/srv/other/app.php', '/srv/app', false],
    'unix, a folder starting with the same name' => ['/srv/app-old/app.php', '/srv/app', false],
    'unix, a backslash in a name' => ['/srv/app\routes/web.php', '/srv/app', false],
    'unix, another case' => ['/srv/APP/app.php', '/srv/app', false],
    'windows' => ['D:\vendor\app.php', 'C:\app', true],
    'windows, a folder starting with the same name' => ['C:\app-old\app.php', 'C:\app', true],
]);

it('tells whether a path is in a folder', function (string $path, string $folder, bool $windows, bool $within) {
    expect(FilePath::isWithin($path, $folder, $windows))->toBe($within);
})->with([
    'unix' => ['/srv/app/storage/app/images', '/srv/app/storage', false, true],
    'unix, the folder itself' => ['/srv/app/storage/', '/srv/app/storage', false, true],
    'unix, outside' => ['/srv/app/public/media', '/srv/app/storage', false, false],
    'unix, a folder starting with the same name' => ['/srv/app/storage-old', '/srv/app/storage', false, false],
    'windows, both separators' => ['C:\app\storage\app/images', 'C:\app\storage', true, true],
    'windows, the folder itself' => ['C:\app\storage/', 'C:\app\storage', true, true],
    'windows, another case' => ['c:\APP\storage\app', 'C:\app\storage', true, true],
    'windows, outside' => ['C:\app\public\media', 'C:\app\storage', true, false],
]);

it('compares the real paths when the paths as written differ', function () {
    mkdir($this->tenantPath.'/app/routes', 0755, true);
    touch($this->tenantPath.'/app/routes/web.php');
    symlink($this->tenantPath.'/app', $this->tenantPath.'/link');

    expect(FilePath::relativeTo($this->tenantPath.'/app/routes/web.php', $this->tenantPath.'/link'))->toBe('routes/web.php')
        ->and(FilePath::isWithin($this->tenantPath.'/link/routes', $this->tenantPath.'/app'))->toBeTrue();
})->skip(DIRECTORY_SEPARATOR === '\\', 'Links need the rights of an administrator on Windows.');
