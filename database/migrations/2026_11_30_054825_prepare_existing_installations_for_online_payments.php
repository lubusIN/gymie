<?php

use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->enum('status', ['upcoming', 'ongoing', 'expiring', 'expired', 'renewed', 'pending'])
                ->default('ongoing')
                ->change();
        });

        if (! Schema::hasColumn('payment_outbox_events', 'last_retried_at')) {
            Schema::table('payment_outbox_events', function (Blueprint $table): void {
                $table->timestamp('last_retried_at')->nullable();
                $table->foreignId('last_retried_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('payment_refunds', 'payment_reconciliation_exception_id')) {
            Schema::table('payment_refunds', function (Blueprint $table): void {
                $table->foreignId('payment_reconciliation_exception_id')->nullable()
                    ->constrained('payment_reconciliation_exceptions', indexName: 'pay_refund_reconciliation_fk')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasColumn('payment_refunds', 'payment_allocation_id')) {
            Schema::table('payment_refunds', function (Blueprint $table): void {
                $table->foreignId('payment_allocation_id')->nullable()->constrained('payment_allocations')->restrictOnDelete();
                $table->index(['payment_allocation_id', 'status'], 'payment_refund_allocation_status_index');
            });
        }

        DB::table('payment_refunds')
            ->whereNull('payment_allocation_id')
            ->whereNull('payment_reconciliation_exception_id')
            ->update([
                'payment_allocation_id' => DB::table('payment_allocations')
                    ->select('id')
                    ->whereColumn('payment_allocations.payment_id', 'payment_refunds.payment_id')
                    ->whereColumn('payment_allocations.invoice_id', 'payment_refunds.invoice_id'),
            ]);

        $permissionModel = Utils::getPermissionModel();
        $permissions = ['Refund:Invoice', 'Reconcile:Payment'];

        foreach ($permissions as $permission) {
            $permissionModel::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $roleModel = Utils::getRoleModel();
        $roleModel::where('name', 'super_admin')->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Preserve pending subscriptions and assigned permissions during an application rollback.
    }
};
