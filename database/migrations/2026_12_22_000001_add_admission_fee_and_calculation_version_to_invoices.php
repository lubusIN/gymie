<?php

use App\Support\Billing\InvoiceCalculator;
use BezhanSalleh\FilamentShield\Support\Utils;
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
        Schema::table('invoices', function (Blueprint $table): void {
            $table->unsignedTinyInteger('calculation_version')
                ->default(InvoiceCalculator::CALCULATION_VERSION_LEGACY)
                ->after('currency');
            $table->decimal('configured_admission_fee', 14, 4)
                ->default(0)
                ->after('subscription_fee');
            $table->decimal('admission_fee', 14, 4)
                ->default(0)
                ->after('configured_admission_fee');
            $table->foreignId('admission_fee_adjusted_by')
                ->nullable()
                ->after('admission_fee')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('admission_fee_adjusted_at')
                ->nullable()
                ->after('admission_fee_adjusted_by');
            $table->text('admission_fee_adjustment_reason')
                ->nullable()
                ->after('admission_fee_adjusted_at');
        });

        $permissionModel = Utils::getPermissionModel();
        $permissionModel::firstOrCreate([
            'name' => 'Adjust:AdmissionFee',
            'guard_name' => 'web',
        ]);

        $roleModel = Utils::getRoleModel();
        $superAdmin = $roleModel::where('name', config('filament-shield.super_admin.name', 'super_admin'))->first();
        if ($superAdmin) {
            $superAdmin->givePermissionTo('Adjust:AdmissionFee');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('admission_fee_adjusted_by');
            $table->dropColumn([
                'calculation_version',
                'configured_admission_fee',
                'admission_fee',
                'admission_fee_adjusted_at',
                'admission_fee_adjustment_reason',
            ]);
        });

        $permissionModel = Utils::getPermissionModel();
        $permissionModel::where('name', 'Adjust:AdmissionFee')->where('guard_name', 'web')->delete();
    }
};
