<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

/*
 * Livewire pages on central routes (Tenant::centralRoutes()) post their
 * updates to a central endpoint: the update endpoint of Livewire is a tenant
 * route, whose URL needs a tenant (500 on the page).
 */

beforeEach(function () {
    $this->createTenant('acme');
});

function updateUriIn(string $html): string
{
    preg_match('/data-update-uri="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1]);
}

function snapshotIn(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    return html_entity_decode($matches[1]);
}

function saveIn($test, string $html, ?string $endpoint = null)
{
    return $test->withHeaders(['X-Livewire' => '1'])->postJson($endpoint ?? updateUriIn($html), [
        'components' => [['snapshot' => snapshotIn($html), 'updates' => [], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]]]],
    ]);
}

it('updates a livewire page on a central route through a central endpoint', function () {
    $html = $this->get('/central-save')->assertOk()->getContent();

    expect(parse_url(updateUriIn($html), PHP_URL_PATH))->toStartWith('/livewire-')->toEndWith('/update');

    $response = saveIn($this, $html)->assertOk();

    expect(json_decode($response->json('components.0.snapshot'), true)['data']['savedIn'])->toBe('')
        ->and(json_decode($response->json('components.0.snapshot'), true)['memo']['update'])->toBe(parse_url(updateUriIn($html), PHP_URL_PATH))
        ->and(Tenant::current())->toBeNull();
});

it('keeps the tenant endpoint for the pages of tenants', function () {
    $html = $this->get('/acme/save')->assertOk()->getContent();

    expect(parse_url(updateUriIn($html), PHP_URL_PATH))->toStartWith('/acme/livewire-');

    $response = saveIn($this, $html)->assertOk();

    expect(json_decode($response->json('components.0.snapshot'), true)['data']['savedIn'])->toBe('acme');
});

it('refuses the page of a tenant posted to the central endpoint', function () {
    $central = $this->get('/central-save')->assertOk()->getContent();
    $tenant = $this->get('/acme/save')->assertOk()->getContent();

    saveIn($this, $tenant, updateUriIn($central))->assertNotFound();

    // Signed for the central endpoint (as an older Livewire, or a stolen key,
    // would let through), it would run outside the tenant: refused too.
    $snapshot = json_decode(snapshotIn($tenant), true);
    unset($snapshot['checksum']);
    $snapshot['memo']['update'] = parse_url(updateUriIn($central), PHP_URL_PATH);
    $snapshot['checksum'] = Checksum::generate($snapshot);

    $this->withHeaders(['X-Livewire' => '1'])->postJson(updateUriIn($central), [
        'components' => [['snapshot' => json_encode($snapshot), 'updates' => [], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]]]],
    ])->assertNotFound();
});

// Livewire adds its script, with the update URL, to the first page of a process only.
it('updates central pages with the routes cached', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $html = $this->get('/central-save')->assertOk()->getContent();

    expect(parse_url(updateUriIn($html), PHP_URL_PATH))->toStartWith('/livewire-');
    saveIn($this, $html)->assertOk();
});

it('updates the pages of tenants with the routes cached', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $html = $this->get('/acme/save')->assertOk()->getContent();

    expect(parse_url(updateUriIn($html), PHP_URL_PATH))->toStartWith('/acme/livewire-');
    saveIn($this, $html)->assertOk();
});

// With routes cached, Livewire registers its update route while booting,
// before the cached routes replace it, and keeps that route object (without
// the tenant segment) to build the update URL.
it('updates the pages of tenants with the route Livewire kept while booting with the routes cached', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());
    app(HandleRequests::class)->setUpdateRoute(
        fn ($handle, $path) => (new Route(['POST'], $path, $handle))->name('default-livewire.update')
    );

    $html = $this->get('/acme/save')->assertOk()->getContent();

    expect(parse_url(updateUriIn($html), PHP_URL_PATH))->toStartWith('/acme/livewire-');
    saveIn($this, $html)->assertOk();
});

