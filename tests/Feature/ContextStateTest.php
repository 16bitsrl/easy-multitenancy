<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\SendTenantMail;
use Bit16\EasyMultitenancy\Tests\Fixtures\TenantMailNotification;
use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Mail\Markdown;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

/*
 * State an app keeps in the process (memoized with once(), configuration set
 * at runtime) belongs to the context it was made in: a queue worker, Octane or
 * tenant:run serve many tenants in one process.
 */

function memoizedTenant(): string
{
    return once(fn () => Tenant::current() ?? 'central');
}

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
});

it('does not reuse values memoized with once() in another tenant', function () {
    expect(memoizedTenant())->toBe('central');

    Tenant::identify('acme');
    expect(memoizedTenant())->toBe('acme');

    Tenant::identify('globex');
    expect(memoizedTenant())->toBe('globex');

    Tenant::forget();
    expect(memoizedTenant())->toBe('central');
});

it('runs a command memoizing with once() in each tenant with tenant:run', function () {
    Artisan::command('memoized:show', fn () => $this->line('memoized:'.memoizedTenant()));

    $this->artisan('tenant:run', ['artisan' => 'memoized:show'])
        ->expectsOutputToContain('memoized:acme')
        ->expectsOutputToContain('memoized:globex')
        ->assertExitCode(0);
});

it('does not carry the mail configuration a tenant changed over to the next context', function () {
    config()->set('mail.from.address', 'central@example.com');

    Tenant::identify('acme');
    config()->set('mail.from.address', 'status@acme.example');
    config()->set('mail.default', 'acme-smtp');

    Tenant::identify('globex');
    expect(config('mail.from.address'))->toBe('central@example.com')
        ->and(config('mail.default'))->not->toBe('acme-smtp')
        ->and(config('session.cookie'))->toEndWith('_globex')
        ->and(config('database.connections.tenant.database'))->toEndWith('globex.sqlite');

    Tenant::forget();
    expect(config('mail.from.address'))->toBe('central@example.com')
        ->and(config('mail.default'))->not->toBe('acme-smtp')
        ->and(config('session.cookie'))->not->toContain('globex');
});

// How a queue worker and Octane leave a tenant: forget(), not another tenant.
it('puts the mail configuration back when the tenant is forgotten, for the central context and the next tenant', function () {
    config()->set('mail.from.address', 'central@example.com');

    Tenant::identify('acme');
    config()->set('mail.from.address', 'status@acme.example');
    Tenant::forget();

    expect(config('mail.from.address'))->toBe('central@example.com');

    Tenant::identify('globex');
    expect(config('mail.from.address'))->toBe('central@example.com');
});

it('keeps the rest of the configuration the app changed in a tenant, as without the package', function () {
    config()->set('services.example.key', 'central');

    Tenant::identify('acme');
    config()->set('services.example.key', 'acme');
    app()->setLocale('it');
    Tenant::forget();

    expect(config('services.example.key'))->toBe('acme')
        ->and(app()->getLocale())->toBe('it');
});

it('puts back the other configuration listed in context.restored_config', function () {
    config()->set('easy-multitenancy.context.restored_config', ['mail', 'services.example']);
    config()->set('services.example.key', 'central');
    config()->set('services.other.key', 'central');

    Tenant::identify('acme');
    config()->set('services.example.key', 'acme');
    config()->set('services.other.key', 'acme');

    Tenant::identify('globex');
    expect(config('services.example.key'))->toBe('central')
        ->and(config('services.other.key'))->toBe('acme');

    config()->set('services.example.key', 'globex');
    Tenant::forget();

    expect(config('services.example.key'))->toBe('central');
});

// A queue worker: a deferred provider loaded for the first time by a job of a
// tenant merges its configuration there, once for the process.
it('keeps the configuration merged by a provider first loaded inside a tenant', function () {
    $provider = new class ($this->app) extends Illuminate\Support\ServiceProvider {
        public function register(): void
        {
            config()->set('lazy-package', array_merge(['driver' => 'default'], config('lazy-package', [])));
            $this->app->singleton('lazy-package', fn () => new stdClass());
        }
    };

    Tenant::identify('acme');
    $this->app->register($provider);
    Tenant::forget();

    Tenant::identify('globex');
    expect(config('lazy-package.driver'))->toBe('default');
});

