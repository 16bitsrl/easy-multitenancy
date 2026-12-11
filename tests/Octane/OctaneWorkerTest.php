<?php

use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Testing\Fakes\FakeWorker;

/*
 * Requests served one after the other by the worker of Laravel Octane
 * (Laravel\Octane\Worker): each request gets a clone of the application
 * booted once, while the services resolved at boot (the tenant manager) are
 * shared by the clones.
 */

/**
 * @param  array<int, string>  $uris
 * @return array{responses: array<int, string>, errors: array<int, string>}
 */
function serveWithOctane(Application $app, array $uris): array
{
    $factory = new class ($app) extends ApplicationFactory {
        public function __construct(protected Application $booted)
        {
        }

        public function createApplication(array $initialInstances = []): Application
        {
            foreach ($initialInstances as $key => $value) {
                $this->booted->instance($key, $value);
            }

            return $this->booted;
        }
    };

    config()->set('app.debug', true);

    $client = new FakeClient(array_map(fn (string $uri) => Request::create($uri), $uris));
    $worker = new FakeWorker($factory, $client);
    $worker->boot();
    $worker->run();

    return [
        'responses' => array_map(fn ($response) => $response->getStatusCode().' '.substr((string) $response->getContent(), 0, 60), $client->responses),
        'errors' => array_map(fn (string $error) => (string) strtok($error, "\n"), $client->errors),
    ];
}

beforeEach(function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
});

// R7-3: a third-party mail driver registered in the boot() of a provider.
it('sends the mail of every request with the transport the app registered with Mail::extend()', function () {
    Mail::extend('brevo', fn () => new ArrayTransport());
    config()->set('mail.mailers.brevo', ['transport' => 'brevo']);
    config()->set('mail.default', 'brevo');
    app('mail.manager');

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/send', function () {
        Mail::raw('tenant', fn ($m) => $m->to('customer@example.com')->subject('x'));

        return 'sent in '.Tenant::current();
    });
    app('router')->middleware('web')->get('central-send', function () {
        Mail::raw('central', fn ($m) => $m->to('customer@example.com')->subject('x'));

        return 'sent in central';
    });

    $served = serveWithOctane($this->app, ['/acme/send', '/globex/send', '/central-send', '/acme/send']);

    expect($served)->toBe([
        'responses' => ['200 sent in acme', '200 sent in globex', '200 sent in central', '200 sent in acme'],
        'errors' => [],
    ]);
});

// Octane gives each request a copy of the configuration.
it('does not serve the configuration of a tenant to the next request', function () {
    config()->set('services.stripe.secret', 'sk_platform');

    Event::listen(TenantIdentified::class, function (TenantIdentified $event) {
        if ($event->tenant === 'acme') {
            config()->set('services.stripe.secret', 'sk_live_ACME');
        }
    });

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/key', fn () => Tenant::current().' '.config('services.stripe.secret'));
    app('router')->middleware('web')->get('central-key', fn () => 'central '.config('services.stripe.secret'));

    $served = serveWithOctane($this->app, ['/acme/key', '/globex/key', '/central-key']);

    expect($served)->toBe([
        'responses' => ['200 acme sk_live_ACME', '200 globex sk_platform', '200 central sk_platform'],
        'errors' => [],
    ]);
});
