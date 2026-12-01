<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('upgrades a legacy database without losing enquiries, follow-ups, members or expenses', function (): void {
    $original = DB::getDefaultConnection();
    config(['database.connections.legacy_upgrade' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);
    DB::setDefaultConnection('legacy_upgrade');

    try {
        $migrations = database_path('migrations');
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2025_05_26_020228_create_enquiries_table.php',
            '2025_05_27_065258_create_follow_ups_table.php',
            '2025_06_10_101915_create_members_table.php',
            '2026_02_10_000001_create_expenses_table.php',
        ] as $file) {
            (require $migrations.'/'.$file)->up();
        }

        expect(Schema::hasColumn('members', 'enquiry_id'))->toBeFalse();
        DB::table('users')->insert(['id' => 1, 'name' => 'Legacy owner', 'email' => 'owner@example.test', 'password' => 'unused']);
        DB::table('enquiries')->insert(['id' => 1, 'user_id' => 1, 'email' => 'lead@example.test', 'status' => null]);
        DB::table('follow_ups')->insert(['id' => 1, 'enquiry_id' => 1, 'user_id' => 1, 'outcome' => 'Legacy follow-up']);
        DB::table('members')->insert(['id' => 1, 'name' => 'Legacy member', 'email' => 'member@example.test']);
        DB::table('expenses')->insert(['id' => 1, 'name' => 'Legacy expense', 'amount' => 25, 'category' => 'Equipment', 'date' => '2026-10-01']);

        $migration = require $migrations.'/2026_12_01_065259_upgrade_enquiry_member_and_expense_schemas.php';
        $migration->up();

        expect(DB::table('enquiries')->where('id', 1)->value('status'))->toBe('lead');
        DB::table('enquiries')->where('id', 1)->update(['status' => 'follow_up_scheduled', 'converted_at' => '2026-10-02 00:00:00']);
        DB::table('members')->where('id', 1)->update(['enquiry_id' => 1]);
        DB::table('members')->insert(['email' => 'member@example.test']);
        DB::table('enquiries')->insert(['email' => 'lead@example.test']);
        DB::table('expenses')->where('id', 1)->update(['payment_method' => 'cash', 'receipt_path' => 'expenses/legacy.pdf']);

        $migration->up();
        DB::table('users')->where('id', 1)->delete();

        $this->assertDatabaseHas('enquiries', ['id' => 1, 'user_id' => null, 'status' => 'follow_up_scheduled']);
        $this->assertDatabaseHas('follow_ups', ['id' => 1, 'user_id' => null, 'outcome' => 'Legacy follow-up']);
        $this->assertDatabaseHas('members', ['id' => 1, 'name' => 'Legacy member', 'enquiry_id' => 1]);
        $this->assertDatabaseHas('expenses', ['id' => 1, 'name' => 'Legacy expense', 'amount' => 25, 'receipt_path' => 'expenses/legacy.pdf']);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('legacy_upgrade');
    }
});
