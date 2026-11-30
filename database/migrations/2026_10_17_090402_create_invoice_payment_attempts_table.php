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
        Schema::create('invoice_payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('payment_intent_id')
                ->constrained('payment_intents')
                ->restrictOnDelete();
            $table->foreignId('payment_merchant_connection_id')
                ->constrained('payment_merchant_connections')
                ->restrictOnDelete();
            $table->foreignId('invoice_id')
                ->constrained('invoices')
                ->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('provider_account_id');
            $table->string('mode', 10);
            $table->string('status', 30)->default('pending');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->unsignedSmallInteger('attempt_number')->default(1);
            $table->string('provider_request_key')->unique();
            $table->string('provider_reference')->nullable();
            $table->string('provider_payment_reference')->nullable();
            $table->unsignedBigInteger('received_amount_minor')->nullable();
            $table->char('received_currency', 3)->nullable();
            $table->text('checkout_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('provider_event_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->string('failure_reason')->nullable();
            $table->string('error_code')->nullable();
            $table->string('error_category')->nullable();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
            $table->index(['provider', 'status']);
            $table->index(['status', 'expires_at']);
            $table->unique(
                ['payment_intent_id', 'attempt_number'],
                'payment_attempt_sequence_unique',
            );
            $table->unique(
                ['provider', 'provider_account_id', 'mode', 'provider_reference'],
                'payment_attempt_provider_object_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_payment_attempts');
    }
};
