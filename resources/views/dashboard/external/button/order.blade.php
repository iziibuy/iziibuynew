<x-dashboard.external>
    @php
        $status = strtoupper($order->status ?? 'PENDING');
        $statusClass =
            [
                'COMPLETED' => 'badge-success',
                'FAILED' => 'badge-danger',
                'CANCELED' => 'badge-secondary',
                'PENDING' => 'badge-warning',
            ][$status] ?? 'badge-light';
        $isPending = $status === 'PENDING';
        $money = fn ($value): string => number_format((float) $value, 2).' '.$order->currency;
    @endphp

    <div class="d-flex flex-wrap align-items-start justify-content-between mb-4 gap-3">
        <div>
            <a href="{{ route('external.buttonPayment.view', $paymentApi) }}" class="text-decoration-none text-muted small">
                <i class="fas fa-arrow-left me-1"></i> {{ __('All orders') }}
            </a>
            <h3 class="mb-1 mt-1">
                {{ __('Order') }} #{{ $order->id }}
                <span class="badge {{ $statusClass }} align-middle fs-6">{{ $status }}</span>
            </h3>
            <p class="text-muted mb-0">{{ $order->orderId ?? '—' }}</p>
        </div>
        @if ($isPending)
            <form action="{{ route('external.buttonPayment.cancel', ['paymentApi' => $paymentApi, 'order' => $order->id]) }}"
                method="POST" onsubmit="return confirm('Are you sure you want to cancel this order?');">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger">
                    <i class="fas fa-times me-1"></i> {{ __('Cancel order') }}
                </button>
            </form>
        @endif
    </div>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <div class="text-uppercase small text-muted fw-semibold mb-2">{{ __('Payment link') }}</div>
            @if ($order->payment_url)
                <div class="input-group">
                    <input type="text" id="payment-link" class="form-control font-monospace" readonly
                        value="{{ $order->payment_url }}">
                    <button type="button" class="btn btn-outline-secondary" id="copy-payment-link">
                        <i class="fas fa-copy me-1"></i> {{ __('Copy') }}
                    </button>
                    <a href="{{ $order->payment_url }}" target="_blank" rel="noopener" class="btn btn-primary">
                        <i class="fas fa-external-link-alt me-1"></i> {{ __('Open') }}
                    </a>
                </div>
                @unless ($isPending)
                    <small class="text-muted d-block mt-2">
                        {{ __('This order is :status, so the link can no longer be used to pay.', ['status' => strtolower($status)]) }}
                    </small>
                @endunless
            @else
                <div class="text-muted">{{ __('No payment link was created for this order.') }}</div>
            @endif
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="mb-3">{{ __('Payment') }}</h5>
                    <dl class="row mb-0">
                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Amount') }}</dt>
                        <dd class="col-sm-7 fw-semibold">{{ $money($order->amount) }}</dd>

                        @if (filled($order->taxTotal) || filled($order->taxValue))
                            <dt class="col-sm-5 text-muted fw-normal">{{ __('Tax') }}</dt>
                            <dd class="col-sm-7">
                                {{ filled($order->taxTotal) ? $money($order->taxTotal) : '—' }}
                                @if (filled($order->taxValue))
                                    <small class="text-muted">({{ $order->taxValue }})</small>
                                @endif
                            </dd>
                        @endif

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Platform commission') }}</dt>
                        <dd class="col-sm-7">
                            {{ $money($order->platform_amount) }}
                            <small class="text-muted">({{ rtrim(rtrim(number_format((float) $order->platform_percentage, 2), '0'), '.') }}%)</small>
                        </dd>

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Payment method') }}</dt>
                        <dd class="col-sm-7 text-capitalize">{{ $order->payment_method ?? '—' }}</dd>

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Payment ID') }}</dt>
                        <dd class="col-sm-7 font-monospace text-break">{{ $order->payment_id ?? '—' }}</dd>

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Transaction ID') }}</dt>
                        <dd class="col-sm-7 font-monospace text-break">{{ is_string($order->response) && $order->response !== '' ? $order->response : '—' }}</dd>

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Created at') }}</dt>
                        <dd class="col-sm-7">{{ $order->created_at?->format('Y-m-d H:i') ?? '—' }}</dd>

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Paid at') }}</dt>
                        <dd class="col-sm-7 mb-0">{{ $order->paid_at?->format('Y-m-d H:i') ?? '—' }}</dd>
                    </dl>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="mb-3">{{ __('Customer') }}</h5>
                    <dl class="row mb-0">
                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Name') }}</dt>
                        <dd class="col-sm-7 fw-semibold">{{ $order->customer_name ?? '—' }}</dd>

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Email') }}</dt>
                        <dd class="col-sm-7 text-break">{{ $order->customer_email ?? '—' }}</dd>

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Phone') }}</dt>
                        <dd class="col-sm-7">{{ $order->customer_phone ?? '—' }}</dd>

                        @if (filled($order->customer_company))
                            <dt class="col-sm-5 text-muted fw-normal">{{ __('Company') }}</dt>
                            <dd class="col-sm-7">{{ $order->customer_company }}</dd>
                        @endif

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Address') }}</dt>
                        <dd class="col-sm-7">
                            {{ collect([$order->customer_address, $order->customer_post_code, $order->customer_country])->filter()->implode(', ') ?: '—' }}
                        </dd>

                        <dt class="col-sm-5 text-muted fw-normal">{{ __('Description') }}</dt>
                        <dd class="col-sm-7 mb-0">{{ $order->description ?? '—' }}</dd>
                    </dl>
                </div>
            </div>
        </div>
    </div>

    @push('scripts')
        <script>
            document.getElementById('copy-payment-link')?.addEventListener('click', async function() {
                const link = document.getElementById('payment-link')?.value?.trim();
                if (!link) {
                    return;
                }

                try {
                    await navigator.clipboard.writeText(link);
                    this.textContent = '{{ __('Copied!') }}';
                    setTimeout(() => {
                        this.innerHTML = '<i class="fas fa-copy me-1"></i> {{ __('Copy') }}';
                    }, 1500);
                } catch (error) {
                    prompt('{{ __('Copy this payment link:') }}', link);
                }
            });
        </script>
    @endpush
</x-dashboard.external>
