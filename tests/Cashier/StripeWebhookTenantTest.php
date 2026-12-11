<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Tests\Fixtures\BillableUser;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookReceived;

/*
 * How the central webhook of Cashier (/stripe/webhook) finds the tenant of an
 * event. Round 10, from the final review (S-1, S-2) and its mutations of the
 * webhook: the signature checked before any tenant database is read, the
 * customer as a fact and the metadata as a hint, the cache of the tenant of
 * each customer, the tenants not migrated, the connections closed.
 */

beforeEach(function () {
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
        $customer = is_array($customer) ? $customer['id'] : $customer;
        $this->seen[] = (Tenant::current() ?? 'central').' '.(Cashier::findBillable($customer)?->email ?? 'nobody');
    });

    // The tenant databases the webhook opens to look for the tenant (not the
    // tenant connection of the tenant identified), and their connections.
    $this->opened = [];
    Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event) {
        if ($event->connectionName !== 'tenant' && str_contains((string) $event->connection->getDatabaseName(), $this->tenantPath)) {
            $this->opened[] = $event->connection;
        }
    });
});

function stripeTenantEvent(string $type, array $object): array
{
    return ['id' => 'evt_1', 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]];
}

function signedStripeRequest(array $event, string $secret): array
{
    $payload = json_encode($event);
    $time = time();

    return [$payload, ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, $secret)]];
}

// S-1: the documented metadata ('tenant' => Tenant::current()) is written once.
// The tenant is renamed and its old name taken by a new tenant: the events
// of the customer, still named "acme" in Stripe, belong to acme-inc.
it('handles the events of a customer in its tenant once the tenant was renamed and its name taken again', function () {
    Tenant::rename('acme', 'acme-inc');
    $this->tenantWithCustomer('acme', 'cus_new');

    $this->postJson('/stripe/webhook', stripeTenantEvent('invoice.payment_succeeded', [
        'object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_acme', 'metadata' => [TenantParameter::name() => 'acme'],
    ]))->assertOk();

    expect($this->seen)->toBe(['acme-inc billing@acme.example']);
});

// S-1b: the metadata and the customer disagree (metadata copied from another
// object, or given by a visitor to a checkout): the customer is a fact.
it('handles an event in the tenant having its customer when the metadata names another tenant', function () {
    $this->postJson('/stripe/webhook', stripeTenantEvent('invoice.payment_succeeded', [
        'object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_acme', 'metadata' => [TenantParameter::name() => 'globex'],
    ]))->assertOk();

    expect($this->seen)->toBe(['acme billing@acme.example']);
});

// When the metadata is right, only the tenant it names is opened.
it('opens only the tenant named by the metadata when it has the customer', function () {
    $this->postJson('/stripe/webhook', stripeTenantEvent('invoice.paid', [
        'object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_globex', 'metadata' => [TenantParameter::name() => 'globex'],
    ]))->assertOk();

    expect($this->seen)->toBe(['globex billing@globex.example'])
        ->and($this->opened)->toHaveCount(1);
});

it('handles in the tenant named by the metadata an event of a customer of no tenant yet', function () {
    $this->postJson('/stripe/webhook', stripeTenantEvent('checkout.session.completed', [
        'object' => 'checkout.session', 'customer' => 'cus_brand_new', 'metadata' => [TenantParameter::name() => 'globex'],
    ]))->assertOk();

    expect($this->seen)->toBe(['globex nobody']);
});

it('reads the customer of an event expanded as an object', function () {
    $this->postJson('/stripe/webhook', stripeTenantEvent('invoice.paid', [
        'object' => 'invoice', 'id' => 'in_1', 'customer' => ['object' => 'customer', 'id' => 'cus_globex'],
    ]))->assertOk();

    expect($this->seen)->toBe(['globex billing@globex.example']);
});

