<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">

        <title>{{ __('app.online_payments.pay_invoice') }} · {{ $gymName }}</title>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>

    <body class="min-h-screen bg-gray-50 font-sans text-gray-950 antialiased dark:bg-gray-950 dark:text-white">
        <main class="mx-auto flex min-h-screen w-full max-w-lg items-center px-5 py-10">
            <section class="w-full rounded-3xl bg-white p-6 shadow-xl shadow-gray-950/5 ring-1 ring-gray-950/5 sm:p-8 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex flex-col gap-7">
                    <header class="flex flex-col items-center gap-4 text-center">
                        <div class="flex size-14 items-center justify-center rounded-2xl bg-gymie-600 text-white shadow-lg shadow-gymie-600/20">
                            <svg class="size-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.189 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6H2.25m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125V15.75m0 0H21a.75.75 0 0 0-.75.75v.75m1.5-1.5h-.375A1.125 1.125 0 0 0 20.25 16.875v.375m0 0H3.75m0 0v-.75a.75.75 0 0 0-.75-.75h-.75m1.5 1.5H3.375A1.125 1.125 0 0 1 2.25 16.125V15.75M15 11.25a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                            </svg>
                        </div>

                        <div class="flex flex-col gap-1.5">
                            <p class="text-sm font-medium text-gymie-700 dark:text-gymie-200">{{ $gymName }}</p>
                            <h1 class="text-2xl font-semibold tracking-tight">{{ __('app.online_payments.pay_invoice') }}</h1>
                            <p class="text-sm leading-6 text-gray-600 dark:text-gray-300">
                                {{ __('app.online_payments.razorpay_checkout_description') }}
                            </p>
                        </div>
                    </header>

                    <dl class="divide-y divide-gray-100 rounded-2xl bg-gray-50 px-5 ring-1 ring-gray-950/5 dark:divide-white/10 dark:bg-gray-950/50 dark:ring-white/10">
                        <div class="flex items-center justify-between gap-4 py-4">
                            <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('app.fields.invoice_number') }}</dt>
                            <dd class="text-sm font-medium">{{ $invoice->number }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-4 py-4">
                            <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('app.fields.member') }}</dt>
                            <dd class="text-right text-sm font-medium">{{ $member?->name ?? __('app.placeholders.na') }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-4 py-4">
                            <dt class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('app.fields.due_amount') }}</dt>
                            <dd class="text-xl font-semibold text-gymie-700 dark:text-gymie-200">{{ \App\Helpers\Helpers::formatCurrency($attempt->amount) }}</dd>
                        </div>
                    </dl>

                    <p id="checkout-error" class="hidden rounded-2xl bg-red-50 px-4 py-3 text-sm font-medium text-red-700 ring-1 ring-red-600/15 dark:bg-red-950/40 dark:text-red-200 dark:ring-red-400/20" role="alert"></p>

                    <button id="open-razorpay" type="button" class="inline-flex h-12 w-full items-center justify-center rounded-xl bg-gymie-600 px-5 text-sm font-semibold text-white shadow-lg shadow-gymie-600/20 transition hover:bg-gymie-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gymie-600 active:bg-gymie-800 disabled:cursor-wait disabled:opacity-70">
                        {{ __('app.online_payments.continue_to_razorpay') }}
                    </button>

                    <p class="text-center text-xs leading-5 text-gray-500 dark:text-gray-400">
                        {{ __('app.online_payments.provider_security_note') }}
                    </p>
                </div>
            </section>
        </main>

        <form id="razorpay-callback" method="POST" action="{{ $callbackUrl }}" class="hidden">
            @csrf
            <input type="hidden" name="razorpay_payment_id">
            <input type="hidden" name="razorpay_order_id">
            <input type="hidden" name="razorpay_signature">
        </form>

        <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
        <script>
            (() => {
                const button = document.getElementById('open-razorpay');
                const form = document.getElementById('razorpay-callback');
                const error = document.getElementById('checkout-error');
                let checkout = null;

                const showError = (message) => {
                    error.textContent = message;
                    error.classList.remove('hidden');
                    button.disabled = false;
                    button.textContent = @js(__('app.online_payments.continue_to_razorpay'));
                };

                const openCheckout = () => {
                    if (typeof window.Razorpay !== 'function') {
                        showError(@js(__('app.online_payments.unavailable')));

                        return;
                    }

                    button.disabled = true;
                    button.textContent = @js(__('app.online_payments.opening_checkout'));

                    checkout ??= new window.Razorpay({
                        key: @js($keyId),
                        amount: @js($amountMinor),
                        currency: @js($attempt->currency),
                        name: @js($gymName),
                        description: @js(__('app.online_payments.invoice_description', ['number' => $invoice->number])),
                        order_id: @js($attempt->provider_reference),
                        prefill: {
                            name: @js($member?->name),
                            email: @js($member?->email),
                            contact: @js($member?->contact),
                        },
                        theme: { color: '#0f766e' },
                        handler(response) {
                            form.elements.razorpay_payment_id.value = response.razorpay_payment_id || '';
                            form.elements.razorpay_order_id.value = response.razorpay_order_id || '';
                            form.elements.razorpay_signature.value = response.razorpay_signature || '';
                            form.submit();
                        },
                        modal: {
                            ondismiss() {
                                window.location.assign(@js($cancelUrl));
                            },
                        },
                    });

                    checkout.on('payment.failed', () => {
                        window.location.assign(@js($failedUrl));
                    });
                    checkout.open();
                };

                button.addEventListener('click', openCheckout);
                window.addEventListener('load', openCheckout, { once: true });
            })();
        </script>
    </body>
</html>
