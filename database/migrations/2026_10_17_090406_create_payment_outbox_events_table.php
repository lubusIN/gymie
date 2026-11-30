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
        Schema::create('payment_outbox_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_type');
            $table->string('aggregate_type');
            $table->unsignedBigInteger('aggregate_id');
            $table->string('idempotency_key')->unique();
            $table->json('payload');
            $table->string('state', 30)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->foreignId('last_retried_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_retried_at')->nullable();
            $table->timestamps();

            $table->index(['state', 'available_at'], 'payment_outbox_ready_index');
            $table->index(['aggregate_type', 'aggregate_id'], 'payment_outbox_aggregate_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_outbox_events');
    }
};