it('keeps the configuration of a tenant identified again while active', function () {
    Tenant::identify('acme');
    config()->set('services.example.key', 'acme');

    Tenant::identify('acme');

    expect(config('services.example.key'))->toBe('acme');
});

describe('mail configured by the app for each tenant', function () {
    beforeEach(function () {
        Schema::connection('testing')->create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        config()->set('queue.default', 'database');
        config()->set('queue.failed.driver', 'null');
        config()->set('mail.default', 'array');

        // As Cachet does: the sender comes from the settings of the tenant,
        // applied once the mail manager is resolved.
        $this->app->afterResolving('mail.manager', function () {
            $context = Tenant::current() ?? 'central';

            config()->set('mail.from', ['address' => "status@{$context}.example", 'name' => "Mailer {$context}"]);
        });

        $this->sent = [];
        Event::listen(MessageSent::class, function (MessageSent $event) {
            $this->sent[$event->message->getTo()[0]->getAddress()] = $event->message->getFrom()[0]->getAddress();
        });
    });

    it('sends the mail of each tenant with its own sender from one worker', function () {
        foreach (['acme', 'globex', null] as $tenant) {
            $tenant === null ? Tenant::forget() : Tenant::identify($tenant);
            SendTenantMail::dispatch();
        }
        Tenant::forget();

        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

        expect($this->sent)->toBe([
            'mail-acme@example.com' => 'status@acme.example',
            'notification-acme@example.com' => 'status@acme.example',
            'mail-globex@example.com' => 'status@globex.example',
            'notification-globex@example.com' => 'status@globex.example',
            'mail-central@example.com' => 'status@central.example',
            'notification-central@example.com' => 'status@central.example',
        ]);
    });

    it('keeps mail and notifications faked in every context', function () {
        Mail::fake();
        Notification::fake();

        Tenant::identify('acme');
        (new SendTenantMail())->handle();
        Tenant::identify('globex');
        (new SendTenantMail())->handle();
        Tenant::forget();

        Mail::assertSentCount(0);
        Mail::assertNothingOutgoing();
        Notification::assertSentOnDemand(TenantMailNotification::class);
        Notification::assertSentTimes(TenantMailNotification::class, 2);
    });
});

describe('mail manager set up by the app', function () {
    it('keeps a mail transport the app registered with Mail::extend() while booting', function () {
        // As a third-party driver does in the boot() of its provider.
        Mail::extend('brevo', fn () => new ArrayTransport());
        config()->set('mail.mailers.brevo', ['transport' => 'brevo']);
        config()->set('mail.default', 'brevo');

        Mail::raw('central', fn ($m) => $m->to('central@example.com')->subject('x'));

        app('router')->middleware('web')->get('{tenant}/send', function () {
            Mail::raw('tenant', fn ($m) => $m->to('tenant@example.com')->subject('x'));

            return 'sent';
        })->middleware('tenant');

        $this->withoutExceptionHandling()->get('/acme/send')->assertOk()->assertSee('sent');

        Tenant::identify('globex');
        Mail::raw('worker', fn ($m) => $m->to('worker@example.com')->subject('x'));
        Tenant::forget();

        expect(Mail::mailer('brevo')->getSymfonyTransport())->toBeInstanceOf(ArrayTransport::class);
    });

    it('keeps the global addresses the app set while booting (Mail::alwaysTo() on staging)', function () {
        config()->set('mail.default', 'array');
        Mail::alwaysTo('staging-inbox@example.com');
        Mail::alwaysReplyTo('support@example.com');

        $recipients = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$recipients) {
            $recipients[] = $event->message->getTo()[0]->getAddress().' '.$event->message->getReplyTo()[0]->getAddress();
        });

        Mail::raw('central', fn ($m) => $m->to('real-customer@example.com')->subject('x'));

        Tenant::identify('acme');
        Mail::raw('tenant', fn ($m) => $m->to('real-customer@example.com')->subject('x'));
        Tenant::identify('globex');
        Mail::raw('tenant', fn ($m) => $m->to('real-customer@example.com')->subject('x'));
        Tenant::forget();
        Mail::raw('central', fn ($m) => $m->to('real-customer@example.com')->subject('x'));

        expect($recipients)->toBe(array_fill(0, 4, 'staging-inbox@example.com support@example.com'));
    });

    it('builds the Markdown mail renderer again with the theme of each tenant', function () {
        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config()->set('mail.markdown.theme', "theme-{$event->tenant}"));

        Tenant::identify('acme');
        $acme = (fn () => $this->theme)->call(app(Markdown::class));
        Tenant::identify('globex');
        $globex = (fn () => $this->theme)->call(app(Markdown::class));
        Tenant::forget();

        expect($acme)->toBe('theme-acme')
            ->and($globex)->toBe('theme-globex')
            ->and((fn () => $this->theme)->call(app(Markdown::class)))->toBe('default');
    });
});

