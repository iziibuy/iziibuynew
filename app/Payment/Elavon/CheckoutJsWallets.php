<?php

declare(strict_types=1);

namespace App\Payment\Elavon;

use App\Models\PaymentMethodAccess;
use App\Models\Shop;

class CheckoutJsWallets
{
    /**
     * Wallet buttons enabled for a shop's CheckoutJS payment page.
     *
     * @return array{googlePay: bool, applePay: bool, applePayDomain: string, google: array<string, mixed>}
     */
    public static function forShop(?Shop $shop): array
    {
        return self::build((bool) $shop?->wallet_google_pay, (bool) $shop?->wallet_apple_pay);
    }

    /**
     * Wallet buttons enabled for a plugin's CheckoutJS payment page.
     *
     * @return array{googlePay: bool, applePay: bool, applePayDomain: string, google: array<string, mixed>}
     */
    public static function forPaymentMethodAccess(?PaymentMethodAccess $access, ?bool $googlePay = null, ?bool $applePay = null): array
    {
        return self::build(
            $googlePay ?? (bool) $access?->wallet_google_pay,
            $applePay ?? (bool) $access?->wallet_apple_pay,
            $access,
        );
    }

    /**
     * @return array{googlePay: bool, applePay: bool, applePayDomain: string, google: array<string, mixed>}
     */
    protected static function build(bool $googlePay, bool $applePay, ?PaymentMethodAccess $access = null): array
    {
        $isTest = $access?->site_mode === 'test';

        return [
            'googlePay' => $googlePay,
            'applePay' => $applePay,
            'applePayDomain' => (string) (config('services.enterprise_elavon.checkoutjs_apple_pay_domain') ?: request()->getHost()),
            'google' => [
                'environment' => config('services.google_pay.environment') ?: ($isTest ? 'TEST' : 'PRODUCTION'),
                'merchantId' => config('services.google_pay.merchant_id'),
                'merchantName' => (string) ($access?->company_name ?: config('services.google_pay.merchant_name') ?: config('app.name')),
                'gateway' => 'convergepay',
                'gatewayMerchantId' => (string) config('services.google_pay.gateway_merchant_id', '') ?: str_replace(' ', '', (string) $access?->elavon_merchant_alias),
                'authMethods' => config('services.google_pay.auth_methods'),
            ],
        ];
    }
}
