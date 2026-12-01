<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Upgrade the legacy schema without replacing any business records. */
    public function up(): void
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $enquiryOwner = $this->ownerForeignKey('enquiries');
        $makeOwnerNullable = ! collect(Schema::getColumns('enquiries'))->contains(fn (array $column): bool => $column['name'] === 'user_id' && $column['nullable']);
        $addLostReason = ! Schema::hasColumn('enquiries', 'lost_reason');
        $addConvertedAt = ! Schema::hasColumn('enquiries', 'converted_at');

        DB::table('enquiries')->whereNull('status')->update(['status' => 'lead']);

        Schema::table('enquiries', function (Blueprint $table) use ($sqlite, $enquiryOwner, $makeOwnerNullable, $addLostReason, $addConvertedAt): void {
            $replaceOwner = ($enquiryOwner['on_delete'] ?? null) !== 'set null';
            if ($replaceOwner && $enquiryOwner !== null) {
                $table->dropForeign($enquiryOwner['name'] ?? ['user_id']);
            }
            if ($makeOwnerNullable) {
                $table->foreignId('user_id')->nullable()->change();
            }
            if ($replaceOwner) {
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            }
            $table->enum('status', ['lead', 'follow_up_scheduled', 'member', 'lost'])->default('lead')->change();
            if ($sqlite) {
                $table->enum('gender', ['male', 'female', 'other'])->default('male')->nullable()->change();
            }
            if ($addLostReason) {
                $table->text('lost_reason')->nullable();
            }
            if ($addConvertedAt) {
                $table->timestamp('converted_at')->nullable();
            }
        });

        $followUpOwner = $this->ownerForeignKey('follow_ups');
        if (($followUpOwner['on_delete'] ?? null) !== 'set null') {
            Schema::table('follow_ups', function (Blueprint $table) use ($sqlite, $followUpOwner): void {
                $this->replaceOwnerForeignKey($table, $followUpOwner);
                if ($sqlite) {
                    $table->enum('method', ['call', 'email', 'in_person', 'whatsapp', 'other'])->default('call')->nullable()->change();
                    $table->enum('status', ['pending', 'done'])->default('pending')->nullable()->change();
                }
            });
        }

        if (! Schema::hasColumn('members', 'enquiry_id')) {
            Schema::table('members', fn (Blueprint $table) => $table->foreignId('enquiry_id')->nullable());
        }

        if (! collect(Schema::getForeignKeys('members'))->contains(fn (array $key): bool => $key['columns'] === ['enquiry_id'])) {
            Schema::table('members', function (Blueprint $table) use ($sqlite): void {
                $table->foreign('enquiry_id')->references('id')->on('enquiries')->nullOnDelete();
                if ($sqlite) {
                    $table->enum('gender', ['male', 'female', 'other'])->default('other')->nullable()->change();
                    $table->enum('status', ['active', 'inactive'])->default('active')->nullable()->change();
                }
            });
        }

        if (! Schema::hasIndex('members', ['enquiry_id'], 'unique')) {
            Schema::table('members', fn (Blueprint $table) => $table->unique('enquiry_id'));
        }

        foreach (['payment_method', 'payment_reference', 'receipt_path'] as $column) {
            if (! Schema::hasColumn('expenses', $column)) {
                Schema::table('expenses', fn (Blueprint $table) => $table->string($column, $column === 'payment_method' ? 50 : 255)->nullable());
            }
        }

        foreach (['enquiries', 'members'] as $name) {
            $this->ensureIndex($name, ['email']);
            $this->ensureIndex($name, ['contact']);
            if (Schema::hasIndex($name, $name.'_email_unique', 'unique')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropUnique($name.'_email_unique'));
            }
        }

        $this->ensureIndex('enquiries', ['status', 'created_at']);
        $this->ensureIndex('follow_ups', ['enquiry_id', 'status', 'schedule_date']);
        $this->ensureIndex('expenses', ['status', 'paid_at']);
        $this->ensureIndex('expenses', ['status', 'due_date']);
        if (Schema::hasIndex('expenses', 'expenses_status_index')) {
            Schema::table('expenses', fn (Blueprint $table) => $table->dropIndex('expenses_status_index'));
        }
    }

    /** Do not drop newly stored data or silently reinstate email uniqueness. */
    public function down(): void
    {
        throw new RuntimeException('This schema upgrade is forward-only. Restore from a backup if required.');
    }

    /** @return array{name: string|null, on_delete: string}|null */
    private function ownerForeignKey(string $table): ?array
    {
        return collect(Schema::getForeignKeys($table))->first(fn (array $key): bool => $key['columns'] === ['user_id']);
    }

    /** @param array{name: string|null, on_delete: string}|null $key */
    private function replaceOwnerForeignKey(Blueprint $table, ?array $key): void
    {
        if (($key['on_delete'] ?? null) === 'set null') {
            return;
        }

        if ($key !== null) {
            $table->dropForeign($key['name'] ?? ['user_id']);
        }

        $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
    }

    /** @param list<string> $columns */
    private function ensureIndex(string $table, array $columns): void
    {
        if (! collect(Schema::getIndexes($table))->contains(fn (array $index): bool => $index['columns'] === $columns && ! $index['unique'])) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns));
        }
    }
};
