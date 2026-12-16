<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

$settings = fn () => implode(' ', [
    'setting:'.config('boot.setting'),
    'mail:'.config('mail.mailers.smtp.host'),
    'tenant:'.(Tenant::current() ?? 'none'),
    'identified:'.config('boot.identified', 0),
    'switched:'.config('boot.switched', 0),
    'db:'.DB::table('settings')->where('key', 'mail_host')->value('value'),
]);

Route::get('setting', $settings);
Route::get('probe', fn () => [
    'tenant' => Tenant::current(),
    'central_db' => basename((string) config('database.connections.central.database')),
    'central_value' => config('database.connections.central') ? DB::connection('central')->table('settings')->where('key', 'mail_host')->value('value') : null,
    'media_root' => str_replace(base_path(), '', Storage::disk('media')->path('')),
    'public_root' => str_replace(base_path(), '', (string) config('filesystems.disks.public.root')),
    'public_url' => config('filesystems.disks.public.url'),
    'session_cookie' => config('session.cookie'),
]);
Route::get('defer', function () {
    defer(fn () => file_put_contents(base_path('deferred.txt'), (Tenant::current() ?? 'none').' mail:'.config('mail.mailers.smtp.host')));

    return 'ok';
});
Route::get('session', function () {
    session(['seen' => true]);

    return 'ok';
});

Tenant::centralRoutes(function () use ($settings) {
    Route::get('central', $settings);
    Route::get('shared/info', $settings);
});
