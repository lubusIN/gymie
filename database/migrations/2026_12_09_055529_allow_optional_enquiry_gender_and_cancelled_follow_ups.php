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
        Schema::table('enquiries', function (Blueprint $table): void {
            $table->enum('gender', ['male', 'female', 'other'])->nullable()->default(null)->change();
        });

        Schema::table('follow_ups', function (Blueprint $table): void {
            $table->enum('status', ['pending', 'done', 'cancelled'])->nullable()->default('pending')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Enquiry gender and follow-up status changes are forward-only.');
    }
};
