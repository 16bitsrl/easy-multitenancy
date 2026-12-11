<?php

namespace Bit16\EasyMultitenancy\Middleware;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The central webhook of Laravel Cashier (/stripe/webhook): Stripe sends the
 * events of every tenant there, since an account has at most 16 webhook
 * endpoints. Each event is handled in the tenant of its object: the one whose
 * billable model has its Stripe customer, or the one named by its metadata
 * (the tenant parameter, e.g. "tenant" => "acme") when no other tenant has
 * the customer. The other events (those of the account, of customers of no
 * tenant) are handled outside tenants, as the app without tenants handles
 * them.
 *
 * Runs before IdentifyTenant, which identifies the tenant it finds.
 *
 * @internal
 */
class IdentifyTenantOfStripeEvent
{
    /**
     * How long a customer of no tenant is remembered for the unsigned events:
     * anyone can post them, and each one of an unknown customer opens every
     * tenant database.
     */
    protected const UNKNOWN_CUSTOMER_SECONDS = 10;

    /**
     * The entry of the cache holding them, with when each one is forgotten.
     */
    protected const UNKNOWN_CUSTOMERS_KEY = 'easy-multitenancy:stripe-unknown-customers';

    public function handle(Request $request, Closure $next): Response
    {
        // When the app checks the signature of its webhook, it is checked
        // before any tenant database is read: Cashier checks it again.
        if (config('cashier.webhook.secret') && class_exists('Laravel\Cashier\Http\Middleware\VerifyWebhookSignature')) {
            return app('Laravel\Cashier\Http\Middleware\VerifyWebhookSignature')->handle(
                $request,
                fn (Request $request) => $this->identify($request, $next, signed: true),
            );
        }

        return $this->identify($request, $next, signed: false);
    }

    protected function identify(Request $request, Closure $next, bool $signed): Response
    {
        $route = $request->route();
        $payload = json_decode((string) $request->getContent(), true);
        $object = is_array($payload) ? ($payload['data']['object'] ?? null) : null;
        // "customer.created" may reach the app before the app saved the
        // customer: it does not make it a customer of no tenant.
        $rememberUnknown = ! $signed && (is_array($payload) ? $payload['type'] ?? null : null) !== 'customer.created';
        $tenant = is_array($object) && $route instanceof Route ? $this->tenantOf($object, $signed, $rememberUnknown) : null;

        if ($tenant !== null) {
            $route->setParameter(TenantParameter::name(), $tenant);
        }

        return $next($request);
    }

    /**
     * The tenant of the object of an event. The customer is a fact, the
     * metadata a hint: written once, it may name a tenant renamed since and
     * whose name another tenant took, or come from a visitor.
     *
     * @param  array<mixed>  $object
     */
    protected function tenantOf(array $object, bool $signed, bool $rememberUnknown): ?string
    {
        $named = $object['metadata'][TenantParameter::name()] ?? null;
        $named = is_string($named) && Tenant::exists($named) ? $named : null;

        $customer = ($object['object'] ?? null) === 'customer' ? ($object['id'] ?? null) : ($object['customer'] ?? null);
        $customer = is_array($customer) ? ($customer['id'] ?? null) : $customer;

        // Billable models on a connection of their own (a central database)
        // are found by Cashier outside tenants.
        $model = $this->customerModel();
        $model = $model?->getConnectionName() === null ? $model : null;

        if (! is_string($customer) || $customer === '' || $model === null) {
            return $named;
        }

        if ($named !== null && $this->hasCustomer($named, $model, $customer)) {
            return $named;
        }

        return $this->tenantOfCustomer($customer, $model, $signed, $rememberUnknown) ?? $named;
    }

    /**
     * The tenant whose billable model has the Stripe customer: the one found
     * last time, while it still has it, or else the first of all the tenants.
     * The customers of no tenant are remembered for a moment, for the
     * unsigned events, in one entry of the cache: anyone can post them, with
     * any customer.
     */
    protected function tenantOfCustomer(string $customer, Model $model, bool $signed, bool $rememberUnknown): ?string
    {
        $key = 'easy-multitenancy:stripe-customer:'.$customer;
        $known = Cache::get($key);
        $unknown = array_filter((array) Cache::get(static::UNKNOWN_CUSTOMERS_KEY, []), fn ($until) => $until > now()->getTimestamp());

        // A customer of no tenant a moment ago, for an unsigned event.
        if (! $signed && isset($unknown[$customer])) {
            return null;
        }

        if (is_string($known) && Tenant::exists($known) && $this->hasCustomer($known, $model, $customer)) {
            return $known;
        }

        foreach (Tenant::all() as $tenant) {
            if ($tenant !== $known && $this->hasCustomer($tenant, $model, $customer)) {
                Cache::forever($key, $tenant);

                return $tenant;
            }
        }

        Cache::forget($key);

        if ($rememberUnknown && strlen($customer) <= 255) {
            $unknown[$customer] = now()->getTimestamp() + static::UNKNOWN_CUSTOMER_SECONDS;
            Cache::put(static::UNKNOWN_CUSTOMERS_KEY, array_slice($unknown, -100, preserve_keys: true), static::UNKNOWN_CUSTOMER_SECONDS);
        }

        return null;
    }

    protected function customerModel(): ?Model
    {
        $class = class_exists('Laravel\Cashier\Cashier') ? \Laravel\Cashier\Cashier::$customerModel : null;

        return is_string($class) && is_subclass_of($class, Model::class) ? new $class() : null;
    }

    protected function hasCustomer(string $tenant, Model $model, string $customer): bool
    {
        $connection = DB::build([
            'driver' => 'sqlite',
            'database' => (string) Tenant::getDatabasePath($tenant),
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        try {
            return $connection->table($model->getTable())->where('stripe_id', $customer)->exists();
        } catch (QueryException) {
            // A tenant without the table (not migrated yet).
            return false;
        } finally {
            if ($connection instanceof Connection) {
                $connection->disconnect();
            }
        }
    }
}
