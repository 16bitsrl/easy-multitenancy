<?php

use Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

/*
 * The paths an app leaves out of the CSRF check (webhooks, as Laravel and
 * Cashier document it) are compared with the path of the request, which in a
 * tenant starts with the tenant: they also hold right after the segment of a
 * tenant, and only there.
 */

beforeEach(function () {
    $this->createTenant('acme');

    // The check is skipped while running tests: as in production.
    $this->app->detectEnvironment(fn () => 'production');

    app('router')->middleware(['web', 'tenant'])->post('{tenant}/webhooks/payments', fn () => 'received in '.Tenant::current());
    app('router')->middleware(['web', 'tenant'])->post('{tenant}/forms/contact', fn () => 'sent');
    app('router')->middleware(['web', 'tenant'])->post('{tenant}/forms/webhooks/payments', fn () => 'sent');
    app('router')->getRoutes()->refreshNameLookups();
});

afterEach(function () {
    ValidateCsrfToken::flushState();
    $this->app->detectEnvironment(fn () => 'testing');
});

// R7-21, Neon S1.
it('keeps the csrf exceptions of bootstrap/app.php for the paths of a tenant', function () {
    ValidateCsrfToken::except(['webhooks/*']);

    $this->post('/acme/webhooks/payments', ['id' => 'evt_1'])->assertOk()->assertSee('received in acme');
});

it('keeps the csrf exceptions of a middleware of the app for the paths of a tenant', function () {
    $this->app->bind(PreventRequestForgery::class, AppCsrfMiddleware::class);

    $this->post('/acme/webhooks/payments', ['id' => 'evt_1'])->assertOk();
});

it('still checks the other paths of the tenant, and the excepted ones further down', function () {
    ValidateCsrfToken::except(['webhooks/*']);

    $this->post('/acme/forms/contact')->assertStatus(419);
    $this->post('/acme/forms/webhooks/payments')->assertStatus(419);
});

it('does not take a first segment that is not a tenant for one', function () {
    ValidateCsrfToken::except(['webhooks/*']);

    Tenant::centralRoutes(fn ($router) => $router->middleware('web')->post('landing/webhooks/payments', fn () => 'central'));
    // Central routes first, as once booted.
    (fn () => $this->reindexRoutes())->call(app()->getProvider(EasyMultitenancyServiceProvider::class));

    $this->post('/landing/webhooks/payments')->assertStatus(419);
});

class AppCsrfMiddleware extends ValidateCsrfToken
{
    protected $except = ['webhooks/*'];
}
