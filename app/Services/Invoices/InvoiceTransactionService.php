<?php

namespace App\Services\Invoices;

use App\Enums\Status;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Support\AppConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceTransactionService
{
    /**
     * Record an invoice transaction while serializing balance updates.
     *
     * @param  array{
     *     type: string,
     *     amount: float|int|string,
     *     occurred_at?: mixed,
     *     payment_method?: string|null,
     *     note?: string|null,
     *     reference_id?: string|null,
     *     created_by?: int|null
     * }  $attributes
     */
    public function record(Invoice $invoice, array $attributes, ?string $submissionKey = null): InvoiceTransaction
    {
        $amount = (float) $attributes['amount'];
        if (! is_finite($amount) || round($amount, $invoice->moneyPrecision()) !== $amount) {
            throw ValidationException::withMessages(['amount' => __('app.validation.payment_amount_precision')]);
        }

        return DB::transaction(function () use ($invoice, $attributes, $submissionKey): InvoiceTransaction {
            $lockedInvoice = Invoice::query()
                ->lockForUpdate()
                ->findOrFail($invoice->getKey());

            if ($submissionKey !== null) {
                $existing = $lockedInvoice->transactions()->where('submission_key', $submissionKey)->first();

                if ($existing !== null) {
                    $candidate = new InvoiceTransaction($attributes);
                    $fields = ['type', 'amount', 'payment_method', 'note', 'reference_id', 'created_by'];

                    foreach ($fields as $field) {
                        if ($existing->getAttribute($field) !== $candidate->getAttribute($field)) {
                            throw ValidationException::withMessages(['amount' => __('app.validation.payment_submission_conflict')]);
                        }
                    }

                    // An omitted timestamp uses the original server-assigned time on retry.
                    if (isset($attributes['occurred_at'])
                        && $existing->getRawOriginal('occurred_at') !== $candidate->getAttributes()['occurred_at']) {
                        throw ValidationException::withMessages(['amount' => __('app.validation.payment_submission_conflict')]);
                    }

                    return $existing;
                }
            }

            if ($attributes['type'] === 'payment' && in_array($lockedInvoice->status, [Status::Cancelled, Status::Refund], true)) {
                throw ValidationException::withMessages(['amount' => __('app.validation.payment_invoice_closed')]);
            }

            $attributes['amount'] = $this->validatedAmount($lockedInvoice, $attributes);
            $attributes['occurred_at'] ??= now()->timezone(AppConfig::timezone());
            $attributes['submission_key'] = $submissionKey;

            return $lockedInvoice->transactions()
                ->create($attributes)
                ->refresh();
        }, 3);
    }

    /** Serialize cancellation with payment collection on the same invoice. */
    public function cancelUnpaid(Invoice $invoice, array $attributes = []): bool
    {
        return DB::transaction(function () use ($invoice, $attributes): bool {
            $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->getKey());

            if ($lockedInvoice->transactions()->where('type', 'payment')->exists()) {
                return false;
            }

            $lockedInvoice->update([...$attributes, 'status' => Status::Cancelled]);
            $invoice->refresh();

            return true;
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

            $amount = max((float) ($lockedInvoice->paid_amount ?? 0), 0);

            if (
                $amount <= 0
                || in_array($lockedInvoice->status?->value, ['refund', 'cancelled'], true)
            ) {
                return null;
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

            $lockedTransaction->delete();
        }, 3);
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
                    'min' => 10 ** -$invoice->moneyPrecision(),
                    'max' => max($available, 0),
                ]),
            ]);
        }

        return $amount;
    }
}
