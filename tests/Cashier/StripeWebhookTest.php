<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookReceived;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/*
 * Stripe calls the webhook of Cashier at /stripe/webhook, the URL the app
 * registered before installing the package (cashier:webhook), and allows 16
 * webhook endpoints per account: an endpoint per tenant does not scale. The
 * webhook stays at /stripe/webhook and handles each event in the tenant of
 * its Stripe customer; the endpoint of each tenant (/acme/stripe/webhook)
 * stays for apps with a Stripe account per tenant.
 */

beforeEach(function () {
    // The app's own users, outside tenants.
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('email');
        $table->string('stripe_id')->nullable();
    });

    $this->tenantWithCustomer('acme', 'cus_acme');
    $this->tenantWithCustomer('globex', 'cus_globex');

    $this->seen = [];
    Event::listen(WebhookReceived::class, function (WebhookReceived $event) {
        $customer = $event->payload['data']['object']['customer'] ?? $event->payload['data']['object']['id'] ?? null;
        $this->seen[] = (Tenant::current() ?? 'central').' '.(Cashier::findBillable($customer)?->email ?? 'nobody');
    });
});

function stripeEvent(string $type, array $object): array
{
    return ['id' => 'evt_1', 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]];
}

// R7-12.
it('handles at /stripe/webhook the events of a customer in the tenant of the customer', function () {
    $this->postJson('/stripe/webhook', stripeEvent('customer.subscription.paused', ['object' => 'subscription', 'id' => 'sub_1', 'customer' => 'cus_globex']))->assertOk();
    $this->postJson('/stripe/webhook', stripeEvent('customer.created', ['object' => 'customer', 'id' => 'cus_acme']))->assertOk();

    expect($this->seen)->toBe(['globex billing@globex.example', 'acme billing@acme.example'])
        ->and(Tenant::current())->toBeNull();
});

it('handles in the tenant named by the metadata of the object', function () {
    $this->postJson('/stripe/webhook', stripeEvent('checkout.session.completed', [
        'object' => 'checkout.session', 'customer' => null, 'metadata' => [TenantParameter::name() => 'globex'],
    ]))->assertOk();

    expect($this->seen)->toBe(['globex nobody']);
});

// As the app without tenants: the events of the account (products, prices)
// and those of customers of no tenant.
it('handles outside tenants the events of no tenant', function () {
    $this->postJson('/stripe/webhook', stripeEvent('product.updated', ['object' => 'product', 'id' => 'prod_1']))->assertOk();
    $this->postJson('/stripe/webhook', stripeEvent('customer.created', ['object' => 'customer', 'id' => 'cus_unknown']))->assertOk();
    $this->postJson('/stripe/webhook', stripeEvent('invoice.paid', ['object' => 'invoice', 'customer' => 'cus_unknown', 'metadata' => [TenantParameter::name() => 'ghost']]))->assertOk();

    expect($this->seen)->toBe(['central nobody', 'central nobody', 'central nobody']);
});

it('keeps the webhook of each tenant for apps with a Stripe account per tenant', function () {
    $this->postJson('/acme/stripe/webhook', stripeEvent('customer.created', ['object' => 'customer', 'id' => 'cus_acme']))->assertOk();

    expect($this->seen)->toBe(['acme billing@acme.example']);
});

it('finds the tenant of a customer again once it moved', function () {
    $this->postJson('/stripe/webhook', stripeEvent('customer.created', ['object' => 'customer', 'id' => 'cus_acme']))->assertOk();

    Tenant::identify('acme');
    Cashier::findBillable('cus_acme')->update(['stripe_id' => null]);
    Tenant::identify('globex');
    Cashier::findBillable('cus_globex')->update(['stripe_id' => 'cus_acme']);
    Tenant::forget();

    $this->postJson('/stripe/webhook', stripeEvent('customer.created', ['object' => 'customer', 'id' => 'cus_acme']))->assertOk();

    expect($this->seen)->toBe(['acme billing@acme.example', 'globex billing@globex.example']);
});

// With the signing secret of the endpoint, the signature is checked before
// any tenant is looked at.
it('checks the signature of Stripe before looking for the tenant', function () {
    config()->set('cashier.webhook.secret', 'whsec_test');
    $payload = json_encode(stripeEvent('customer.created', ['object' => 'customer', 'id' => 'cus_acme']));
    $time = time();
    $signature = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, 'whsec_test');

    $this->call('POST', '/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1=forged'], $payload)->assertForbidden();
    $this->call('POST', '/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature], $payload)->assertOk();

    expect($this->seen)->toBe(['acme billing@acme.example']);
});

// R7-12b: the URL cashier:webhook registers at Stripe.
it('registers the central webhook at Stripe with cashier:webhook', function () {
    expect(route('cashier.webhook'))->toBe('http://localhost/stripe/webhook');

    Tenant::identify('acme');
    expect(route('cashier.webhook'))->toBe('http://localhost/stripe/webhook');
    Tenant::forget();

    $client = new class () implements ClientInterface {
        public array $sent = [];

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->sent[] = $params;

            return [json_encode(['id' => 'we_1', 'object' => 'webhook_endpoint', 'url' => $params['url'] ?? null, 'secret' => 'whsec_1']), 200, []];
        }
    };
    ApiRequestor::setHttpClient($client);

    try {
        $this->artisan('cashier:webhook')->assertExitCode(0);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    expect($client->sent[0]['url'] ?? null)->toBe('http://localhost/stripe/webhook');
});

it('keeps both webhooks once routes are cached', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $this->postJson('/stripe/webhook', stripeEvent('customer.created', ['object' => 'customer', 'id' => 'cus_globex']))->assertOk();
    $this->postJson('/acme/stripe/webhook', stripeEvent('customer.created', ['object' => 'customer', 'id' => 'cus_acme']))->assertOk();

    expect($this->seen)->toBe(['globex billing@globex.example', 'acme billing@acme.example'])
        ->and(route('cashier.webhook'))->toBe('http://localhost/stripe/webhook');
});