it('does not keep the user authenticated in a tenant for another tenant served by the same process', function () {
    foreach (['acme', 'globex'] as $tenant) {
        Tenant::identify($tenant);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        User::forceCreate(['name' => "admin of {$tenant}", 'email' => "admin@{$tenant}.example", 'password' => 'x']);
        Tenant::forget();
    }

    // A job or a command of acme acting as one of its users.
    Tenant::identify('acme');
    Auth::setUser(User::query()->firstOrFail());
    expect(Auth::user()->name)->toBe('admin of acme');
    Tenant::forget();

    Tenant::identify('globex');
    expect(Auth::user())->toBeNull();
    Tenant::forget();
});

/*
 * Configuration set for each tenant by the listeners of TenantIdentified, as
 * the README shows for the mail sender, with keys other than "mail": put back
 * when the tenant is left, without listing them in context.restored_config.
 */
describe('configuration set by the listeners of a tenant', function () {
    it('does not serve it to the next tenant', function () {
        config()->set('services.stripe.secret', 'sk_platform');
        config()->set('app.name', 'Platform');

        $settings = [
            'acme' => ['stripe' => 'sk_live_ACME', 'name' => 'Acme Inc.'],
            'globex' => [], // no settings of its own: the app's defaults
        ];

        Event::listen(TenantIdentified::class, function (TenantIdentified $event) use ($settings) {
            if (isset($settings[$event->tenant]['stripe'])) {
                config()->set('services.stripe.secret', $settings[$event->tenant]['stripe']);
            }

            if (isset($settings[$event->tenant]['name'])) {
                config()->set('app.name', $settings[$event->tenant]['name']);
            }
        });

        // A queue worker: a job of acme, then a job of globex.
        Tenant::identify('acme');
        expect(config('services.stripe.secret'))->toBe('sk_live_ACME');
        Tenant::forget();

        Tenant::identify('globex');
        $inGlobex = [config('services.stripe.secret'), config('app.name')];
        Tenant::forget();

        expect($inGlobex)->toBe(['sk_platform', 'Platform']);
    });

    it('does not serve it to the next tenant entered directly', function () {
        config()->set('services.stripe.secret', 'sk_platform');

        Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
            if ($event->tenant === 'acme') {
                config()->set('services.stripe.secret', 'sk_live_ACME');
            }
        });

        Tenant::identify('acme');
        Tenant::identify('globex');

        expect(config('services.stripe.secret'))->toBe('sk_platform');
    });

    it('does not serve it to the central context', function () {
        config()->set('services.stripe.secret', 'sk_platform');

        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config()->set('services.stripe.secret', 'sk_live_'.$event->tenant));

        Tenant::identify('acme');
        expect(config('services.stripe.secret'))->toBe('sk_live_acme');
        Tenant::forget();

        // A global job (the platform's own billing) run by the same worker.
        expect(config('services.stripe.secret'))->toBe('sk_platform');
    });

    it('removes the keys it added to the configuration of the app', function () {
        config()->set('services.stripe', ['key' => 'pk_platform']);

        Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
            if ($event->tenant === 'acme') {
                config()->set('services.stripe.account', 'acct_ACME');
                config()->set('services.acme-erp.token', 'secret');
            }
        });

        Tenant::identify('acme');
        Tenant::identify('globex');
        $inGlobex = [config('services.stripe'), config('services.acme-erp')];
        Tenant::forget();

        expect($inGlobex)->toBe([['key' => 'pk_platform'], null])
            ->and(config('services.stripe'))->toBe(['key' => 'pk_platform']);
    });

    it('puts back what the listeners of DatabaseSwitched set too', function () {
        config()->set('filesystems.disks.exports.root', '/exports');

        Event::listen(Bit16\EasyMultitenancy\Events\DatabaseSwitched::class, fn ($event) => config()->set('filesystems.disks.exports.root', "/exports/{$event->tenant}"));

        Tenant::identify('acme');
        expect(config('filesystems.disks.exports.root'))->toBe('/exports/acme');
        Tenant::forget();

        expect(config('filesystems.disks.exports.root'))->toBe('/exports');
    });

    it('puts back the value of the app when listeners of both events set the same key', function () {
        config()->set('services.stripe.secret', 'sk_platform');

        Event::listen(Bit16\EasyMultitenancy\Events\DatabaseSwitched::class, fn ($event) => config()->set('services.stripe.secret', "sk_test_{$event->tenant}"));
        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config()->set('services.stripe.secret', "sk_live_{$event->tenant}"));

        Tenant::identify('acme');
        Tenant::forget();

        expect(config('services.stripe.secret'))->toBe('sk_platform');
    });

    it('gives the translator the locale of the app back with the configuration', function () {
        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => $event->tenant === 'acme' ? app()->setLocale('it') : null);

        Tenant::identify('acme');
        expect(app()->getLocale())->toBe('it');
        Tenant::forget();

        expect(app()->getLocale())->toBe('en')
            ->and(app('translator')->getLocale())->toBe('en');
    });

    // R6-8: a provider loaded for the first time by a listener (a package
    // resolved there) merges its configuration once for the process.
    it('keeps the configuration merged by a provider first loaded by a listener', function () {
        $provider = new class ($this->app) extends Illuminate\Support\ServiceProvider {
            public function register(): void
            {
                config()->set('lazy-package', array_merge(['driver' => 'default'], config('lazy-package', [])));
            }
        };

        Event::listen(TenantIdentified::class, fn () => $this->app->register($provider));

        Tenant::identify('acme');
        Tenant::forget();

        expect(config('lazy-package.driver'))->toBe('default');
    });

    // R6-4, R6-7: the tenant left for a while comes back as it was.
    it('gives it back to a tenant resumed', function () {
        config()->set('services.stripe.secret', 'sk_platform');

        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config()->set('services.stripe.secret', 'sk_live_'.$event->tenant));

        Tenant::identify('acme');
        Tenant::forget(keepOpenTransaction: true);
        expect(config('services.stripe.secret'))->toBe('sk_platform');

        Tenant::resume('acme');
        expect(config('services.stripe.secret'))->toBe('sk_live_acme');

        Tenant::forget();
        expect(config('services.stripe.secret'))->toBe('sk_platform');
    });
});

