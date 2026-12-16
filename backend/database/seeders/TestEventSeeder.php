<?php

namespace Database\Seeders;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\FormField;
use App\Models\GiftHandout;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A test event happening today, to try every feature by hand: check-in (scan, ID, offline), the gift
 * desk, questions after check-in, the live pass, and Event Detail. Two short finished events with the
 * same 12 guests give the no-show tab and repeat no-show badges something to show.
 *
 * Local installs only: php artisan db:seed --class=TestEventSeeder
 * Running it again moves the main event to that day and keeps everything else as it is.
 */
class TestEventSeeder extends Seeder
{
    public const MAIN = 'Test Event: Everything Day';
    private const PAST = [['Test Event: Kick-off Meeting', 40], ['Test Event: Field Visit', 20]];
    private const GUESTS = ['Sok Dara', 'Chan Sophea', 'Keo Vanna', 'Lim Sreyneang', 'Heng Rithy', 'Mey Chanthou', 'Pich Sokha', 'Ros Malis', 'Nhem Vichea', 'Touch Bopha', 'Kim Sovann', 'Ouk Leakhena'];
    // Who came to each finished event (guest numbers). 10, 11 and 12 missed both: repeat no-shows.
    private const CAME = [[1, 2, 3, 4, 5, 6, 7, 8], [1, 2, 3, 4, 5, 6, 9]];

    public function run(): void
    {
        if (app()->environment('production')) throw new RuntimeException('Test data shares a known password. Never seed it in production.');

        $zone = config('app.business_timezone');
        $organiser = User::where('email', 'master.admin@example.com')->first() ?? User::where('role', 'admin')->orderBy('id')->firstOrFail();
        $template = Event::where('name', 'like', 'Example:%')->has('formFields')->latest('id')->first();
        $guests = collect(self::GUESTS)->map(fn (string $name, int $index) => User::updateOrCreate(
            ['email' => sprintf('test.guest%02d@example.com', $index + 1)],
            ['name' => $name, 'phone' => sprintf('012 345 %03d', $index + 1), 'role' => 'attendee', 'password' => RoleExamplesSeeder::PASSWORD, 'must_change_password' => false],
        ));

        // The finished events: everyone registered, some never came.
        foreach (self::PAST as $index => [$name, $daysAgo]) {
            $day = Carbon::now($zone)->subDays($daysAgo);
            $event = $this->event($name, $day->copy()->setTime(8, 0), $day->copy()->setTime(16, 30), $organiser, $template, [
                'registration_start' => $day->copy()->subDays(14)->toDateString(), 'registration_end' => $day->toDateString(),
            ]);
            foreach ($guests as $number => $guest) {
                $registration = $this->register($event, $guest, $number + 1, $index === 0 ? 'KICKOFF' : 'FIELD');
                if (in_array($number + 1, self::CAME[$index], true)) $this->checkIn($registration, $day->copy()->setTime(8, 5 + $number * 3), $organiser);
            }
        }

        // Today: three already in (one with the gift and answers), nine still to scan.
        $today = Carbon::now($zone);
        $main = $this->event(self::MAIN, $today->copy()->setTime(7, 0), $today->copy()->setTime(23, 30), $organiser, $template, [
            'registration_start' => $today->copy()->subDays(7)->toDateString(), 'registration_end' => $today->toDateString(),
            'gift_enabled' => true, 'gift_name' => 'Tote bag',
            'ask_after_check_in' => true,
            'after_check_in_questions' => [
                ...Event::standardAfterCheckInQuestions(),
                ['id' => 'session', 'type' => 'choice', 'label' => 'Which session was most useful?', 'label_km' => 'តើវគ្គណាដែលមានប្រយោជន៍ជាងគេ?', 'options' => ['Morning workshop', 'Afternoon panel', 'Both'], 'required' => true],
                ['id' => 'rating', 'type' => 'rating', 'label' => 'How would you rate the event so far?', 'label_km' => 'តើអ្នកវាយតម្លៃព្រឹត្តិការណ៍នេះយ៉ាងដូចម្ដេច?', 'required' => true],
                ['id' => 'idea', 'type' => 'text', 'label' => 'One thing we could do better?', 'label_km' => 'តើមានអ្វីមួយដែលយើងអាចធ្វើឱ្យប្រសើរជាងនេះ?', 'required' => false],
            ],
        ]);
        foreach ($guests as $number => $guest) {
            $registration = $this->register($main, $guest, $number + 1, 'TEST');
            if ($number >= 3) continue;
            // Checked in, but only if not already (re-running keeps what you did by hand).
            $this->checkIn($registration, $today->copy()->setTime(7, 40 + $number * 6)->min(now($zone)->subMinutes(5)), $organiser);
            if ($number === 0) {
                GiftHandout::firstOrCreate(['registration_id' => $registration->id], ['event_id' => $main->id, 'given_by' => $organiser->id, 'given_at' => now()->subMinutes(20)]);
                if (! $registration->after_check_in_answered_at) {
                    $registration->update(['photo_consent' => true, 'after_check_in_answers' => ['session' => 'Both', 'rating' => 5, 'idea' => 'More time for questions'], 'after_check_in_answered_at' => now()->subMinutes(15)]);
                }
            }
        }

        $this->command?->info("“{$main->name}” (event {$main->id}) is on today: 12 guests, 3 checked in. Sign in as test.guest01@example.com … test.guest12@example.com, password ".RoleExamplesSeeder::PASSWORD.'. Codes TEST-01 … TEST-12.');
    }