it('updates central pages with the route Livewire kept while booting with the routes cached', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());
    app(HandleRequests::class)->setUpdateRoute(
        fn ($handle, $path) => (new Route(['POST'], $path, $handle))->name('default-livewire.update')
    );

    $html = $this->get('/central-save')->assertOk()->getContent();

    expect(parse_url(updateUriIn($html), PHP_URL_PATH))->toStartWith('/livewire-');
    saveIn($this, $html)->assertOk();
});

it('refuses on the central endpoint the page of a tenant served on a domain', function () {
    app('router')->domain('app.example.test')->middleware(['web', 'tenant'])
        ->get('{tenant}/domain-save', Bit16\EasyMultitenancy\Tests\Fixtures\SaveInTenant::class);
    app('router')->getRoutes()->refreshNameLookups();

    $central = $this->get('http://app.example.test/central-save')->assertOk()->getContent();
    $tenant = $this->get('http://app.example.test/acme/domain-save')->assertOk()->getContent();

    // Signed for the central endpoint: the check of the package is the
    // second line, for a Livewire not signing the update URI.
    $snapshot = json_decode(snapshotIn($tenant), true);
    unset($snapshot['checksum']);
    $snapshot['memo']['update'] = parse_url(updateUriIn($central), PHP_URL_PATH);
    $snapshot['checksum'] = Checksum::generate($snapshot);

    $this->withHeaders(['X-Livewire' => '1'])->postJson('http://app.example.test'.parse_url(updateUriIn($central), PHP_URL_PATH), [
        'components' => [['snapshot' => json_encode($snapshot), 'updates' => [], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]]]],
    ])->assertNotFound();
});

// The mail manager is built again in each context (tenant, then central page
// such as Pulse's dashboard): a central page still sends with what the app
// set up while booting.
it('sends the mail of a central page with the transports and addresses the app set up, after a tenant page', function () {
    Mail::extend('relay', fn () => new ArrayTransport());
    config()->set('mail.mailers.relay', ['transport' => 'relay']);
    config()->set('mail.default', 'relay');
    Mail::alwaysTo('staging-inbox@example.com');

    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent) {
        $sent[] = $event->message->getTo()[0]->getAddress().' '.$event->message->getTextBody();
    });

    // Livewire adds the update URL to the first page of the process only.
    $central = $this->get('/central-mail-page')->assertOk()->getContent();
    $tenant = $this->get('/acme/mail-page')->assertOk()->getContent();

    saveIn($this, $tenant, '/acme'.parse_url(updateUriIn($central), PHP_URL_PATH))->assertOk();
    saveIn($this, $central)->assertOk();

    expect($sent)->toBe(['staging-inbox@example.com From acme', 'staging-inbox@example.com From central'])
        ->and(Mail::mailer('relay')->getSymfonyTransport())->toBeInstanceOf(ArrayTransport::class);
});

// Neon V1: in an app served from a folder the path of the page is the one
// below the folder, as the routes have it.
it('recognizes the pages of tenants on a domain in an app served from a folder', function () {
    app('router')->domain('app.example.test')->middleware(['web', 'tenant'])
        ->get('{tenant}/domain-save', Bit16\EasyMultitenancy\Tests\Fixtures\SaveInTenant::class);
    app('router')->getRoutes()->refreshNameLookups();

    $request = Illuminate\Http\Request::create('http://app.example.test/myapp/livewire/update', 'POST', [
        'components' => [['snapshot' => json_encode(['memo' => ['path' => 'ghost/domain-save', 'method' => 'GET']])]],
    ], server: ['SCRIPT_FILENAME' => '/var/www/myapp/index.php', 'SCRIPT_NAME' => '/myapp/index.php']);

    $refuse = fn () => (fn () => $this->refusePagesOfTenants($request))->call(new Bit16\EasyMultitenancy\Http\Controllers\CentralLivewireUpdateController());

    expect($refuse)->toThrow(Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
});
