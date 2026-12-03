<?php

declare(strict_types=1);

use App\Elavon\Converge2\Converge2;
use App\Elavon\Converge2\DataObject\TransactionState;
use App\Elavon\Converge2\Response\PaymentSessionResponse;
use App\Elavon\Converge2\Response\TransactionResponse;
use App\Models\ExternalOrder;
use App\Models\PaymentApi;
use App\Models\PaymentMethodAccess;
use App\Models\User;
use App\Payment\Elavon\ApiElavonPayment;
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
});

function createHostedElavonReturnOrder(array $overrides = []): ExternalOrder
{
    $user = User::factory()->create(['role_id' => User::ROLES['External']]);

    $access = PaymentMethodAccess::query()->create([
        'user_id' => $user->id,
        'company_name' => 'Hosted Plugin',
        'company_email' => 'hosted-'.uniqid().'@example.com',
        'key' => (string) Str::uuid(),
        'fee' => 0,
        'paymentMethod' => 'elavon',
        'subscriptionMethod' => 'elavon',
        'status' => 1,
    ]);

    $access->createMetas([
        'elavon_merchant_alias' => 'alias_test',
        'elavon_public_key' => 'pk_test',
        'elavon_secret_key' => 'sk_test',
        'site_mode' => 'test',
    ]);

    $api = PaymentApi::query()->create([
        'payment_method_access_id' => $access->id,
        'domain' => 'https://merchant.example',
        'success_redirect_url' => 'https://merchant.example/ok',
        'failed_redirect_url' => 'https://merchant.example/fail',
        'status' => true,
        'is_subscription' => false,
        'elavon_link_mode' => PaymentApi::ELAVON_LINK_MODE_HOSTED,
    ]);

    $attributes = array_merge([
        'payment_method_access_id' => $access->id,
        'api_id' => $api->id,
        'customer_name' => 'Jane Doe',
        'customer_email' => 'jane@example.com',
        'customer_phone' => '12345678',
        'customer_address' => 'Main Street 1',
        'customer_post_code' => '0150',
        'source_url' => $api->domain,
        'success_redirect_url' => $api->success_redirect_url,
        'failed_redirect_url' => $api->failed_redirect_url,
        'amount' => 275,
        'currency' => 'NOK',
        'status' => 'PENDING',
        'payment_method' => 'elavon',
        'payment_id' => 'ps_hosted_session_123',
        'orderId' => 'SPACE-123',
        'description' => 'Hosted payment',
    ], $overrides);

    $publicId = (string) Str::ulid();

    if (Schema::hasColumn('external_orders', 'uuid')) {
        $attributes['uuid'] = $publicId;
    }

    if (Schema::hasColumn('external_orders', 'ulid')) {
        $attributes['ulid'] = $publicId;
    }

    return ExternalOrder::query()->create($attributes);
}

function apiElavonPaymentWithClient(ExternalOrder $order, Converge2 $client): ApiElavonPayment
{
    $payment = new class($order) extends ApiElavonPayment
    {
        public function useClient(Converge2 $client): void
        {
            $this->elavon = $client;
        }
    };

    $payment->useClient($client);

    return $payment;
}

function mockElavonTransaction(string $id, bool $captured): TransactionResponse
{
    $state = new TransactionState($captured ? TransactionState::CAPTURED : TransactionState::DECLINED);

    $transaction = Mockery::mock(TransactionResponse::class);
    $transaction->allows('getId')->andReturn($id);
    $transaction->allows('getState')->andReturn($state);

    return $transaction;
}

it('uses the transaction elavon already created instead of creating a second sale', function (): void {
    $order = createHostedElavonReturnOrder();

    $session = Mockery::mock(PaymentSessionResponse::class);
    $session->allows('getTransaction')
        ->andReturn('https://uat.api.converge.eu.elavonaws.com/transactions/tx_already_charged');

    $client = Mockery::mock(Converge2::class);
    $client->expects('getPaymentSession')->with('ps_hosted_session_123')->andReturn($session);
    $client->expects('getTransaction')->with('tx_already_charged')
        ->andReturn(mockElavonTransaction('tx_already_charged', captured: true));
    $client->expects('createSaleTransaction')->never();

    $result = apiElavonPaymentWithClient($order, $client)->processPayment('ps_hosted_session_123');

    expect($result)->toBe(['id' => 'tx_already_charged', 'state' => true]);
});

it('creates the sale itself when the session has no transaction yet', function (): void {
    $order = createHostedElavonReturnOrder();

    $session = Mockery::mock(PaymentSessionResponse::class);
    $session->allows('getTransaction')->andReturn(null);
    $session->allows('getOrder')->andReturn('https://api.example/orders/ord_1');
    $session->allows('getHostedCard')->andReturn('https://api.example/hosted-cards/hc_1');
    $session->allows('getThreeDSecure')->andReturn(null);

    $client = Mockery::mock(Converge2::class);
    $client->expects('getPaymentSession')->andReturn($session);
    $client->expects('getTransaction')->never();
    $client->expects('createSaleTransaction')
        ->withArgs(fn (array $body): bool => $body['hostedCard'] === 'hc_1' && $body['order'] === 'ord_1')
        ->andReturn(mockElavonTransaction('tx_new_sale', captured: true));

    $result = apiElavonPaymentWithClient($order, $client)->processPayment('ps_hosted_session_123');

    expect($result)->toBe(['id' => 'tx_new_sale', 'state' => true]);
});

it('reports a declined transaction as not paid', function (): void {
    $order = createHostedElavonReturnOrder();

    $session = Mockery::mock(PaymentSessionResponse::class);
    $session->allows('getTransaction')->andReturn('https://api.example/transactions/tx_declined');

    $client = Mockery::mock(Converge2::class);
    $client->expects('getPaymentSession')->andReturn($session);
    $client->expects('getTransaction')->andReturn(mockElavonTransaction('tx_declined', captured: false));

    $result = apiElavonPaymentWithClient($order, $client)->processPayment('ps_hosted_session_123');

    expect($result['state'])->toBeFalse();
});

it('sends a repeated return for a completed order to the success page', function (): void {
    $order = createHostedElavonReturnOrder(['status' => 'COMPLETED']);

    $this->get(route('callback.api.elavon.payment.success', ['sessionId' => 'ps_hosted_session_123']))
        ->assertRedirect('https://merchant.example/ok?order=SPACE-123&payment_id=ps_hosted_session_123');

    expect($order->fresh()->status)->toBe('COMPLETED');
});