// An app upgrading with the configuration file of 1.x published: the mail
// configuration is still put back.
it('puts the mail configuration back when the published configuration has no context section', function () {
    config()->set('easy-multitenancy.context', null);
    config()->set('mail.from.address', 'central@example.com');

    Tenant::identify('acme');
    config()->set('mail.from.address', 'status@acme.example');
    Tenant::forget();

    expect(config('mail.from.address'))->toBe('central@example.com');
});

it('resumes a tenant with the configuration of this request only', function () {
    // First request of acme: sets a sender.
    Tenant::identify('acme');
    config()->set('mail.from.address', 'first-request@acme.example');
    Tenant::forget();

    // Second request of acme, with the default sender, leaving for a global
    // sync job and coming back.
    Tenant::identify('acme');
    $default = config('mail.from.address');
    Tenant::forget(keepOpenTransaction: true);
    Tenant::resume('acme');
    $resumed = config('mail.from.address');
    Tenant::forget();

    expect($resumed)->toBe($default);
});

it('resumes a tenant left long ago, or never, as it identifies it', function () {
    $identified = [];
    Event::listen(TenantIdentified::class, function (TenantIdentified $event) use (&$identified) {
        $identified[] = $event->tenant;
    });

    // Never entered by this process.
    touch(Tenant::getDatabasePath('initech'));
    Tenant::resume('initech');
    Tenant::forget();

    Tenant::identify('globex');
    Tenant::forget();
    Tenant::resume('globex');
    Tenant::forget();

    expect($identified)->toBe(['initech', 'globex']);
});

