<?php

namespace App\Services\Payments;

use App\Enums\Status;
use App\Models\Invoice;
use App\Models\PaymentAllocation;
use App\Models\PaymentFulfillment;
use App\Models\Subscription;
use App\Support\AppConfig;
use App\Support\Payments\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SubscriptionPaymentFulfillmentService
{
    /** Activate a pending membership only after its invoice is fully funded. */
    public function fulfill(PaymentAllocation $allocation): ?PaymentFulfillment
    {
        return DB::transaction(function () use ($allocation): ?PaymentFulfillment {
            $allocation->loadMissing(['invoice.subscription', 'payment']);
            $invoice = Invoice::query()->lockForUpdate()->find($allocation->invoice_id);
            $subscription = $invoice?->subscription;

            if ($invoice === null || $subscription === null) {
                return null;
            }

            $dueMinor = Money::fromDecimal(
                (string) ($invoice->due_amount ?? '0'),
                $allocation->payment->currency,
            )->minorAmount;

            if ($dueMinor > 0) {
                return null;
            }

            $fulfillment = PaymentFulfillment::query()->firstOrCreate(
                [
                    'payment_allocation_id' => $allocation->getKey(),
                    'type' => 'activate_subscription',
                ],
                [
                    'subscription_id' => $subscription->getKey(),
                    'idempotency_key' => 'subscription:'.$subscription->getKey().':invoice:'.$invoice->getKey(),
                    'status' => 'ready',
                    'attempts' => 0,
                    'available_at' => now(),
                ],
            );

            if ($fulfillment->status === 'completed') {
                return $fulfillment;
            }

            $this->activatePendingMembership($invoice);

            $fulfillment->update([
                'status' => 'completed',
                'attempts' => $fulfillment->attempts + 1,
                'completed_at' => now(),
                'last_error_code' => null,
            ]);

            return $fulfillment;
        }, 3);
    }

    /** Activate a fully paid membership while the caller holds the invoice lock. */
    public function activatePendingMembership(Invoice $invoice): void
    {
        if ((float) $invoice->due_amount > 0 || $invoice->status !== Status::Paid || $invoice->trashed()) {
            return;
        }

        $subscription = $invoice->subscription()->lockForUpdate()->first();

        if ($subscription?->status === Status::Pending) {
            $subscription->update(['status' => $this->paidStatus($subscription)]);
        }
    }

    private function paidStatus(Subscription $subscription): string
    {
        $today = Carbon::today(AppConfig::timezone());

        if ($subscription->end_date?->lt($today)) {
            return 'expired';
        }

        if ($subscription->start_date?->gt($today)) {
            return 'upcoming';
        }

        return 'ongoing';
    }
}
