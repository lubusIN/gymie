<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('payment_reconciliation_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_merchant_connection_id')
                ->constrained('payment_merchant_connections', indexName: 'pay_recon_merchant_fk')
                ->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $table->foreignId('invoice_payment_attempt_id')
                ->nullable()
                ->constrained('invoice_payment_attempts', indexName: 'pay_recon_attempt_fk')
                ->restrictOnDelete();
            $table->foreignId('payment_webhook_event_id')
                ->nullable()
                ->constrained('payment_webhook_events', indexName: 'pay_recon_webhook_fk')
                ->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->string('reason_code');
            $table->string('status', 30)->default('open');
            $table->json('evidence')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'payment_reconciliation_status_index');
            $table->unique(
                ['payment_webhook_event_id', 'reason_code'],
                'pay_recon_webhook_reason_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliation_exceptions');
    }
};