it('keeps the configuration of a few tenants left for a while only', function () {
    foreach (range(1, 9) as $i) {
        $this->createTenant("tenant{$i}");
    }

    $identified = [];
    Event::listen(TenantIdentified::class, function (TenantIdentified $event) use (&$identified) {
        $identified[] = $event->tenant;
    });

    foreach (range(1, 9) as $i) {
        Tenant::identify("tenant{$i}");
    }
    Tenant::forget();
    $identified = [];

    // The most recent ones come back as they were, the oldest is entered again.
    Tenant::resume('tenant9');
    Tenant::resume('tenant2');
    Tenant::resume('tenant1');
    Tenant::forget();

    expect($identified)->toBe(['tenant1']);
});

describe('mail manager of the tenants', function () {
    it('still sends mail in a tenant when the app set Mail::alwaysReturnPath() while booting', function () {
        config()->set('mail.default', 'array');
        Mail::alwaysReturnPath('bounces@example.com');

        Tenant::identify('acme');
        Mail::raw('tenant', fn ($m) => $m->to('customer@example.com')->subject('x'));
        Tenant::forget();

        expect(true)->toBeTrue();
    });

    it('keeps the four global addresses of the app in tenants and outside them', function () {
        config()->set('mail.default', 'array');
        Mail::alwaysFrom('noreply@example.com', 'App');
        Mail::alwaysTo('staging-inbox@example.com');
        Mail::alwaysReplyTo('support@example.com');
        Mail::alwaysReturnPath('bounces@example.com');

        $seen = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$seen) {
            $seen[] = implode(' ', [
                $event->message->getFrom()[0]->getAddress(),
                $event->message->getTo()[0]->getAddress(),
                $event->message->getReplyTo()[0]->getAddress(),
                $event->message->getReturnPath()?->getAddress(),
            ]);
        });

        $send = fn () => Mail::raw('x', fn ($m) => $m->to('real-customer@example.com')->subject('x'));

        $send();
        Tenant::identify('acme');
        $send();
        Tenant::forget();
        Tenant::identify('globex');
        $send();
        Tenant::forget();
        $send();

        expect($seen)->toBe(array_fill(0, 4, 'noreply@example.com staging-inbox@example.com support@example.com bounces@example.com'));
    });

    it('sends with the sender a tenant configures once the app sent mail outside tenants', function () {
        config()->set('mail.default', 'array');
        config()->set('mail.from', ['address' => 'central@example.com', 'name' => 'App']);

        Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
            config()->set('mail.from.address', "status@{$event->tenant}.example");
        });

        $seen = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$seen) {
            $seen[] = $event->message->getFrom()[0]->getAddress();
        });

        $send = fn () => Mail::raw('x', fn ($m) => $m->to('customer@example.com')->subject('x'));

        $send();
        Tenant::identify('acme');
        $send();
        Tenant::forget();
        $send();

        expect($seen)->toBe(['central@example.com', 'status@acme.example', 'central@example.com']);
    });

    it('keeps the global addresses of the app with the mail configuration of Laravel 6 (mail.driver)', function () {
        config()->set('mail.driver', 'array');
        config()->set('mail.from', ['address' => 'central@example.com', 'name' => 'App']);
        Mail::alwaysTo('staging-inbox@example.com');

        $seen = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$seen) {
            $seen[] = $event->message->getTo()[0]->getAddress();
        });

        $send = fn () => Mail::raw('x', fn ($m) => $m->to('real-customer@example.com')->subject('x'));

        $send();
        Tenant::identify('acme');
        $send();
        Tenant::forget();

        expect($seen)->toBe(['staging-inbox@example.com', 'staging-inbox@example.com']);
    });

    it('does not keep for the next contexts the global addresses set in a tenant', function () {
        config()->set('mail.default', 'array');
        config()->set('mail.from', ['address' => 'central@example.com', 'name' => 'App']);

        $seen = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$seen) {
            $seen[] = $event->message->getFrom()[0]->getAddress();
        });

        Tenant::identify('acme');
        Mail::alwaysFrom('status@acme.example');
        Tenant::identify('globex');
        Mail::raw('x', fn ($m) => $m->to('customer@example.com')->subject('x'));
        Tenant::forget();
        Mail::raw('x', fn ($m) => $m->to('customer@example.com')->subject('x'));

        expect($seen)->toBe(['central@example.com', 'central@example.com']);
    });

    // R7-20: a transport a tenant registered for itself (its own API key in
    // the closure) is not given to the mail managers of the other tenants.
    it('does not give the mail transport a tenant registered for itself to the other tenants', function () {
        config()->set('mail.mailers.tenant-relay', ['transport' => 'tenant-relay']);

        Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
            if ($event->tenant === 'acme') {
                Mail::extend('tenant-relay', fn () => new ArrayTransport());
            }
        });

        Tenant::identify('acme');
        expect(Mail::mailer('tenant-relay')->getSymfonyTransport())->toBeInstanceOf(ArrayTransport::class);
        Tenant::forget();

        Tenant::identify('globex');
        expect(fn () => Mail::mailer('tenant-relay'))->toThrow(InvalidArgumentException::class);
        Tenant::forget();

        expect(fn () => Mail::mailer('tenant-relay'))->toThrow(InvalidArgumentException::class);
    });

    // A sync job of another tenant dispatched from a request, then back.
    it('gives a tenant resumed after another tenant the mail configuration it had', function () {
        config()->set('mail.from.address', 'central@example.com');

        Tenant::identify('acme');
        config()->set('mail.from.address', 'request@acme.example');

        Tenant::identify('globex');
        $inGlobex = config('mail.from.address');
        Tenant::resume('acme');
        $resumed = config('mail.from.address');
        Tenant::forget();

        expect([$inGlobex, $resumed])->toBe(['central@example.com', 'request@acme.example']);
    });

    it('keeps the mail fake of a test when a tenant is resumed', function () {
        Tenant::identify('acme');
        Mail::mailer();
        Tenant::forget(keepOpenTransaction: true);

        Mail::fake();
        Tenant::resume('acme');
        $manager = app('mail.manager');
        Tenant::forget();

        expect($manager)->toBeInstanceOf(Illuminate\Support\Testing\Fakes\MailFake::class);
    });

    it('extends the mail manager once, however many tenants a worker serves', function () {
        $extenders = fn () => count((fn () => $this->extenders['mail.manager'] ?? [])->call(app()));

        Tenant::identify('acme');
        Mail::mailer();
        Tenant::forget();
        $once = $extenders();

        foreach (['globex', 'acme', 'globex'] as $tenant) {
            Tenant::identify($tenant);
            Mail::mailer();
            Tenant::forget();
        }

        expect($extenders())->toBe($once);
    });

    // Neon V7, R7-22: a tenant resumed gets back the mail manager it had,
    // with what its listeners set on the mailers and the configuration the
    // mailers were built with.
    it('gives a tenant resumed the mailers it had', function () {
        config()->set('mail.default', 'array');
        config()->set('mail.from', ['address' => 'central@example.com', 'name' => 'Central']);
        config()->set('mail.reply_to', ['address' => 'central@example.com', 'name' => 'Central']);

        // The sender in the configuration, the reply-to on the mailer.
        Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
            config()->set('mail.from.address', "status@{$event->tenant}.example");
            Mail::alwaysReplyTo("support@{$event->tenant}.example");
        });

        $seen = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$seen) {
            $seen[] = $event->message->getFrom()[0]->getAddress().' '.$event->message->getReplyTo()[0]->getAddress();
        });

        $send = fn () => Mail::raw('x', fn ($m) => $m->to('customer@example.com')->subject('x'));

        Tenant::identify('acme');
        $send();
        Tenant::forget(keepOpenTransaction: true);
        $send();
        Tenant::resume('acme');
        $send();
        Tenant::forget();
        $send();

        expect($seen)->toBe([
            'status@acme.example support@acme.example',
            'central@example.com central@example.com',
            'status@acme.example support@acme.example',
            'central@example.com central@example.com',
        ]);
    });
});
