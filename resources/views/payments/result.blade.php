<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">

        <title>{{ __('app.online_payments.payment_status') }} · {{ $gymName }}</title>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>

    @php
        $isPaid = ! $fullyRefunded && $attempt->status === \App\Models\InvoicePaymentAttempt::StatusPaid;
        $isReview = $attempt->status === \App\Models\InvoicePaymentAttempt::StatusReview;
        $isFailed = $attempt->status === \App\Models\InvoicePaymentAttempt::StatusFailed;
        $isExpired = $attempt->status === \App\Models\InvoicePaymentAttempt::StatusExpired;
        $isRefunded = $fullyRefunded;
        $isTerminal = $isPaid || $isReview || $isFailed || $isExpired || $isRefunded;
        $heading = match (true) {
            $isRefunded => __('app.online_payments.refunded_heading'),
            $isPaid => __('app.online_payments.paid_heading'),
            $isReview => __('app.online_payments.review_heading'),
            $isExpired => __('app.online_payments.expired_heading'),
            $isFailed => __('app.online_payments.failed_heading'),
            $wasCancelled => __('app.online_payments.cancelled_heading'),
            $confirmationDelayed => __('app.online_payments.delayed_heading'),
            default => __('app.online_payments.processing_heading'),
        };
        $description = match (true) {
            $isRefunded => __('app.online_payments.refunded_description'),
            $isPaid => __('app.online_payments.paid_description'),
            $isReview => __('app.online_payments.review_description'),
            $isExpired => __('app.online_payments.expired_description'),
            $isFailed => __('app.online_payments.failed_description'),
            $wasCancelled => __('app.online_payments.cancelled_description'),
            $confirmationDelayed => __('app.online_payments.delayed_description'),
            default => __('app.online_payments.processing_description'),
        };
    @endphp

    <body class="min-h-screen bg-gray-50 font-sans text-gray-950 antialiased dark:bg-gray-950 dark:text-white">
        <main class="mx-auto flex min-h-screen w-full max-w-md items-center px-5 py-10">
            <section class="w-full rounded-3xl bg-white p-6 text-center shadow-xl shadow-gray-950/5 ring-1 ring-gray-950/5 sm:p-8 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex flex-col items-center gap-6">
                    <div @class([
                        'flex size-14 items-center justify-center rounded-2xl text-white',
                        'bg-emerald-600' => $isPaid,
                        'bg-red-600' => $isFailed || $isExpired,
                        'bg-amber-500' => $wasCancelled || $isReview,
                        'bg-gymie-600' => ! $isPaid && ! $isFailed && ! $isExpired && ! $wasCancelled && ! $isReview,
                    ])>
                        <svg class="size-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                        </svg>
                    </div>

                    <div class="flex flex-col gap-2">
                        <p class="text-sm font-medium text-gymie-700 dark:text-gymie-200">{{ $gymName }}</p>
                        <h1 class="text-2xl font-semibold tracking-tight">{{ $heading }}</h1>
                        <p class="text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $description }}</p>
                    </div>

                    <div class="w-full rounded-2xl bg-gray-50 px-5 py-4 ring-1 ring-gray-950/5 dark:bg-gray-950/50 dark:ring-white/10">
                        <dl class="flex flex-col gap-4">
                            <div class="flex flex-col gap-1">
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('app.fields.invoice_number') }}</dt>
                                <dd class="text-base font-semibold">{{ $invoiceNumber }}</dd>
                            </div>
                            <div class="flex flex-col gap-1 border-t border-gray-200 pt-4 dark:border-white/10">
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('app.online_payments.support_reference') }}</dt>
                                <dd class="break-all font-mono text-xs text-gray-700 dark:text-gray-200">{{ $attempt->public_id }}</dd>
                            </div>
                        </dl>
                    </div>

                    @if (! $isTerminal)
                        <button type="button" onclick="window.location.reload()" class="inline-flex h-11 w-full items-center justify-center rounded-xl bg-gymie-600 px-5 text-sm font-semibold text-white transition hover:bg-gymie-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gymie-600 active:bg-gymie-800">
                            {{ __('app.online_payments.check_status') }}
                        </button>
                    @endif
                </div>
            </section>
        </main>

        @if (! $isTerminal && ! $wasCancelled && ! $confirmationDelayed)
            <script>
                const refreshKey = `gymie-payment-status-${@js($attempt->public_id)}`;
                const refreshCount = Number(window.sessionStorage.getItem(refreshKey) ?? 0);

                if (refreshCount < 8) {
                    window.sessionStorage.setItem(refreshKey, String(refreshCount + 1));
                    window.setTimeout(() => window.location.reload(), 8000);
                }
            </script>
        @endif
    </body>
</html>