it('checks the signature before any tenant database is read', function () {
    config()->set('cashier.webhook.secret', 'whsec_test');

    $this->postJson('/stripe/webhook', stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_globex']), ['Stripe-Signature' => 't='.time().',v1=forged'])
        ->assertForbidden();

    expect($this->seen)->toBe([])->and($this->opened)->toBe([]);
});

// The tenant found is remembered: the next event of the customer opens its
// tenant only, while it still has the customer.
it('opens only the tenant remembered for a customer at its next event', function () {
    $event = stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_globex']);

    $this->postJson('/stripe/webhook', $event)->assertOk();
    $first = count($this->opened);

    $this->postJson('/stripe/webhook', $event)->assertOk();

    expect($first)->toBe(2)
        ->and(count($this->opened) - $first)->toBe(1)
        ->and($this->seen)->toBe(['globex billing@globex.example', 'globex billing@globex.example']);
});

it('forgets the tenant remembered for a customer once no tenant has it', function () {
    $event = stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_globex']);
    $this->postJson('/stripe/webhook', $event)->assertOk();

    Tenant::identify('globex');
    Cashier::findBillable('cus_globex')->update(['stripe_id' => null]);
    Tenant::forget();

    $this->postJson('/stripe/webhook', $event)->assertOk();

    expect(Cache::get('easy-multitenancy:stripe-customer:cus_globex'))->not->toBe('globex')
        ->and($this->seen)->toBe(['globex billing@globex.example', 'central nobody']);
});

it('looks for a customer again once the tenant remembered for it is gone', function () {
    $event = stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_globex']);
    $this->postJson('/stripe/webhook', $event)->assertOk();

    Tenant::delete('globex');
    $this->tenantWithCustomer('initech', 'cus_globex');

    $this->postJson('/stripe/webhook', $event)->assertOk();

    expect($this->seen)->toBe(['globex billing@globex.example', 'initech billing@initech.example']);
});

it('skips the tenants not migrated yet', function () {
    $this->createTenant('aaa-new');

    $this->postJson('/stripe/webhook', stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_globex']))->assertOk();

    expect($this->seen)->toBe(['globex billing@globex.example']);
});

it('closes the connections it opens to the tenant databases', function () {
    $this->postJson('/stripe/webhook', stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_globex']))->assertOk();

    expect($this->opened)->not->toBe([]);

    foreach ($this->opened as $connection) {
        expect($connection->getRawPdo())->toBeNull();
    }
});

// Billable models on a connection of their own (a central database) are
// found by Cashier outside tenants: the tenants are not searched.
it('handles outside tenants the events of billable models on a connection of their own', function () {
    Cashier::useCustomerModel(CentralBillableUser::class);

    try {
        $this->postJson('/stripe/webhook', stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_acme']))->assertOk();
    } finally {
        Cashier::useCustomerModel(BillableUser::class);
    }

    expect($this->opened)->toBe([])->and($this->seen)->toBe(['central nobody']);
});

// S-2: without a signing secret anyone can post an event: an unknown
// customer opens every tenant database, once in a while only.
it('opens the tenant databases once in a while for the unsigned events of an unknown customer', function () {
    $event = stripeTenantEvent('invoice.paid', ['object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_unknown']);

    $this->postJson('/stripe/webhook', $event)->assertOk();
    $first = count($this->opened);
    $this->postJson('/stripe/webhook', $event)->assertOk();
    $second = count($this->opened) - $first;

    $this->travel(1)->minute();
    $this->postJson('/stripe/webhook', $event)->assertOk();

    expect([$first, $second, count($this->opened) - $first])->toBe([2, 0, 2])
        ->and($this->seen)->toBe(['central nobody', 'central nobody', 'central nobody']);
});

// Signed events are Stripe's own: the customer is looked for each time (a
// customer saved meanwhile is found at once).
it('looks for the customer of each signed event', function () {
    config()->set('cashier.webhook.secret', 'whsec_test');
    [$payload, $server] = signedStripeRequest(stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_later']), 'whsec_test');

    $this->call('POST', '/stripe/webhook', [], [], [], $server, $payload)->assertOk();

    Tenant::identify('acme');
    BillableUser::query()->create(['email' => 'later@acme.example', 'stripe_id' => 'cus_later']);
    Tenant::forget();

    $this->call('POST', '/stripe/webhook', [], [], [], $server, $payload)->assertOk();

    expect($this->seen)->toBe(['central nobody', 'acme later@acme.example']);
});

// A signed event does not trust what unsigned ones remembered: a customer
// saved since an unsigned event of it is found at once.
it('looks for the customer of a signed event also when an unsigned one found none a moment ago', function () {
    $event = stripeTenantEvent('invoice.paid', ['object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_later']);
    $this->postJson('/stripe/webhook', $event)->assertOk();

    Tenant::identify('acme');
    BillableUser::query()->create(['email' => 'later@acme.example', 'stripe_id' => 'cus_later']);
    Tenant::forget();

    config()->set('cashier.webhook.secret', 'whsec_test');
    [$payload, $server] = signedStripeRequest($event, 'whsec_test');
    $this->call('POST', '/stripe/webhook', [], [], [], $server, $payload)->assertOk();

    expect($this->seen)->toBe(['central nobody', 'acme later@acme.example']);
});

it('forgets the tenant remembered for the customer of a signed event once no tenant has it', function () {
    config()->set('cashier.webhook.secret', 'whsec_test');
    [$payload, $server] = signedStripeRequest(stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_globex']), 'whsec_test');
    $this->call('POST', '/stripe/webhook', [], [], [], $server, $payload)->assertOk();
    expect(Cache::get('easy-multitenancy:stripe-customer:cus_globex'))->toBe('globex');

    Tenant::identify('globex');
    Cashier::findBillable('cus_globex')->update(['stripe_id' => null]);
    Tenant::forget();

    $this->call('POST', '/stripe/webhook', [], [], [], $server, $payload)->assertOk();

    expect(Cache::has('easy-multitenancy:stripe-customer:cus_globex'))->toBeFalse()
        ->and($this->seen)->toBe(['globex billing@globex.example', 'central nobody']);
});

// Round 11 (N-1): "customer.created" reaches the app before the app saved
// the customer (Stripe sends it while the API call returns). It does not make
// the customer one of no tenant for the events that follow.
it('handles in its tenant the events of a customer saved right after its unsigned customer.created', function () {
    $this->postJson('/stripe/webhook', stripeTenantEvent('customer.created', ['object' => 'customer', 'id' => 'cus_new']))->assertOk();

    Tenant::identify('acme');
    BillableUser::query()->create(['email' => 'new@acme.example', 'stripe_id' => 'cus_new']);
    Tenant::forget();

    $this->postJson('/stripe/webhook', stripeTenantEvent('invoice.payment_succeeded', ['object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_new']))->assertOk();

    expect($this->seen)->toBe(['central nobody', 'acme new@acme.example']);
});

// Signed events do not make a customer one of no tenant for the unsigned
// ones that follow.
it('does not remember the unknown customer of a signed event', function () {
    config()->set('cashier.webhook.secret', 'whsec_test');
    [$payload, $server] = signedStripeRequest(stripeTenantEvent('invoice.paid', ['object' => 'invoice', 'id' => 'in_1', 'customer' => 'cus_later']), 'whsec_test');
    $this->call('POST', '/stripe/webhook', [], [], [], $server, $payload)->assertOk();

    expect(Cache::get('easy-multitenancy:stripe-unknown-customers', []))->not->toHaveKey('cus_later')
        ->and($this->seen)->toBe(['central nobody']);
});

// Each customer of no tenant is forgotten 10 seconds after it was found
// unknown, also while others keep the entry alive; at most the last 100, and
// only ids of a reasonable length, are kept.
it('forgets each unknown customer of unsigned events after a while, and keeps a few', function () {
    $unknown = fn (string $customer) => stripeTenantEvent('invoice.paid', ['object' => 'invoice', 'id' => 'in_1', 'customer' => $customer]);

    $this->postJson('/stripe/webhook', $unknown('cus_first'))->assertOk();
    $this->travel(8)->seconds();
    $this->postJson('/stripe/webhook', $unknown('cus_second'))->assertOk();
    $this->travel(4)->seconds();
    $opened = count($this->opened);
    $this->postJson('/stripe/webhook', $unknown('cus_first'))->assertOk();

    expect(count($this->opened) - $opened)->toBe(2);

    $this->postJson('/stripe/webhook', $unknown('cus_'.str_repeat('x', 300)))->assertOk();
    expect(Cache::get('easy-multitenancy:stripe-unknown-customers'))->not->toHaveKey('cus_'.str_repeat('x', 300));

    foreach (range(1, 100) as $i) {
        $this->postJson('/stripe/webhook', $unknown('cus_many_'.$i))->assertOk();
    }

    $remembered = array_keys(Cache::get('easy-multitenancy:stripe-unknown-customers'));

    expect($remembered)->toHaveCount(100)
        ->and($remembered[0])->toBe('cus_many_1');
});

// Round 11 (N-3): the customers of no tenant are remembered in one entry of
// the cache, not one for each: the file store never deletes an entry nobody
// reads again, and anyone can post unsigned events.
it('remembers the unknown customers of unsigned events in one entry of the cache', function () {
    $folder = $this->tenantPath.'/cache';
    config()->set('cache.stores.file', ['driver' => 'file', 'path' => $folder]);
    config()->set('cache.default', 'file');

    foreach (range(1, 20) as $i) {
        $this->postJson('/stripe/webhook', stripeTenantEvent('invoice.paid', ['object' => 'invoice', 'id' => 'in_'.$i, 'customer' => 'cus_forged_'.$i]))->assertOk();
    }

    $files = iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)));

    expect($files)->toBe(1);
});

class CentralBillableUser extends BillableUser
{
    protected $connection = 'testing';
}
