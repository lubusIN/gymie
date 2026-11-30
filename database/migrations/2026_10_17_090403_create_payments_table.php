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
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('invoice_payment_attempt_id')
                ->constrained('invoice_payment_attempts')
                ->restrictOnDelete();
            $table->foreignId('payment_merchant_connection_id')
                ->constrained('payment_merchant_connections')
                ->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('provider_account_id');
            $table->string('mode', 10);
            $table->string('provider_payment_id');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 30)->default('captured');
            $table->string('payment_method_category')->nullable();
            $table->string('provider_reference')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();

            $table->unique(
                ['provider', 'provider_account_id', 'mode', 'provider_payment_id'],
                'payment_provider_capture_unique',
            );
            $table->index(['status', 'captured_at'], 'payment_status_capture_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
