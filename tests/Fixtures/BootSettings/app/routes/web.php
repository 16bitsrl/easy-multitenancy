<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

$settings = fn () => implode(' ', [
    'setting:'.config('boot.setting'),
    'mail:'.config('mail.mailers.smtp.host'),
    'tenant:'.(Tenant::current() ?? 'none'),
    'identified:'.config('boot.identified', 0),
    'switched:'.config('boot.switched', 0),
    'db:'.DB::table('settings')->where('key', 'mail_host')->value('value'),
]);

Route::get('setting', $settings);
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