    private function event(string $name, Carbon $starts, Carbon $ends, User $organiser, ?Event $template, array $settings): Event
    {
        $event = Event::updateOrCreate(['name' => $name], [
            'category' => 'Workshop',
            'description' => "A test event for trying the system.\n\nRegister, check in, hand out gifts and answer questions with the test.guest accounts.",
            'starts_at' => $starts->copy()->utc(),
            'ends_at' => $ends->copy()->utc(),
            'location' => 'Phnom Penh, Cambodia',
            'location_url' => 'https://www.google.com/maps/search/?api=1&query=Phnom+Penh+Cambodia',
            'capacity' => 100,
            'enabled_fields' => [],
            'status' => 'published',
            'created_by' => $organiser->id,
            'form_config' => ['settings' => ['allow_user_edit' => true, 'allow_registration' => true, ...$settings]],
        ]);
        // The same registration form as the example event (names, gender, age group, contact…).
        if ($template && ! $event->formFields()->exists()) {
            foreach ($template->formFields as $field) $event->formFields()->create($field->only(['label', 'description', 'placeholder', 'type', 'required', 'options', 'settings', 'sort_order']));
        }

        return $event->load('formFields');
    }

    private function register(Event $event, User $guest, int $number, string $prefix): Registration
    {
        $gender = $number % 2 ? 'female' : 'male';
        [$first, $last] = explode(' ', $guest->name, 2);
        $firstField = $event->formFields->min('sort_order');
        $answers = $event->formFields->mapWithKeys(function (FormField $field) use ($guest, $number, $first, $last, $gender, $firstField) {
            $options = array_values((array) $field->options);
            $pick = $options ? $options[$number % count($options)] : null;
            $value = match (true) {
                $field->type === 'email' => $guest->email,
                $field->type === 'phone' => $guest->phone,
                $field->type === 'yesno' => 'Yes',
                $field->type === 'textarea' => 'How to run climate activities in my community.',
                $field->type === 'text' && $field->sort_order === $firstField => $first,
                $field->type === 'text' && str_contains(strtolower($field->label), 'surname') => $last,
                $field->type === 'text' => 'Example Organisation',
                str_contains(strtolower($field->label), 'gender') => $options[$gender === 'female' ? 0 : 1] ?? $pick,
                str_contains(strtolower($field->label), 'disability') => [end($options) ?: $pick],
                $field->type === 'checkbox' || ($field->settings['multiple'] ?? false) => [$options[0] ?? $pick],
                default => $pick,
            };

            return [$field->id => $value];
        })->all();
        $ageField = $event->formFields->first(fn (FormField $field) => str_contains(strtolower($field->label), 'age'));

        return Registration::firstOrCreate(['user_id' => $guest->id, 'event_id' => $event->id], [
            'registration_code' => sprintf('%s-%02d', $prefix, $number),
            'qr_token' => (string) Str::uuid(),
            'event_name' => $event->name,
            'event_date' => $event->starts_at,
            'event_location' => $event->location,
            'full_name' => $guest->name,
            'email' => $guest->email,
            'phone' => $guest->phone,
            'gender' => $gender,
            'age_group' => $ageField ? ($answers[$ageField->id] ?? null) : null,
            'organization' => 'Example Organisation',
            'form_data' => $answers,
            'status' => 'confirmed',
        ]);
    }

    private function checkIn(Registration $registration, Carbon $at, User $staff): void
    {
        CheckIn::firstOrCreate(
            ['registration_id' => $registration->id, 'attendance_date' => $at->toDateString()],
            ['checked_in_at' => $at->copy()->utc(), 'checked_in_by' => $staff->id],
        );
        $registration->update(['status' => 'checked_in']);
    }
}
