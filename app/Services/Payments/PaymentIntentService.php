<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentIntent;
use App\Models\PaymentMerchantConnection;
use App\Support\Payments\Money;
use DateTimeInterface;

final class PaymentIntentService
{
    /** Resolve the logical collection request represented by this invoice balance. */
    public function resolve(
        Invoice $invoice,
        PaymentMerchantConnection $connection,
        Money $amount,
        DateTimeInterface $expiresAt,
    ): PaymentIntent {
        $snapshotHash = hash('sha256', implode('|', [
            (string) $invoice->getKey(),
            (string) $invoice->number,
            $amount->currency,
            (string) $amount->minorAmount,
        ]));
        $idempotencyKey = hash('sha256', implode('|', [
            'invoice',
            (string) $invoice->getKey(),
            $snapshotHash,
        ]));

        $intent = PaymentIntent::query()->firstOrCreate(
            [
                'payment_merchant_connection_id' => $connection->getKey(),
                'checkout_scope' => 'invoice',
                'idempotency_key' => $idempotencyKey,
            ],
            [
                'invoice_id' => $invoice->getKey(),
                'amount_minor' => $amount->minorAmount,
                'currency' => $amount->currency,
                'invoice_snapshot_hash' => $snapshotHash,
                'status' => 'created',
                'expires_at' => $expiresAt,
            ],
        );

        if ($intent->expires_at === null || $intent->expires_at->lt($expiresAt)) {
            $intent->update(['expires_at' => $expiresAt]);
        }

        return $intent;
    }
}
