<?php

/*
 * The configuration the listeners of a tenant set is put back when the tenant
 * is left: processes serving many tenants (queue workers, tenant:run, the
 * scheduler, Octane) must not give it to the central context or to the next
 * tenant. Round 10, from the final review (F-1, F-2).
 */

use Bit16\EasyMultitenancy\Events\DatabaseSwitched;
use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

beforeEach(function () {
    config()->set('cache.default', 'array');

    $this->createTenant('acme');
    $this->createTenant('globex');
});

// F-1: a key set in two steps, by a listener of DatabaseSwitched (a key that
// exists) and by one of TenantIdentified (a sibling the config does not
// have). The second step remembers the parent as the first left it.
it('puts back the configuration a tenant set in two steps, in DatabaseSwitched then TenantIdentified', function () {
    config()->set('services.stripe', ['secret' => 'sk_platform', 'key' => 'pk_platform']);

    Event::listen(DatabaseSwitched::class, function (DatabaseSwitched $event) {
        if ($event->tenant === 'acme') {
            config(['services.stripe.secret' => 'sk_live_ACME']);
        }
    });

    Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
        if ($event->tenant === 'acme') {
            config(['services.stripe.webhook_secret' => 'whsec_ACME']);
        }
    });

    Tenant::identify('acme');
    expect(config('services.stripe'))->toBe(['secret' => 'sk_live_ACME', 'key' => 'pk_platform', 'webhook_secret' => 'whsec_ACME']);
    Tenant::forget();

    $central = config('services.stripe');

    Tenant::identify('globex');
    $globex = config('services.stripe');
    Tenant::forget();

    expect($central)->toBe(['secret' => 'sk_platform', 'key' => 'pk_platform'])
        ->and($globex)->toBe(['secret' => 'sk_platform', 'key' => 'pk_platform']);
});

// F-1b: one listener, the tenant identified twice while active (code written
// for 1.x calling Tenant::identify() in a job of the tenant).
it('puts back the configuration of a tenant identified twice whose listener adds a key the second time', function () {
    config()->set('services.stripe', ['secret' => 'sk_platform']);

    $times = 0;
    Event::listen(TenantIdentified::class, function (TenantIdentified $event) use (&$times) {
        config(['services.stripe.secret' => 'sk_live_'.$event->tenant]);

        if (++$times === 2) {
            config(['services.stripe.account' => 'acct_'.$event->tenant]);
        }
    });

    Tenant::identify('acme');
    Tenant::identify('acme');
    Tenant::forget();

    expect(config('services.stripe'))->toBe(['secret' => 'sk_platform']);
});

// The same when the tenant is switched to another and back while the
// listeners keep adding keys.
it('puts back the configuration of tenants switched in turn whose listeners add nested keys', function () {
    config()->set('services.stripe', ['secret' => 'sk_platform']);

    Event::listen(DatabaseSwitched::class, fn (DatabaseSwitched $event) => config(['services.stripe.secret' => 'sk_'.$event->tenant]));
    Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config(['services.stripe.options.account' => 'acct_'.$event->tenant]));

    Tenant::identify('acme');
    Tenant::identify('globex');
    expect(config('services.stripe'))->toBe(['secret' => 'sk_globex', 'options' => ['account' => 'acct_globex']]);
    Tenant::identify('acme');
    Tenant::forget();

    expect(config('services.stripe'))->toBe(['secret' => 'sk_platform']);
});

// F-2: a listener keeps the settings of the tenant under a key of its own,
// which config/ does not have.
it('puts back a configuration key of its own a listener set for a tenant', function () {
    Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
        if ($event->tenant === 'acme') {
            config(['branding.color' => 'acme-red', 'branding.reply_to' => 'billing@acme.example']);
        }
    });

    Tenant::identify('acme');
    expect(config('branding.reply_to'))->toBe('billing@acme.example');
    Tenant::forget();
    $central = config('branding.reply_to');

    Tenant::identify('globex');
    $globex = config('branding.reply_to');
    Tenant::forget();

    expect([$central, $globex])->toBe([null, null]);
});

// What the exception of the first level is for: the configuration a service
// provider merges when it is loaded the first time, by a listener of a
// tenant (a deferred provider), stays for the process.
it('keeps the configuration of a service provider loaded by a listener of a tenant', function () {
    Event::listen(TenantIdentified::class, function () {
        app()->register(ConfigurationPutBackLateProvider::class);
    });

    Tenant::identify('acme');
    Tenant::forget();

    expect(config('late-package.enabled'))->toBeTrue();
});

// F-2b: what tenant:upgrade-check says of that key is then true.
it('tells in tenant:upgrade-check that a key of its own a listener sets is put back, and puts it back', function () {
    Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
        config(['branding.color' => 'red']);
    });

    Artisan::call('tenant:upgrade-check');

    expect(Artisan::output())->toContain('(branding.color) is now put back');

    Tenant::identify('acme');
    Tenant::forget();

    expect(config('branding.color'))->toBeNull();
});

class ConfigurationPutBackLateProvider extends ServiceProvider
{
    public function register(): void
    {
        config()->set('late-package', ['enabled' => true]);
    }
}
