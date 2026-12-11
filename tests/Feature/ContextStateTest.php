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
