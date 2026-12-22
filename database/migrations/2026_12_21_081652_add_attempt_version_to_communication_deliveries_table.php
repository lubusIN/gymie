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
        Schema::table('communication_deliveries', function (Blueprint $table): void {
            $table->unsignedInteger('attempt_version')->default(1)->after('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('communication_deliveries', function (Blueprint $table): void {
            $table->dropColumn('attempt_version');
        });
    }
};
