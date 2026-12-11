<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\BillableUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\CashierServiceProvider;

/**
 * An app billing its users with Laravel Cashier (Stripe): the users of each
 * tenant are Stripe customers of one Stripe account.
 */
class CashierTestCase extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [CashierServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        config()->set('cashier.secret', 'sk_test_fake');
        config()->set('cashier.webhook.secret', null);
        Cashier::useCustomerModel(BillableUser::class);
    }

    /**
     * A tenant whose users table has a Stripe customer.
     */
    public function tenantWithCustomer(string $tenant, ?string $customer): void
    {
        $this->createTenant($tenant);
        Tenant::identify($tenant);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('stripe_id')->nullable()->index();
        });

        BillableUser::query()->create(['email' => "billing@{$tenant}.example", 'stripe_id' => $customer]);

        Tenant::forget();
    }
}
