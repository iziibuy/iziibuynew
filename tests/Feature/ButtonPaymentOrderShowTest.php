<?php

declare(strict_types=1);

use App\Models\ExternalOrder;
use App\Models\PaymentApi;
use App\Models\PaymentMethodAccess;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(RoleSeeder::class);

    if (! Schema::hasColumn('external_orders', 'uuid')) {
        Schema::table('external_orders', function (Blueprint $table): void {
            $table->ulid('uuid')->nullable()->after('id');
        });
    }

    if (! Schema::hasColumn('external_orders', 'paid_at')) {
        Schema::table('external_orders', function (Blueprint $table): void {
            $table->timestamp('paid_at')->nullable();
        });
    }
});

/**
 * @return array{0: User, 1: PaymentMethodAccess, 2: PaymentApi}
 */
function createButtonPaymentPlugin(): array
{
    $user = User::factory()->create(['role_id' => User::ROLES['External']]);
    $user->assignRole('external');

    $access = PaymentMethodAccess::query()->create([
        'user_id' => $user->id,
        'company_name' => 'Order View Plugin',
        'company_email' => 'order-view-'.uniqid().'@example.com',
        'key' => (string) Str::uuid(),
        'fee' => 0,
        'paymentMethod' => 'elavon',
        'subscriptionMethod' => 'elavon',
        'status' => 1,
    ]);

    $api = PaymentApi::query()->create([
        'payment_method_access_id' => $access->id,
        'domain' => 'https://merchant.example',
        'success_redirect_url' => 'https://merchant.example/ok',
        'failed_redirect_url' => 'https://merchant.example/fail',
        'status' => true,
        'is_subscription' => false,
    ]);

    return [$user, $access->fresh(), $api];
}

function createButtonPaymentOrder(PaymentMethodAccess $access, PaymentApi $api, array $overrides = []): ExternalOrder
{
    $publicId = (string) Str::ulid();

    $attributes = array_merge([
        'payment_method_access_id' => $access->id,
        'api_id' => $api->id,
        'customer_name' => 'Ina Tester',
        'customer_email' => 'ina@example.com',
        'customer_phone' => '12345678',
        'source_url' => $api->domain,
        'success_redirect_url' => $api->success_redirect_url,
        'failed_redirect_url' => $api->failed_redirect_url,
        'amount' => 249,
        'currency' => 'NOK',
        'status' => 'PENDING',
        'payment_method' => 'elavon',
        'payment_id' => 'jk2xjkhdmdccrkyr6tfwd8dr87gh',
        'payment_url' => 'https://iziibuy.com/pay/elavon/'.$publicId,
        'orderId' => 'FS-000113',
        'description' => 'Membership',
    ], $overrides);

    if (Schema::hasColumn('external_orders', 'uuid')) {
        $attributes['uuid'] = $publicId;
    }

    if (Schema::hasColumn('external_orders', 'ulid')) {
        $attributes['ulid'] = $publicId;
    }

    return ExternalOrder::query()->create($attributes);
}

it('shows the order details and payment link to the plugin owner', function (): void {
    [$user, $access, $api] = createButtonPaymentPlugin();
    $order = createButtonPaymentOrder($access, $api);

    $this->actingAs($user)
        ->get(route('external.buttonPayment.order.show', ['paymentApi' => $api, 'order' => $order->id]))
        ->assertSuccessful()
        ->assertSee($order->payment_url, false)
        ->assertSee('FS-000113')
        ->assertSee('Ina Tester')
        ->assertSee('249.00 NOK')
        ->assertSee('Cancel order');
});

it('links each order in the orders table to its detail page', function (): void {
    [$user, $access, $api] = createButtonPaymentPlugin();
    $order = createButtonPaymentOrder($access, $api);

    $this->actingAs($user)
        ->get(route('external.buttonPayment.view', $api))
        ->assertSuccessful()
        ->assertSee(route('external.buttonPayment.order.show', ['paymentApi' => $api, 'order' => $order->id]), false);
});

it('hides the cancel button and explains the link is no longer usable for completed orders', function (): void {
    [$user, $access, $api] = createButtonPaymentPlugin();
    $order = createButtonPaymentOrder($access, $api, ['status' => 'COMPLETED', 'paid_at' => now(), 'response' => 'tx_paid_123']);

    $this->actingAs($user)
        ->get(route('external.buttonPayment.order.show', ['paymentApi' => $api, 'order' => $order->id]))
        ->assertSuccessful()
        ->assertSee('tx_paid_123')
        ->assertSee('can no longer be used to pay')
        ->assertDontSee('Cancel order');
});

it('forbids viewing an order from another plugin', function (): void {
    [, $access, $api] = createButtonPaymentPlugin();
    $order = createButtonPaymentOrder($access, $api);
    [$otherUser] = createButtonPaymentPlugin();

    $this->actingAs($otherUser)
        ->get(route('external.buttonPayment.order.show', ['paymentApi' => $api, 'order' => $order->id]))
        ->assertForbidden();
});

it('returns not found for an order that belongs to a different button', function (): void {
    [$user, $access, $api] = createButtonPaymentPlugin();
    $otherApi = PaymentApi::query()->create([
        'payment_method_access_id' => $access->id,
        'domain' => 'https://other.example',
        'success_redirect_url' => 'https://other.example/ok',
        'failed_redirect_url' => 'https://other.example/fail',
        'status' => true,
        'is_subscription' => false,
    ]);
    $order = createButtonPaymentOrder($access, $otherApi);

    $this->actingAs($user)
        ->get(route('external.buttonPayment.order.show', ['paymentApi' => $api, 'order' => $order->id]))
        ->assertNotFound();
});
