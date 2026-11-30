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
        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_merchant_connection_id')
                ->constrained('payment_merchant_connections')
                ->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('provider_account_id');
            $table->string('mode', 10);
            $table->string('provider_event_id');
            $table->string('event_type');
            $table->char('payload_hash', 64);
            $table->longText('payload');
            $table->text('payload_reference')->nullable();
            $table->string('processing_status', 30)->default('received');
            $table->unsignedSmallInteger('processing_attempts')->default(0);
            $table->timestamp('received_at');
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestamps();

            $table->unique(
                ['provider', 'provider_account_id', 'mode', 'provider_event_id'],
                'payment_webhook_delivery_unique',
            );
            $table->index(
                ['processing_status', 'next_retry_at'],
                'payment_webhook_retry_index',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
    }
};
