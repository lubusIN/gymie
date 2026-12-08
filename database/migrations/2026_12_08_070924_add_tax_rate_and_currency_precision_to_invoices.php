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
        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('tax_rate', 12, 6)->nullable();
            $table->string('currency', 3)->nullable();
            $table->decimal('tax', 14, 4)->nullable()->change();
            $table->decimal('discount_amount', 14, 4)->nullable()->change();
            foreach (['paid_amount', 'total_amount', 'due_amount', 'subscription_fee'] as $column) {
                $table->decimal($column, 14, 4)->default(0)->change();
            }
        });

        Schema::table('invoice_transactions', function (Blueprint $table) {
            $table->decimal('amount', 14, 4)->default(0)->change();
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->decimal('amount', 14, 4)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Rolling back would discard invoice tax rates and monetary precision. Use a forward migration.');
    }
};
