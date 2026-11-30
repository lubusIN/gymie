<?php

namespace App\Console\Commands;

use App\Models\InvoicePaymentAttempt;
use App\Services\Payments\InvoiceWebhookService;
use App\Services\Payments\MerchantConnectionResolver;
use App\Services\Payments\OnlinePaymentConfiguration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

#[Signature('gymie:payment-attempts:reconcile')]
#[Description('Reconcile online payment attempts whose provider response was uncertain')]
class ReconcileUncertainPaymentAttempts extends Command
{
    public function handle(
        OnlinePaymentConfiguration $configuration,
        MerchantConnectionResolver $connections,
        InvoiceWebhookService $webhooks,
    ): int {
        $reconciledCount = 0;
        $failureCount = 0;

        foreach (['stripe', 'razorpay'] as $provider) {
            if (! $configuration->isProviderConfigured($provider)) {
                continue;
            }

            $connection = $connections->resolve($provider);

            InvoicePaymentAttempt::query()
                ->where('payment_merchant_connection_id', $connection->getKey())
                ->where('provider', $provider)
                ->whereNull('completed_at')
                ->where(function (Builder $query) use ($provider): void {
                    $query->where(function (Builder $activeQuery): void {
                        $activeQuery->whereIn('status', [
                            InvoicePaymentAttempt::StatusPending,
                            InvoicePaymentAttempt::StatusProcessing,
                        ])->whereHas('paymentIntent', function (Builder $intentQuery): void {
                            $intentQuery->whereNull('last_status_checked_at')
                                ->orWhere('last_status_checked_at', '<=', now()->subMinutes(5));
                        });
                    });

                    if ($provider === 'razorpay') {
                        $query->orWhere(function (Builder $expiredQuery): void {
                            $expiredQuery
                                ->where('status', InvoicePaymentAttempt::StatusExpired)
                                ->where('updated_at', '>=', now()->subDays(7))
                                ->whereHas('paymentIntent', function (Builder $intentQuery): void {
                                    $intentQuery->whereNull('last_status_checked_at')
                                        ->orWhere('last_status_checked_at', '<=', now()->subHours(6));
                                });
                        });
                    }
                })
                ->where(function (Builder $query) use ($provider): void {
                    $query->whereNotNull('provider_reference')
                        ->orWhereNotNull('provider_payment_reference');

                    if ($provider === 'razorpay') {
                        $query->orWhere('status', InvoicePaymentAttempt::StatusProcessing);
                    }
                })
                ->orderBy('id')
                ->chunkById(100, function ($attempts) use (
                    $provider,
                    $webhooks,
                    &$reconciledCount,
                    &$failureCount,
                ): void {
                    foreach ($attempts as $attempt) {
                        try {
                            match ($provider) {
                                'stripe' => $webhooks->reconcileStripeAttempt($attempt),
                                'razorpay' => $webhooks->reconcileRazorpayAttempt($attempt),
                            };
                            $reconciledCount++;
                        } catch (Throwable $exception) {
                            report($exception);
                            $failureCount++;
                        }
                    }
                });
        }

        $this->info("{$reconciledCount} uncertain payment attempt(s) checked.");

        if ($failureCount > 0) {
            $this->warn("{$failureCount} payment attempt(s) could not be checked and will be retried.");
        }

        return $failureCount === 0 ? self::SUCCESS : self::FAILURE;
    }
}
