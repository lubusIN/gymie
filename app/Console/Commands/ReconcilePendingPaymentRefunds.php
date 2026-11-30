<?php

namespace App\Console\Commands;

use App\Models\PaymentRefund;
use App\Services\Payments\OnlinePaymentConfiguration;
use App\Services\Payments\ProviderRefundService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('gymie:payment-refunds:reconcile')]
#[Description('Reconcile provider refunds awaiting final confirmation')]
class ReconcilePendingPaymentRefunds extends Command
{
    public function handle(
        OnlinePaymentConfiguration $configuration,
        ProviderRefundService $refunds,
    ): int {
        $checkedCount = 0;
        $failureCount = 0;

        PaymentRefund::query()
            ->where('status', PaymentRefund::StatusPending)
            ->where(fn ($query) => $query->whereNull('submitted_at')
                ->orWhere('submitted_at', '<=', now()->subMinutes(2)))
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->orderBy('id')
            ->chunkById(100, function ($pendingRefunds) use (
                $configuration,
                $refunds,
                &$checkedCount,
                &$failureCount,
            ): void {
                foreach ($pendingRefunds as $refund) {
                    if (! $configuration->isProviderConfigured($refund->provider)) {
                        continue;
                    }

                    try {
                        $reconciled = $refunds->reconcile($refund);

                        if ($reconciled->status === PaymentRefund::StatusPending) {
                            $reconciled->touchQuietly();
                        }

                        $checkedCount++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $refund->touchQuietly();
                        $failureCount++;
                    }
                }
            });

        $this->info("{$checkedCount} pending refund(s) checked.");

        if ($failureCount > 0) {
            $this->warn("{$failureCount} refund(s) could not be checked and will be retried.");
        }

        return $failureCount === 0 ? self::SUCCESS : self::FAILURE;
    }
}
