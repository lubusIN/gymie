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
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->foreignId('payment_allocation_id')
                ->nullable()
                ->constrained('payment_allocations')
                ->restrictOnDelete();
            $table->foreignId('payment_reconciliation_exception_id')
                ->nullable()
                ->constrained('payment_reconciliation_exceptions', indexName: 'pay_refund_reconciliation_fk')
                ->restrictOnDelete();
            $table->foreignId('payment_merchant_connection_id')
                ->constrained('payment_merchant_connections')
                ->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('provider_account_id');
            $table->string('mode', 10);
            $table->string('provider_refund_id')->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 30)->default('pending');
            $table->uuid('idempotency_key')->unique();
            $table->text('reason')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('failure_code')->nullable();
            $table->timestamp('provider_event_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['provider', 'provider_account_id', 'mode', 'provider_refund_id'],
                'payment_refund_provider_unique',
            );
            $table->index(['payment_id', 'status'], 'payment_refund_payment_status_index');
            $table->index(
                ['payment_allocation_id', 'status'],
                'payment_refund_allocation_status_index',
            );
            $table->index(['invoice_id', 'created_at'], 'payment_refund_invoice_created_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
