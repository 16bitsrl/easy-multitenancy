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
 * endpoints. Each event is handled in the tenant of its object: the one named
 * by its metadata (the tenant parameter, e.g. "tenant" => "acme"), or the one
 * whose billable model has its Stripe customer. The other events (those of
 * the account, of customers of no tenant) are handled outside tenants, as the
 * app without tenants handles them.
 *
 * Runs before IdentifyTenant, which identifies the tenant it finds.
 *
 * @internal
 */
class IdentifyTenantOfStripeEvent
{
    public function handle(Request $request, Closure $next): Response
    {
        // A tenant is looked for only in an event sent by Stripe, when the
        // app checks the signature of its webhook: Cashier checks it again.
        if (config('cashier.webhook.secret') && class_exists('Laravel\Cashier\Http\Middleware\VerifyWebhookSignature')) {
            return app('Laravel\Cashier\Http\Middleware\VerifyWebhookSignature')->handle(
                $request,
                fn (Request $request) => $this->identify($request, $next),
            );
        }

        return $this->identify($request, $next);
    }

    protected function identify(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $payload = json_decode((string) $request->getContent(), true);
        $object = is_array($payload) ? ($payload['data']['object'] ?? null) : null;
        $tenant = is_array($object) && $route instanceof Route && Tenant::current() === null ? $this->tenantOf($object) : null;

        if ($tenant !== null) {
            $route->setParameter(TenantParameter::name(), $tenant);
        }

        return $next($request);
    }

    /**
     * @param  array<mixed>  $object
     */
    protected function tenantOf(array $object): ?string
    {
        $named = $object['metadata'][TenantParameter::name()] ?? null;

        if (is_string($named) && Tenant::exists($named)) {
            return $named;
        }

        $customer = ($object['object'] ?? null) === 'customer' ? ($object['id'] ?? null) : ($object['customer'] ?? null);
        $customer = is_array($customer) ? ($customer['id'] ?? null) : $customer;

        return is_string($customer) && $customer !== '' ? $this->tenantOfCustomer($customer) : null;
    }

    /**
     * The tenant whose billable model has the Stripe customer: the one found
     * last time, while it still has it, or else the first of all the tenants.
     */
    protected function tenantOfCustomer(string $customer): ?string
    {
        $model = $this->customerModel();

        // Billable models on a connection of their own (a central database)
        // are found by Cashier outside tenants.
        if ($model === null || $model->getConnectionName() !== null) {
            return null;
        }

        $key = 'easy-multitenancy:stripe-customer:'.$customer;
        $known = Cache::get($key);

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
