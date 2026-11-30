<?php

namespace App\Console\Commands;

use App\Models\InvoicePaymentAttempt;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gymie:payment-attempts:expire')]
#[Description('Expire pending invoice payment attempts whose checkout window has elapsed')]
class ExpireInvoicePaymentAttempts extends Command
{
    public function handle(): int
    {
        $expiredCount = InvoicePaymentAttempt::query()
            ->where('status', InvoicePaymentAttempt::StatusPending)
            ->whereNull('completed_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where(function ($query): void {
                $query->where('provider', '!=', 'stripe')
                    ->orWhereNull('provider_reference');
            })
            ->update([
                'status' => InvoicePaymentAttempt::StatusExpired,
                'failed_at' => now(),
                'failure_reason' => 'checkout_session_expired',
            ]);

        $this->info("{$expiredCount} payment attempt(s) expired.");

        return self::SUCCESS;
    }
}
