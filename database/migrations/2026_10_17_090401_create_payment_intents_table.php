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
        Schema::create('payment_intents', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('payment_merchant_connection_id')
                ->constrained('payment_merchant_connections')
                ->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->char('invoice_snapshot_hash', 64);
            $table->string('idempotency_key');
            $table->string('checkout_scope', 50)->default('invoice');
            $table->string('status', 30)->default('created');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_status_checked_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['payment_merchant_connection_id', 'checkout_scope', 'idempotency_key'],
                'payment_intent_idempotency_unique',
            );
            $table->index(['invoice_id', 'status'], 'payment_intent_invoice_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_intents');
    }
};
