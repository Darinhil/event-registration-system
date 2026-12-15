<?php

namespace Database\Seeders;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * An attendee who was scanned in on every day of the latest finished event, to see a pass after check-in.
 * Local installs only: php artisan db:seed --class=CheckedInExampleSeeder
 */
class CheckedInExampleSeeder extends Seeder
{
    public const EMAIL = 'checked.in@example.com';

    public function run(): void
    {
        if (app()->environment('production')) throw new RuntimeException('Example accounts share a known password. Never seed them in production.');

        $event = Event::where('status', 'published')->whereNotNull('starts_at')->where('ends_at', '<', now())->latest('ends_at')->first();
        if (! $event) {
            $this->command?->warn('No finished published event to check in to. Run this again after an event has ended.');
            return;
        }

        $user = User::updateOrCreate(['email' => self::EMAIL], ['name' => 'Checked-in Example', 'role' => 'attendee', 'password' => RoleExamplesSeeder::PASSWORD, 'must_change_password' => false]);
        $registration = Registration::firstOrCreate(['user_id' => $user->id, 'event_id' => $event->id], [
            'registration_code' => 'EXAMPLE-CHECKED-IN-'.$event->id,
            'qr_token' => (string) Str::uuid(),
            'event_name' => $event->name,
            'event_date' => $event->starts_at,
            'event_location' => $event->location,
            'full_name' => 'Checked-in Example',
            'email' => self::EMAIL,
            'phone' => '012 000 777',
            'gender' => 'Female',
            'organization' => 'Example Organisation',
            'form_data' => [],
        ]);
        $registration->update(['status' => 'checked_in']);

        // Scanned at the entrance shortly after doors opened, every day of the event.
        $staffId = User::where('role', 'admin')->orderBy('id')->value('id');
        $opens = Carbon::parse($event->starts_at)->setTimezone(config('app.business_timezone'));
        foreach ($event->days() as $index => $date) {
            $at = Carbon::parse("{$date} {$opens->format('H:i')}", config('app.business_timezone'))->addMinutes(12 + $index * 5)->utc();
            CheckIn::updateOrCreate(['registration_id' => $registration->id, 'attendance_date' => $date], ['checked_in_at' => $at, 'checked_in_by' => $staffId]);
        }

        $this->command?->info("Registration {$registration->id} for “{$event->name}” is checked in on ".count($event->days()).' day(s).');
    }
}
