<?php

declare(strict_types=1);

namespace App\Payment\Elavon;

use App\Models\PaymentMethodAccess;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Apple Pay and Google Pay through the Elavon Converge REST API (wallet tokens are posted directly,
 * not through Hosted Fields).
 */
class ElavonWalletGateway
{
    /** Elavon answers 2xx for declined cards too, so the transaction state decides success. */
    private const PAID_STATES = ['authorized', 'captured', 'settled', 'settlementDelayed'];

    public function __construct(protected PaymentMethodAccess $access) {}

    public function merchantAlias(): string
    {
        return str_replace(' ', '', (string) $this->access->elavon_merchant_alias);
    }

    /**
     * @return array{status: bool, paymentSession?: mixed, message?: string}
     */
    public function applePaySession(string $initiativeContext): array
    {
        try {
            $response = $this->client()->post('/apple-pay-payment-sessions', [
                'account' => $this->accountId(),
                'initiativeContext' => $initiativeContext,
            ]);

            if (! $response->successful()) {
                Log::warning('Elavon wallet: apple-pay-payment-sessions failed', [
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);

                return ['status' => false, 'message' => 'Unable to validate merchant with Elavon.'];
            }

            $paymentSession = $response->json('paymentSession');

            if (is_string($paymentSession)) {
                $decoded = json_decode($paymentSession, true);
                $paymentSession = is_array($decoded) ? $decoded : $paymentSession;
            }

            return ['status' => true, 'paymentSession' => $paymentSession];
        } catch (Throwable $e) {
            Log::error('Elavon wallet: apple pay session exception', ['message' => $e->getMessage()]);

            return ['status' => false, 'message' => 'Apple Pay merchant validation failed.'];
        }
    }

    /**
     * @param  array<string, mixed>  $payment  ApplePayPayment object from onpaymentauthorized
     * @return array{status: bool, transaction_id: ?string, message: ?string}
     */
    public function chargeApplePay(array $payment, string $amount, string $currency): array
    {
        $paymentData = $payment['token']['paymentData'] ?? null;

        if (blank($paymentData)) {
            return $this->failed('Apple Pay token is missing.');
        }

        $billing = $payment['billingContact'] ?? [];
        $lines = $billing['addressLines'] ?? [];
        $fullName = trim(($billing['givenName'] ?? '').' '.($billing['familyName'] ?? ''));

        try {
            $resource = $this->client()->post('/apple-pay-payments', [
                'token' => is_string($paymentData) ? $paymentData : json_encode($paymentData, JSON_UNESCAPED_SLASHES),
                'card' => [
                    'billTo' => array_filter([
                        'fullName' => $fullName !== '' ? $fullName : null,
                        'email' => $billing['emailAddress'] ?? null,
                        'primaryPhone' => $billing['phoneNumber'] ?? null,
                        'street1' => $lines[0] ?? null,
                        'street2' => $lines[1] ?? null,
                        'city' => $billing['locality'] ?? null,
                        'region' => $billing['administrativeArea'] ?? null,
                        'postalCode' => $billing['postalCode'] ?? null,
                        'countryCode' => $billing['countryCode'] ?? null,
                    ]),
                ],
            ]);

            if (! $resource->successful() || ! $resource->json('id')) {
                Log::warning('Elavon wallet: apple-pay-payments failed', [
                    'status' => $resource->status(),
                    'failures' => $resource->json('failures'),
                ]);

                return $this->failed('Failed to create Apple Pay payment.');
            }

            return $this->createTransaction('applePayPayment', (string) $resource->json('id'), $amount, $currency);
        } catch (Throwable $e) {
            Log::error('Elavon wallet: apple pay exception', ['message' => $e->getMessage()]);

            return $this->failed('Unexpected Apple Pay processing error.');
        }
    }

    /**
     * @param  string  $token  paymentMethodData.tokenizationData.token (JSON string)
     * @return array{status: bool, transaction_id: ?string, message: ?string}
     */
    public function chargeGooglePay(string $token, string $amount, string $currency): array
    {
        try {
            $resource = $this->client()->post('/google-pay-payments', ['token' => $token]);

            if (! $resource->successful() || ! $resource->json('id')) {
                Log::warning('Elavon wallet: google-pay-payments failed', [
                    'status' => $resource->status(),
                    'failures' => $resource->json('failures'),
                ]);

                return $this->failed('Failed to create Google Pay payment.');
            }

            return $this->createTransaction('googlePayPayment', (string) $resource->json('id'), $amount, $currency);
        } catch (Throwable $e) {
            Log::error('Elavon wallet: google pay exception', ['message' => $e->getMessage()]);

            return $this->failed('Unexpected Google Pay processing error.');
        }
    }

    /**
     * @return array{status: bool, transaction_id: ?string, message: ?string}
     */
    protected function createTransaction(string $paymentKey, string $paymentId, string $amount, string $currency): array
    {
        $response = $this->client()->post('/transactions', [
            $paymentKey => $paymentId,
            'doCapture' => true,
            'total' => [
                'amount' => $amount,
                'currencyCode' => strtoupper($currency),
            ],
        ]);

        $transactionId = $response->json('id');
        $state = $response->json('state');
        $failures = $response->json('failures') ?? [];
        $paid = $response->successful()
            && $transactionId
            && empty($failures)
            && in_array($state, self::PAID_STATES, true);

        Log::log($paid ? 'info' : 'warning', 'Elavon wallet: transaction', [
            'payment_key' => $paymentKey,
            'transaction_id' => $transactionId,
            'state' => $state,
            'failures' => $failures,
        ]);

        return [
            'status' => $paid,
            'transaction_id' => $paid ? (string) $transactionId : null,
            'message' => $paid ? null : 'Payment was declined.',
        ];
    }

    /**
     * @return array{status: bool, transaction_id: null, message: string}
     */
    protected function failed(string $message): array
    {
        return ['status' => false, 'transaction_id' => null, 'message' => $message];
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl($this->apiBase())
            ->timeout(25)
            ->acceptJson()
            ->withHeaders(['Accept-Version' => '1'])
            ->withBasicAuth($this->merchantAlias(), str_replace(' ', '', (string) $this->access->elavon_secret_key));
    }

    protected function apiBase(): string
    {
        return $this->access->site_mode === 'test'
            ? 'https://uat.api.converge.eu.elavonaws.com'
            : 'https://api.eu.convergepay.com';
    }

    /**
     * The Elavon account id differs from the merchant alias (the API username).
     */
    protected function accountId(): string
    {
        $cacheKey = 'elavon_account_id_'.md5($this->apiBase().$this->merchantAlias());

        return Cache::rememberForever($cacheKey, function (): string {
            $response = $this->client()->get('/accounts');
            $accountId = $response->json('items.0.id');

            return $response->successful() && is_string($accountId) && $accountId !== ''
                ? $accountId
                : $this->merchantAlias();
        });
    }
}
