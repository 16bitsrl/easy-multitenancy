<?php

use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookReceived;
use Stripe\StripeClient;

/*
 * The central webhook (/stripe/webhook) finds the tenant of each event, then
 * the tenant is entered as for any request: the listeners of TenantIdentified
 * give it its own Stripe key (an app with a Stripe account per tenant, or
 * connected accounts), the package puts the app's key back when the tenant is
 * left. The event must be handled with the key of its tenant, by Cashier and
 * by the Stripe client the app builds itself, in the request, after the
 * response and in a queue worker handling the events of many tenants.
 */

beforeEach(function () {
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('email');
        $table->string('stripe_id')->nullable();
    });

    Schema::connection('testing')->create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    config()->set('queue.default', 'sync');
    config()->set('queue.connections.database.connection', null);
    config()->set('queue.failed.driver', 'null');

    $this->tenantWithCustomer('acme', 'cus_acme');
    $this->tenantWithCustomer('globex', 'cus_globex');

    Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config(['cashier.secret' => 'sk_'.$event->tenant]));

    // The app's own client, built with the key of the tenant (an
    // AppServiceProvider binding).
    app()->singleton(StripeClient::class, fn () => new StripeClient((string) config('cashier.secret')));

    StripeKeysSeen::$seen = [];
});

function stripeEventOf(string $customer): array
{
    return ['id' => 'evt_1', 'object' => 'event', 'type' => 'customer.created', 'data' => ['object' => ['object' => 'customer', 'id' => $customer]]];
}

it('handles an event of the central webhook with the key of its tenant, in the request and after the response', function () {
    Event::listen(WebhookReceived::class, function () {
        StripeKeysSeen::record('request');
        defer(fn () => StripeKeysSeen::record('deferred'));
    });

    $this->postJson('/stripe/webhook', stripeEventOf('cus_globex'))->assertOk();

    expect(StripeKeysSeen::$seen)->toBe([
        'request globex sk_globex sk_globex',
        'deferred globex sk_globex sk_globex',
    ])->and(config('cashier.secret'))->toBe('sk_test_fake')
        ->and(Tenant::current())->toBeNull();
});

it('handles the events of many tenants queued by the central webhook with the key of each', function () {
    config()->set('queue.default', 'database');
    Event::listen(WebhookReceived::class, HandleStripeEventLater::class);

    $this->postJson('/stripe/webhook', stripeEventOf('cus_globex'))->assertOk();
    $this->postJson('/stripe/webhook', stripeEventOf('cus_acme'))->assertOk();
    $this->postJson('/stripe/webhook', ['id' => 'evt_2', 'object' => 'event', 'type' => 'product.updated', 'data' => ['object' => ['object' => 'product', 'id' => 'prod_1']]])->assertOk();

    // Not built in the requests: the worker builds it.
    app()->forgetInstance(StripeClient::class);

    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

    expect(StripeKeysSeen::$seen)->toBe([
        'queued globex sk_globex sk_globex',
        'queued acme sk_acme sk_acme',
        'queued central sk_test_fake sk_test_fake',
    ])->and(config('cashier.secret'))->toBe('sk_test_fake');
});

// The scheduler gives each tenant its own instances of the app's singletons
// (as tenant:run does): the client built with the key of a tenant is not
// served to the next one, nor to the central context.
it('runs scheduled callbacks with the Stripe key of each tenant', function () {
    config()->set('cache.default', 'array');
    // schedule:run is prepared when it starts, as outside tests.
    app(Illuminate\Contracts\Console\Kernel::class)->rerouteSymfonyCommandEvents();
    $schedule = app(Illuminate\Console\Scheduling\Schedule::class);
    $schedule->call(fn () => StripeKeysSeen::record('scheduled'))->everyMinute();
    $schedule->call(fn () => StripeKeysSeen::record('scheduled'))->everyMinute()->inCentral();

    $this->artisan('schedule:run')->assertExitCode(0);

    expect(StripeKeysSeen::$seen)->toBe([
        'scheduled acme sk_acme sk_acme',
        'scheduled globex sk_globex sk_globex',
        'scheduled central sk_test_fake sk_test_fake',
    ])->and(config('cashier.secret'))->toBe('sk_test_fake');
});

// cashier:webhook creates the endpoint of the account at Stripe, which now
// is the central /stripe/webhook: run in every tenant, it would create one
// endpoint per tenant, all with the same URL.
it('keeps cashier:webhook central when the app schedules it', function () {
    app(Illuminate\Contracts\Console\Kernel::class)->rerouteSymfonyCommandEvents();
    $event = app(Illuminate\Console\Scheduling\Schedule::class)->command('cashier:webhook --disabled')->daily();

    $this->artisan('schedule:list')->assertExitCode(0);

    expect($event->command)->toBe(Illuminate\Console\Application::formatCommandString('cashier:webhook --disabled'));
});

class StripeKeysSeen
{
    /** @var array<int, string> */
    public static array $seen = [];

    public static function record(string $where): void
    {
        static::$seen[] = $where.' '.(Tenant::current() ?? 'central').' '.Cashier::stripe()->getApiKey().' '.app(StripeClient::class)->getApiKey();
    }
}

class HandleStripeEventLater implements ShouldQueue
{
    public function handle(WebhookReceived $event): void
    {
        StripeKeysSeen::record('queued');
    }
}
