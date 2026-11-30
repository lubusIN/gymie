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
        Schema::create('payment_fulfillments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_allocation_id')
                ->constrained('payment_allocations')
                ->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->string('type', 50);
            $table->string('idempotency_key')->unique();
            $table->string('status', 30)->default('ready');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestamps();

            $table->index(['status', 'available_at'], 'payment_fulfillment_ready_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_fulfillments');
    }
};
