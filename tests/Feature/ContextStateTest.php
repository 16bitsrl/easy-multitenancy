<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\SendTenantMail;
use Bit16\EasyMultitenancy\Tests\Fixtures\TenantMailNotification;
use Illuminate\Database\Schema\Blueprint;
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

it('does not carry the configuration a tenant changed over to the next context', function () {
    config()->set('services.example.key', 'central');

    Tenant::identify('acme');
    expect(config('services.example.key'))->toBe('central');
    config()->set('services.example.key', 'acme');
    config()->set('services.added_by_acme', true);

    Tenant::identify('globex');
    expect(config('services.example.key'))->toBe('central')
        ->and(config('services.added_by_acme'))->toBeNull()
        ->and(config('session.cookie'))->toEndWith('_globex')
        ->and(config('database.connections.tenant.database'))->toEndWith('globex.sqlite');

    Tenant::forget();
    expect(config('services.example.key'))->toBe('central')
        ->and(config('services.added_by_acme'))->toBeNull()
        ->and(config('session.cookie'))->not->toContain('globex');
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

        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0]);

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
