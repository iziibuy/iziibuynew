<?php

namespace App\Http\Controllers;

use App\Models\ExternalOrder;
use App\Models\PaymentMethodAccess;
use App\Payment\Elavon\ApiElavonPayment;
use App\Payment\Elavon\CheckoutJsTheme;
use App\Payment\Elavon\CheckoutJsWallets;
use App\Payment\Elavon\ElavonWalletGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class ElavonCheckoutJsController extends Controller
{
    public function show(string $uuid): View|RedirectResponse
    {
        $order = $this->findOrder($uuid);

        if (strtoupper((string) $order->status) === 'COMPLETED') {
            return redirect()->away(
                $order->success_redirect_url.'?order='.$order->orderId.'&payment_id='.$order->payment_id
            );
        }

        if (! in_array(strtoupper((string) $order->status), ['PENDING', 'FAILED'], true)) {
            abort(404);
        }

        $api = $order->paymentApi;

        if (! $api?->usesElavonCheckoutJs()) {
            abort(404);
        }

        $elavon = new ApiElavonPayment($order);
        $session = $elavon->ensureCheckoutJsSession();

        if (! ($session['status'] ?? false)) {
            abort(422, $session['message'] ?? 'Unable to prepare CheckoutJS payment session.');
        }

        $order = $order->fresh();
        $access = $order->paymentMethodAccess;
        $publicId = $this->orderPublicId($order);
        $pluginLogo = $access?->logo;
        $theme = CheckoutJsTheme::fromApi($order->paymentApi);

        return view('payments.elavon-checkoutjs', [
            'wallets' => $this->wallets($order, $access),
            'order' => $order,
            'sessionId' => $session['payment_id'] ?? $order->payment_id,
            'hostedFieldsScriptUrl' => $elavon->hostedFieldsScriptUrl(),
            'companyName' => $theme->companyName($access?->company_name ?: (string) config('app.name')),
            'companyLogo' => $theme->logoUrl(is_string($pluginLogo) && $pluginLogo !== '' ? $pluginLogo : null),
            'checkoutTheme' => $theme,
            'completeUrl' => route('elavon.checkoutjs.complete', $publicId),
            'walletUrls' => [
                'appleSession' => route('elavon.checkoutjs.wallet.apple.session', $publicId),
                'applePay' => route('elavon.checkoutjs.wallet.apple.pay', $publicId),
                'googlePay' => route('elavon.checkoutjs.wallet.google.pay', $publicId),
            ],
            'cancelUrl' => route('elavon.checkoutjs.cancel', $publicId),
        ]);
    }

    public function complete(Request $request, string $uuid): JsonResponse
    {
        $order = $this->findOrder($uuid);

        $validated = $request->validate([
            'session_id' => ['required', 'string'],
        ]);

        $result = (new ApiElavonPayment($order))->finalizeCheckoutJsPayment($validated['session_id']);

        return response()->json([
            'status' => $result['status'],
            'message' => $result['message'],
            'redirect_url' => $result['redirect_url'],
            'transaction_id' => $result['transaction_id'],
        ], $result['status'] ? 200 : 422);
    }

    public function cancel(string $uuid): RedirectResponse
    {
        $order = $this->findOrder($uuid);

        if (strtoupper((string) $order->status) === 'PENDING') {
            $order->update(['status' => 'CANCELED']);
        }

        $query = http_build_query(array_filter([
            'order' => $order->orderId,
            'payment_id' => $order->payment_id,
            'status' => 'canceled',
        ]));

        return redirect()->away($order->failed_redirect_url.($query ? '?'.$query : ''));
    }

    protected function findOrder(string $publicId): ExternalOrder
    {
        $query = ExternalOrder::query()->with(['paymentMethodAccess', 'paymentApi']);

        if (Schema::hasColumn('external_orders', 'uuid')) {
            $order = (clone $query)->where('uuid', $publicId)->first();
            if ($order) {
                return $order;
            }
        }

        if (Schema::hasColumn('external_orders', 'ulid')) {
            $order = (clone $query)->where('ulid', $publicId)->first();
            if ($order) {
                return $order;
            }
        }

        abort(404);
    }

    protected function orderPublicId(ExternalOrder $order): string
    {
        return (string) ($order->uuid ?? $order->ulid ?? $order->id);
    }

    /**
     * @return array{googlePay: bool, applePay: bool, applePayDomain: string, google: array<string, mixed>}
     */
    protected function wallets(ExternalOrder $order, ?PaymentMethodAccess $access): array
    {
        $test = session('elavon_checkoutjs_test');

        if (is_array($test) && (int) ($test['order_id'] ?? 0) === (int) $order->id && is_array($test['wallets'] ?? null)) {
            return CheckoutJsWallets::forPaymentMethodAccess(
                $access,
                (bool) ($test['wallets']['googlePay'] ?? false),
                (bool) ($test['wallets']['applePay'] ?? false),
            );
        }

        return CheckoutJsWallets::forPaymentMethodAccess($access);
    }

    public function appleSession(Request $request, string $uuid): JsonResponse
    {
        $order = $this->payableOrder($uuid);

        $result = (new ElavonWalletGateway($order->paymentMethodAccess))
            ->applePaySession((string) $request->input('initiativeContext', $request->getHost()));

        return response()->json($result, $result['status'] ? 200 : 422);
    }

    public function applePay(Request $request, string $uuid): JsonResponse
    {
        $order = $this->payableOrder($uuid);
        $validated = $request->validate(['payment' => ['required', 'array']]);

        $result = (new ElavonWalletGateway($order->paymentMethodAccess))
            ->chargeApplePay($validated['payment'], $this->orderAmount($order), (string) $order->currency);

        return $this->walletResponse($order, $result);
    }

    public function googlePay(Request $request, string $uuid): JsonResponse
    {
        $order = $this->payableOrder($uuid);
        $validated = $request->validate(['token' => ['required', 'string', 'json']]);

        $result = (new ElavonWalletGateway($order->paymentMethodAccess))
            ->chargeGooglePay($validated['token'], $this->orderAmount($order), (string) $order->currency);

        return $this->walletResponse($order, $result);
    }

    /**
     * @param  array{status: bool, transaction_id: ?string, message: ?string}  $result
     */
    protected function walletResponse(ExternalOrder $order, array $result): JsonResponse
    {
        $payment = new ApiElavonPayment($order);

        if ($result['status'] && filled($result['transaction_id'])) {
            $result = $payment->completeWalletPayment($result['transaction_id']);
        } else {
            $result['redirect_url'] = null;
        }

        return response()->json([
            'status' => $result['status'],
            'message' => $result['message'],
            'redirect_url' => $result['redirect_url'],
            'transaction_id' => $result['transaction_id'],
        ], $result['status'] ? 200 : 422);
    }

    /**
     * The amount always comes from the order, never from the browser.
     */
    protected function orderAmount(ExternalOrder $order): string
    {
        return number_format((float) $order->amount, 2, '.', '');
    }

    protected function payableOrder(string $uuid): ExternalOrder
    {
        $order = $this->findOrder($uuid);

        abort_unless(strtoupper((string) $order->status) === 'PENDING' && $order->paymentMethodAccess, 422);

        return $order;
    }
}
