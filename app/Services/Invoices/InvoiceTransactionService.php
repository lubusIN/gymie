<?php

namespace App\Services\Invoices;

use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\PaymentRefund;
use App\Services\Payments\SubscriptionPaymentFulfillmentService;
use App\Support\Billing\PaymentMethod;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceTransactionService
{
    public function __construct(private readonly SubscriptionPaymentFulfillmentService $fulfillments) {}

    /**
     * Record an invoice transaction while serializing balance updates.
     *
     * @param  array{
     *     type: string,
     *     amount: float|int|string,
     *     occurred_at: mixed,
     *     payment_method?: string|null,
     *     note?: string|null,
     *     reference_id?: string|null,
     *     created_by?: int|null
     * }  $attributes
     */
    public function record(Invoice $invoice, array $attributes): InvoiceTransaction
    {
        return DB::transaction(function () use ($invoice, $attributes): InvoiceTransaction {
            $lockedInvoice = Invoice::query()
                ->lockForUpdate()
                ->findOrFail($invoice->getKey());

            $reference = strtolower(trim((string) ($attributes['reference_id'] ?? '')));

            if (PaymentMethod::isProvider($attributes['payment_method'] ?? null)
                || str_starts_with($reference, 'stripe:')
                || str_starts_with($reference, 'razorpay:')
                || ($attributes['type'] === 'refund' && $this->hasProviderPayment($lockedInvoice))) {
                throw ValidationException::withMessages([
                    'payment_id' => __('app.payments.provider_transaction_protected'),
                ]);
            }

            $attributes['amount'] = $this->validatedAmount($lockedInvoice, $attributes);

            $transaction = $lockedInvoice->transactions()
                ->create($attributes)
                ->refresh();

            if ($transaction->type === 'payment') {
                $this->fulfillments->activatePendingMembership($lockedInvoice->refresh());
            }

            return $transaction;
        }, 3);
    }

    /** Mirror a confirmed gateway refund on its original invoice. */
    public function recordProviderRefund(PaymentRefund $refund, array $attributes): InvoiceTransaction
    {
        return DB::transaction(function () use ($refund, $attributes): InvoiceTransaction {
            $invoice = Invoice::query()->withTrashed()->lockForUpdate()->findOrFail($refund->invoice_id);

            return $invoice->transactions()->firstOrCreate(
                ['reference_id' => $attributes['reference_id']],
                $attributes,
            );
        }, 3);
    }

    /**
     * Record a verified gateway payment once, using its provider reference for idempotency.
     *
     * Provider payments are allowed to exceed the invoice's current due amount because the
     * balance may have changed while the member was completing a hosted checkout. The full
     * received amount remains visible in the ledger and can be refunded accurately.
     *
     * @param  array{
     *     amount: float|int|string,
     *     occurred_at: mixed,
     *     payment_method: string,
     *     reference_id: string,
     *     note?: string|null
     * }  $attributes
     */
    public function recordProviderPayment(Invoice $invoice, array $attributes): InvoiceTransaction
    {
        return DB::transaction(function () use ($invoice, $attributes): InvoiceTransaction {
            $lockedInvoice = Invoice::query()
                ->lockForUpdate()
                ->findOrFail($invoice->getKey());
            $referenceId = trim($attributes['reference_id']);
            $amount = (float) $attributes['amount'];

            if ($referenceId === '' || $amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('validation.min.numeric', [
                        'attribute' => 'amount',
                        'min' => 0.01,
                    ]),
                ]);
            }

            $existing = $lockedInvoice->transactions()
                ->where('reference_id', $referenceId)
                ->first();

            if ($existing) {
                return $existing;
            }

            return $lockedInvoice->transactions()
                ->create([
                    ...$attributes,
                    'type' => 'payment',
                    'amount' => $amount,
                    'created_by' => null,
                ])
                ->refresh();
        }, 3);
    }

    /**
     * Refund the current paid balance, returning null when it is no longer refundable.
     *
     * @param  array{
     *     occurred_at: mixed,
     *     note?: string|null,
     *     created_by?: int|null
     * }  $attributes
     */
    public function refundPaidBalance(Invoice $invoice, array $attributes): ?InvoiceTransaction
    {
        return DB::transaction(function () use ($invoice, $attributes): ?InvoiceTransaction {
            $lockedInvoice = Invoice::query()
                ->lockForUpdate()
                ->findOrFail($invoice->getKey());

            $paymentsTotal = (float) $lockedInvoice->transactions()
                ->where('type', 'payment')
                ->sum('amount');
            $refundsTotal = (float) $lockedInvoice->transactions()
                ->where('type', 'refund')
                ->sum('amount');
            $amount = max($paymentsTotal - $refundsTotal, 0);

            if (
                $amount <= 0
                || in_array($lockedInvoice->status?->value, ['refund', 'cancelled'], true)
            ) {
                return null;
            }

            if ($this->hasProviderPayment($lockedInvoice)) {
                throw ValidationException::withMessages([
                    'payment_id' => __('app.payments.provider_refund_required'),
                ]);
            }

            return $lockedInvoice->transactions()
                ->create([
                    ...$attributes,
                    'type' => 'refund',
                    'amount' => $amount,
                ])
                ->refresh();
        }, 3);
    }

    /**
     * Delete an invoice transaction while serializing balance updates.
     */
    public function delete(Invoice $invoice, InvoiceTransaction $transaction): void
    {
        DB::transaction(function () use ($invoice, $transaction): void {
            $lockedInvoice = Invoice::query()
                ->lockForUpdate()
                ->findOrFail($invoice->getKey());

            $lockedTransaction = $lockedInvoice->transactions()
                ->findOrFail($transaction->getKey());

            if (PaymentMethod::isProvider($lockedTransaction->payment_method)
                || str_starts_with((string) $lockedTransaction->reference_id, 'stripe:')
                || str_starts_with((string) $lockedTransaction->reference_id, 'razorpay:')) {
                throw ValidationException::withMessages([
                    'payment_id' => __('app.payments.provider_transaction_protected'),
                ]);
            }

            $lockedTransaction->delete();
        }, 3);
    }

    private function hasProviderPayment(Invoice $invoice): bool
    {
        return $invoice->paymentAllocations()->exists() || $invoice->transactions()
            ->where('type', 'payment')
            ->whereIn('payment_method', PaymentMethod::providers())
            ->exists();
    }

    /**
     * @param  array{type: string, amount: float|int|string}  $attributes
     */
    private function validatedAmount(Invoice $invoice, array $attributes): float
    {
        $amount = (float) $attributes['amount'];
        $available = $attributes['type'] === 'refund'
            ? (float) ($invoice->paid_amount ?? 0)
            : (float) ($invoice->due_amount ?? 0);

        if ($amount <= 0 || $amount > $available) {
            throw ValidationException::withMessages([
                'amount' => __('validation.between.numeric', [
                    'attribute' => 'amount',
                    'min' => 0.01,
                    'max' => max($available, 0),
                ]),
            ]);
        }

        return $amount;
    }
}
