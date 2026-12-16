<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures\BootSettings;

use Bit16\EasyMultitenancy\Events\DatabaseSwitched;
use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * A provider applying settings of the app read from its database when it
 * boots, as InvoiceShelf and Monica do (the mail server, the PDF driver).
 */
class BootSettingsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        try {
            $host = DB::table('settings')->where('key', 'mail_host')->value('value');
        } catch (QueryException) {
            $host = null;
        }

        config([
            'boot.setting' => $host ?? 'none',
            'mail.mailers.smtp.host' => $host ?? 'none',
        ]);

        Event::listen(TenantIdentified::class, fn () => config(['boot.identified' => config('boot.identified', 0) + 1]));
        Event::listen(DatabaseSwitched::class, fn () => config(['boot.switched' => config('boot.switched', 0) + 1]));
    }
}
