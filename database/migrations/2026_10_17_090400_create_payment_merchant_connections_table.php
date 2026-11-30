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
        Schema::create('payment_merchant_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('billing_context', 40)->default('gym_member');
            $table->string('provider', 30);
            $table->string('provider_account_id');
            $table->string('mode', 10);
            $table->string('status', 30)->default('active');
            $table->json('capabilities')->nullable();
            $table->string('credential_reference')->nullable();
            $table->string('webhook_secret_reference')->nullable();
            $table->unsignedInteger('credentials_version')->default(1);
            $table->timestamp('last_validated_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['billing_context', 'provider', 'provider_account_id', 'mode'],
                'payment_merchant_identity_unique',
            );
            $table->index(['provider', 'mode', 'status'], 'payment_merchant_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_merchant_connections');
    }
};
