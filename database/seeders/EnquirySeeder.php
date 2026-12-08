<?php

namespace Database\Seeders;

use App\Enums\Status;
use App\Models\Enquiry;
use App\Models\Member;
use App\Models\User;
use Illuminate\Database\Seeder;

class EnquirySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $owner = User::query()->where('email', 'test@example.com')->first();

        $enquiries = ($owner === null ? Enquiry::factory() : Enquiry::factory()->for($owner, 'user'))->count(5)->create();
        $enquiry = $enquiries->last();
        $enquiry->convertTo(Member::factory()->create([
            'name' => $enquiry->name,
            'email' => $enquiry->email,
            'contact' => $enquiry->contact,
            'status' => Status::Active,
        ]));
    }
}
