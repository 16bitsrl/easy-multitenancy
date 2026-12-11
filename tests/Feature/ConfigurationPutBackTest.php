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

// Round 11 (C-1): the mirror of F-1. A key the config does not have is added
// in the first step and changed in the second: the second step must not
// remember it with the value the first one gave it, the tenant's.
it('puts back a key added by a listener of DatabaseSwitched and changed by one of TenantIdentified', function () {
    config()->set('services.stripe', ['secret' => 'sk_platform']);

    Event::listen(DatabaseSwitched::class, function (DatabaseSwitched $event) {
        if ($event->tenant === 'acme') {
            config(['services.stripe.webhook_secret' => 'whsec_ACME_test']);
        }
    });

    Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
        if ($event->tenant === 'acme') {
            config(['services.stripe.webhook_secret' => 'whsec_ACME_live']);
        }
    });

    Tenant::identify('acme');
    Tenant::forget();
    $central = config('services.stripe');

    Tenant::identify('globex');
    $globex = config('services.stripe');
    Tenant::forget();

    expect([$central, $globex])->toBe([['secret' => 'sk_platform'], ['secret' => 'sk_platform']]);
});

// C-1b: a key of its own set by one listener, for a tenant identified again
// once its settings changed (a job saving them and applying them).
it('puts back a key of its own a listener set twice for a tenant, with another value the second time', function () {
    $tokens = ['acme' => 'old-token-of-acme'];

    Event::listen(TenantIdentified::class, function (TenantIdentified $event) use (&$tokens) {
        if (isset($tokens[$event->tenant])) {
            config(['integrations.crm.token' => $tokens[$event->tenant]]);
        }
    });

    Tenant::identify('acme');
    $tokens['acme'] = 'new-token-of-acme';
    Tenant::identify('acme');
    expect(config('integrations.crm.token'))->toBe('new-token-of-acme');
    Tenant::forget();
    $central = config('integrations.crm.token');

    Tenant::identify('globex');
    $globex = config('integrations.crm.token');
    Tenant::forget();

    expect([$central, $globex])->toBe([null, null]);
});

// Only the keys under one remembered are put back with it, not those whose
// name starts the same (services.stripe_connect under services.stripe).
it('puts back a key whose name starts as one remembered already', function () {
    config()->set('services.stripe', ['secret' => 'sk_platform']);
    config()->set('services.stripe_connect', ['secret' => 'sk_connect_platform']);

    Event::listen(DatabaseSwitched::class, function (DatabaseSwitched $event) {
        if ($event->tenant === 'acme') {
            config(['services.stripe.webhook_secret' => 'whsec_ACME']);
        }
    });

    Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
        if ($event->tenant === 'acme') {
            config(['services.stripe_connect.secret' => 'sk_connect_ACME']);
        }
    });

    Tenant::identify('acme');
    Tenant::forget();

    expect(config('services.stripe'))->toBe(['secret' => 'sk_platform'])
        ->and(config('services.stripe_connect'))->toBe(['secret' => 'sk_connect_platform']);
});

it('puts back the configuration set in three steps, each remembering a key above the last', function () {
    config()->set('services.crm', ['api' => ['token' => 'central', 'url' => 'https://crm.test']]);

    $step = 0;
    Event::listen(TenantIdentified::class, function () use (&$step) {
        match (++$step) {
            1 => config(['services.crm.api.token' => 'acme']),
            2 => config(['services.crm.api.version' => 2]),
            3 => config(['services.crm.region' => 'eu']),
            default => null,
        };
    });

    Tenant::identify('acme');
    Tenant::identify('acme');
    Tenant::identify('acme');
    expect(config('services.crm'))->toBe(['api' => ['token' => 'acme', 'url' => 'https://crm.test', 'version' => 2], 'region' => 'eu']);
    Tenant::forget();

    expect(config('services.crm'))->toBe(['api' => ['token' => 'central', 'url' => 'https://crm.test']]);
});

it('gives back the configuration set in two steps to a tenant left for a while', function () {
    config()->set('services.stripe', ['secret' => 'sk_platform', 'key' => 'pk_platform']);

    Event::listen(DatabaseSwitched::class, fn (DatabaseSwitched $event) => config(['services.stripe.secret' => 'sk_'.$event->tenant]));
    Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config(['services.stripe.webhook_secret' => 'whsec_'.$event->tenant, 'branding.color' => $event->tenant]));

    Tenant::identify('acme');
    $giveBack = Tenant::leaveForAWhile();
    $central = [config('services.stripe'), config()->has('branding')];

    Tenant::identify('globex');
    Tenant::forget();

    $giveBack();
    $acme = [config('services.stripe'), config('branding.color')];
    Tenant::forget();

    expect($central)->toBe([['secret' => 'sk_platform', 'key' => 'pk_platform'], false])
        ->and($acme)->toBe([['secret' => 'sk_acme', 'key' => 'pk_platform', 'webhook_secret' => 'whsec_acme'], 'acme'])
        ->and(config('services.stripe'))->toBe(['secret' => 'sk_platform', 'key' => 'pk_platform'])
        ->and(config()->has('branding'))->toBeFalse();
});

// C-3: a key of the first level a listener added is removed, not set to
// null: config() gives its default again, as before the first tenant.
it('removes a key of the first level a listener added once the tenant is left', function () {
    Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
        if ($event->tenant === 'acme') {
            config(['features' => ['beta']]);
        }
    });

    Tenant::identify('acme');
    Tenant::forget();
    $central = [config('features', []), config()->has('features')];

    Tenant::identify('globex');
    $globex = [config('features', []), config()->has('features')];
    Tenant::forget();

    expect([$central, $globex])->toBe([[[], false], [[], false]]);
});

class ConfigurationPutBackLateProvider extends ServiceProvider
{
    public function register(): void
    {
        config()->set('late-package', ['enabled' => true]);
    }
}
