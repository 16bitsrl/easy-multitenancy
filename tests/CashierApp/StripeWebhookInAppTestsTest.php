<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Event;
use Laravel\Cashier\Events\WebhookReceived;

/*
 * The tests of an app using the testing trait: the central webhook of
 * Cashier is there as outside tests, at /stripe/webhook.
 */

it('keeps the central webhook of Cashier in the tests of an app', function () {
    $this->createTenant('acme');

    $seen = [];
    Event::listen(WebhookReceived::class, function () use (&$seen) {
        $seen[] = Tenant::current() ?? 'central';
    });

    $this->postJson('/stripe/webhook', ['id' => 'evt_1', 'object' => 'event', 'type' => 'invoice.paid', 'data' => ['object' => [
        'object' => 'invoice', 'customer' => null, 'metadata' => ['tenant' => 'acme'],
    ]]])->assertOk();

    expect(route('cashier.webhook'))->toBe('http://localhost/stripe/webhook')
        ->and(route('cashier.webhook.tenant', ['tenant' => 'acme']))->toBe('http://localhost/acme/stripe/webhook')
        ->and($seen)->toBe(['acme']);
});
