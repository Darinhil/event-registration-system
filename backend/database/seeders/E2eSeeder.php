<?php

namespace Database\Seeders;

use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The data the browser tests (frontend/tests/e2e) start from: one account per role, and a finished
 * two-day event with a gift desk that the checked-in example attended. Never for production.
 */
class E2eSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) throw new RuntimeException('Test data is never seeded in production.');

        $this->call(RoleExamplesSeeder::class);
        $zone = config('app.business_timezone');
        Event::create([
            'name' => 'E2E Climate Forum',
            'location' => 'Phnom Penh',
            'capacity' => 100,
            'enabled_fields' => [],
            'status' => 'published',
            'starts_at' => Carbon::now($zone)->subDays(2)->setTime(8, 0)->utc(),
            'ends_at' => Carbon::now($zone)->subDay()->setTime(17, 0)->utc(),
            'created_by' => User::where('email', 'master.admin@example.com')->value('id'),
            'form_config' => ['settings' => ['gift_enabled' => true, 'gift_name' => 'Tote bag', 'ask_after_check_in' => true]],
        ]);
        $this->call(CheckedInExampleSeeder::class);
    }
}
