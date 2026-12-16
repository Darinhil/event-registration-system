<?php

namespace Database\Seeders;

use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The data the browser tests (frontend/tests/e2e) start from: one account per role, and a finished
 * two-day event with a gift desk that the checked-in example attended (and a repeat no-show missed).
 * Never for production.
 */
class E2eSeeder extends Seeder
{
    /** The authenticator key of two.step@example.com (frontend/tests/e2e/flows.spec.js makes its codes). */
    public const TWO_STEP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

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

        // An event happening today, for the check-in desk: three people registered, nobody checked in yet.
        $live = Event::create([
            'name' => 'E2E Live Day',
            'location' => 'Phnom Penh',
            'capacity' => 100,
            'enabled_fields' => [],
            'status' => 'published',
            'starts_at' => Carbon::now($zone)->startOfDay()->addHours(7)->utc(),
            'ends_at' => Carbon::now($zone)->endOfDay()->subMinute()->utc(),
            'created_by' => User::where('email', 'master.admin@example.com')->value('id'),
        ]);
        foreach (['Live Guest One', 'Live Guest Two', 'Live Guest Three'] as $index => $name) {
            $guest = User::create(['name' => $name, 'email' => 'live'.($index + 1).'@example.com', 'password' => RoleExamplesSeeder::PASSWORD, 'role' => 'attendee']);
            \App\Models\Registration::create([
                'user_id' => $guest->id, 'event_id' => $live->id, 'event_name' => $live->name, 'event_date' => $live->starts_at, 'event_location' => $live->location,
                'full_name' => $name, 'registration_code' => 'LIVE-'.($index + 1), 'qr_token' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'confirmed',
            ]);
        }

        // Two-step sign-in. The test server asks it of Officer Level 0 (who sets it up) instead of Master Admins,
        // who sign in too often in the tests for one code per 30 seconds. This Master Admin already has it on.
        $twoStep = User::create(['name' => 'Two Step Admin', 'email' => 'two.step@example.com', 'password' => RoleExamplesSeeder::PASSWORD, 'role' => 'admin']);
        $twoStep->forceFill(['two_factor_secret' => self::TWO_STEP_SECRET, 'two_factor_confirmed_at' => now()])->save();

        // A repeat no-show: registered for the forum and an older workshop, and came to neither.
        $workshop = Event::create([
            'name' => 'E2E Spring Workshop',
            'location' => 'Phnom Penh',
            'capacity' => 100,
            'enabled_fields' => [],
            'status' => 'published',
            'starts_at' => Carbon::now($zone)->subDays(30)->setTime(8, 0)->utc(),
            'ends_at' => Carbon::now($zone)->subDays(30)->setTime(17, 0)->utc(),
            'created_by' => User::where('email', 'master.admin@example.com')->value('id'),
        ]);
        $away = User::create(['name' => 'Often Away', 'email' => 'often.away@example.com', 'password' => RoleExamplesSeeder::PASSWORD, 'role' => 'attendee']);
        foreach ([Event::where('name', 'E2E Climate Forum')->firstOrFail(), $workshop] as $index => $event) {
            \App\Models\Registration::create([
                'user_id' => $away->id, 'event_id' => $event->id, 'event_name' => $event->name, 'event_date' => $event->starts_at, 'event_location' => $event->location,
                'full_name' => 'Often Away', 'registration_code' => 'AWAY-'.($index + 1), 'qr_token' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'confirmed',
            ]);
        }
    }
}
