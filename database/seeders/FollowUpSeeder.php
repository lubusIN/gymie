<?php

namespace Database\Seeders;

use App\Enums\Status;
use App\Models\Enquiry;
use App\Models\FollowUp;
use Illuminate\Database\Seeder;

class FollowUpSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Enquiry::query()->with('user')->whereHas('user', fn ($query) => $query->where('email', 'test@example.com'))
            ->where('status', Status::Lead)->whereDoesntHave('followUps')->orderBy('id')->limit(4)->get()
            ->each(fn (Enquiry $enquiry) => FollowUp::factory()->for($enquiry)->for($enquiry->user, 'user')->create());
    }
}
