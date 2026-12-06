<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminReportsTest extends TestCase
{
    use RefreshDatabase;

    private function event(array $extra = []): Event
    {
        return Event::create([
            'name' => 'Community Tech Summit',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeek()->addHours(8),
            'location' => 'Phnom Penh',
            'capacity' => 50,
            'enabled_fields' => [],
            'status' => 'published',
            ...$extra,
        ]);
    }

    private function register(User $participant, Event $event, array $extra = []): Registration
    {
        return Registration::create([
            'user_id' => $participant->id,
            'event_id' => $event->id,
            'event_name' => $event->name,
            'event_date' => $event->starts_at,
            'event_location' => $event->location,
            'qr_token' => (string) Str::uuid(),
            'status' => 'confirmed',
            ...$extra,
        ]);
    }

    public function test_reports_require_an_admin(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/reports')->assertForbidden();
    }

    public function test_dashboard_counts_unique_attendees_separately_from_registrations(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $firstEvent = $this->event();
        $secondEvent = $this->event(['name' => 'Community Design Workshop']);
        $returningAttendee = User::factory()->create();
        $newAttendee = User::factory()->create();

        $firstRegistration = $this->register($returningAttendee, $firstEvent);
        $this->register($returningAttendee, $secondEvent);
        $this->register($newAttendee, $firstEvent);
        \App\Models\CheckIn::create([
            'registration_id' => $firstRegistration->id,
            'checked_in_at' => now(),
            'checked_in_by' => null,
        ]);

        $this->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJson([
                'users' => 2,
                'registrations' => 3,
                'check_ins' => 1,
            ]);
    }

    public function test_reports_return_per_event_registration_and_check_in_counts(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $event = $this->event();

        $attendees = User::factory()->count(4)->create();
        $attendees->take(2)->each(fn (User $attendee) => $this->register($attendee, $event));
        $attendees->slice(2)->each(function (User $attendee) use ($event) {
            $registration = $this->register($attendee, $event);
            \App\Models\CheckIn::create([
                'registration_id' => $registration->id,
                'checked_in_at' => now(),
                'checked_in_by' => null,
            ]);
        });

        $response = $this->getJson('/api/admin/reports')->assertOk();

        $report = collect($response->json('data'))->firstWhere('id', $event->id);
        $this->assertNotNull($report, 'Each event should have a report row.');
        $this->assertSame(4, $report['registrations']);
        $this->assertSame(2, $report['checked_in']);
        $this->assertSame(2, $report['not_checked_in']);
        // The event is next week, so nobody is a no-show yet.
        $this->assertNull($report['no_show']);
        $this->assertFalse($report['has_ended']);
        $this->assertSame(50.0, (float) $report['attendance_rate']);
        $this->assertSame(8.0, (float) $report['capacity_used']);
    }

    public function test_reports_handle_events_without_registrations(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $event = $this->event();

        $response = $this->getJson('/api/admin/reports')->assertOk();

        $report = collect($response->json('data'))->firstWhere('id', $event->id);
        $this->assertSame(0, $report['registrations']);
        $this->assertSame(0, $report['checked_in']);
        $this->assertNull($report['no_show']);
        $this->assertSame(0.0, (float) $report['attendance_rate']);
    }

    public function test_no_shows_are_only_counted_after_the_event_ends(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $ended = $this->event(['name' => 'Ended', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()]);
        $running = $this->event(['name' => 'Running', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        foreach ([$ended, $running] as $event) {
            User::factory()->count(3)->create()->each(fn (User $attendee) => $this->register($attendee, $event));
        }

        $rows = collect($this->getJson('/api/admin/reports')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(3, $rows['Ended']['no_show']);
        $this->assertTrue($rows['Ended']['has_ended']);
        $this->assertNull($rows['Running']['no_show']);
        $this->assertSame(3, $rows['Running']['not_checked_in']);
    }

    public function test_reports_are_ordered_most_recent_start_first(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $later = $this->event(['name' => 'Later Event', 'starts_at' => now()->addMonth()]);
        $sooner = $this->event(['name' => 'Sooner Event', 'starts_at' => now()->addDay()]);

        $names = collect($this->getJson('/api/admin/reports')->json('data'))->pluck('name');

        $this->assertSame([$later->name, $sooner->name], $names->all());
    }

    public function test_event_report_attendees_show_check_in_state(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $event = $this->event();

        $checkedInAttendee = User::factory()->create(['name' => 'Sokha Leng']);
        $checkedInRegistration = $this->register($checkedInAttendee, $event, ['full_name' => 'Sokha Leng', 'email' => 'sokha@example.com']);
        \App\Models\CheckIn::create(['registration_id' => $checkedInRegistration->id, 'checked_in_at' => now(), 'checked_in_by' => null]);

        $waitingAttendee = User::factory()->create(['name' => 'Dara Chan']);
        $this->register($waitingAttendee, $event, ['full_name' => 'Dara Chan', 'email' => 'dara@example.com']);

        $response = $this->getJson("/api/admin/events/{$event->id}/report-attendees")->assertOk();

        $this->assertSame($event->id, $response->json('data.event.id'));
        $this->assertSame(2, $response->json('data.summary.total'));
        $this->assertSame(1, $response->json('data.summary.checked_in'));
        $this->assertSame(1, $response->json('data.summary.not_checked_in'));

        $attendees = collect($response->json('data.attendees'));
        $sokha = $attendees->firstWhere('name', 'Sokha Leng');
        $dara = $attendees->firstWhere('name', 'Dara Chan');
        $this->assertNotNull($sokha['checked_in_at']);
        $this->assertNull($dara['checked_in_at']);
    }

    public function test_event_report_attendees_include_profile_and_form_answers(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $event = $this->event();
        $shirt = \App\Models\FormField::create(['event_id' => $event->id, 'label' => 'T-shirt Size', 'type' => 'select', 'options' => ['S', 'M', 'L'], 'sort_order' => 0]);

        $this->register(User::factory()->create(), $event, [
            'full_name' => 'Sokha Leng',
            'email' => 'sokha@example.com',
            'gender' => 'female',
            'age' => 28,
            'organization' => 'NGO Cambodia',
            'position' => 'Coordinator',
            'form_data' => [$shirt->id => 'M'],
        ]);

        $attendee = collect($this->getJson("/api/admin/events/{$event->id}/report-attendees")->json('data.attendees'))->first();

        $this->assertSame('female', $attendee['profile']['gender']);
        $this->assertSame(28, $attendee['profile']['age']);
        $this->assertSame('NGO Cambodia', $attendee['profile']['organization']);
        $this->assertSame('Coordinator', $attendee['profile']['position']);
        $this->assertSame('M', $attendee['form_answers']['T-shirt Size']);
    }

    public function test_event_report_attendees_filter_by_check_in_state_and_search(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $event = $this->event();

        $checkedInRegistration = $this->register(User::factory()->create(), $event, ['full_name' => 'Sokha Leng', 'email' => 'sokha@example.com']);
        \App\Models\CheckIn::create(['registration_id' => $checkedInRegistration->id, 'checked_in_at' => now(), 'checked_in_by' => null]);
        $this->register(User::factory()->create(), $event, ['full_name' => 'Dara Chan', 'email' => 'dara@example.com']);

        $checkedIn = $this->getJson("/api/admin/events/{$event->id}/report-attendees?check_in=in")->json('data.attendees');
        $this->assertCount(1, $checkedIn);
        $this->assertSame('Sokha Leng', $checkedIn[0]['name']);

        $notCheckedIn = $this->getJson("/api/admin/events/{$event->id}/report-attendees?check_in=out")->json('data.attendees');
        $this->assertCount(1, $notCheckedIn);
        $this->assertSame('Dara Chan', $notCheckedIn[0]['name']);

        $searched = $this->getJson("/api/admin/events/{$event->id}/report-attendees?search=dara")->json('data.attendees');
        $this->assertCount(1, $searched);
        $this->assertSame('Dara Chan', $searched[0]['name']);
    }

    public function test_event_report_attendees_count_unique_attendance_check_ins_and_gender_per_day(): void
    {
        config(['app.business_timezone' => 'Asia/Phnom_Penh']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-03-11 10:00', 'Asia/Phnom_Penh'));
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $event = $this->event([
            'starts_at' => \Illuminate\Support\Carbon::parse('2030-03-10 08:00', 'Asia/Phnom_Penh')->utc(),
            'ends_at' => \Illuminate\Support\Carbon::parse('2030-03-12 17:00', 'Asia/Phnom_Penh')->utc(),
        ]);
        $genderField = \App\Models\FormField::create(['event_id' => $event->id, 'label' => 'ភេទ/Gender', 'type' => 'select', 'options' => ['ស្រី/Female', 'ប្រុស/Male'], 'sort_order' => 0]);
        // "ប្រភេទ" means "type": it contains "ភេទ" (gender) but is not the gender question.
        $typeField = \App\Models\FormField::create(['event_id' => $event->id, 'label' => 'ប្រភេទ/Type', 'type' => 'select', 'options' => ['M: Member'], 'sort_order' => 1]);
        // Fixed account names: the search also looks at the account, and a random one ("Juanita") could match "nit".
        $person = fn (string $name, array $extra = []) => $this->register(User::factory()->create(['name' => $name, 'email' => Str::slug($name).'@example.com']), $event, ['full_name' => $name, ...$extra]);
        $checkIn = fn (Registration $registration, string $day) => \App\Models\CheckIn::create(['registration_id' => $registration->id, 'attendance_date' => $day, 'checked_in_at' => now()]);

        $sokha = $person('Sokha', ['gender' => 'male']);
        $checkIn($sokha, '2030-03-10');
        $checkIn($sokha, '2030-03-11');
        $checkIn($person('Bopha', ['gender' => 'female']), '2030-03-10');
        // An older registration: the gender is only in the form answer.
        $checkIn($person('Nita', ['form_data' => [$genderField->id => 'F: ស្រី/Female']]), '2030-03-11');
        $checkIn($person('No Gender'), '2030-03-10');
        $person('Other', ['gender' => 'other']);
        $person('Typed', ['form_data' => [$typeField->id => 'M: Member']]);
        // Checked in before the event's dates were moved: still counted, on its own day.
        $checkIn($person('Early'), '2030-03-09');

        $data = $this->getJson("/api/admin/events/{$event->id}/report-attendees")->assertOk()->json('data');

        $this->assertSame([
            'registered' => 7, 'attended' => 5, 'check_ins' => 6, 'days' => 4,
            'male_registered' => 1, 'female_registered' => 2, 'other_registered' => 1, 'unknown_registered' => 3,
            'male_attended' => 1, 'female_attended' => 2,
        ], $data['attendance']);

        $days = collect($data['days'])->keyBy('date');
        $this->assertSame(['2030-03-09', '2030-03-10', '2030-03-11', '2030-03-12'], $days->keys()->all());
        $this->assertSame([3, 1, 1, 4, 0], [$days['2030-03-10']['present'], $days['2030-03-10']['male_present'], $days['2030-03-10']['female_present'], $days['2030-03-10']['absent'], $days['2030-03-10']['not_yet']]);
        $this->assertSame([2, 1, 1], [$days['2030-03-11']['present'], $days['2030-03-11']['male_present'], $days['2030-03-11']['female_present']]);
        $this->assertSame([0, 7], [$days['2030-03-12']['present'], $days['2030-03-12']['not_yet']]);

        $people = collect($data['attendees'])->keyBy('name');
        $this->assertSame(['male', 2], [$people['Sokha']['gender'], $people['Sokha']['days_present']]);
        $this->assertSame('female', $people['Nita']['gender']);
        $this->assertNull($people['No Gender']['gender']);
        $this->assertNull($people['Typed']['gender']);
        // Absent only once a day is over; today and later days are "not yet".
        $this->assertSame(['present', 'absent', 'not_yet', 'not_yet'], [$people['Sokha']['days']['2030-03-11']['status'], $people['Nita']['days']['2030-03-10']['status'], $people['Bopha']['days']['2030-03-11']['status'], $people['Sokha']['days']['2030-03-12']['status']]);
        $this->assertSame('present', $people['Early']['days']['2030-03-09']['status']);

        // Filters narrow the list but never the event totals.
        $filtered = $this->getJson("/api/admin/events/{$event->id}/report-attendees?check_in=in&search=nit")->json('data');
        $this->assertSame(['Nita'], collect($filtered['attendees'])->pluck('name')->all());
        $this->assertSame(5, $filtered['attendance']['attended']);
        $this->assertSame(['Nita', 'Sokha'], collect($this->getJson("/api/admin/events/{$event->id}/report-attendees?check_in=in&date=2030-03-11")->json('data.attendees'))->pluck('name')->sort()->values()->all());

        // The event list's demographics read form answers the same way: Nita is female, not "Other".
        $report = collect($this->getJson('/api/admin/reports')->json('data'))->firstWhere('id', $event->id);
        $this->assertSame(['M' => 1, 'F' => 2, 'Other' => 1], $report['demographics']['gender']);
    }

    public function test_event_report_attendees_offer_the_form_choices_of_the_demographic_questions(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $event = $this->event();
        $field = fn (string $label, array $options, int $order) => \App\Models\FormField::create(['event_id' => $event->id, 'label' => $label, 'type' => 'select', 'options' => $options, 'sort_order' => $order]);
        // Asked first, but not demographic questions: "ប្រភេទ" (type) contains "ភេទ" (gender), "Language" contains "age".
        $field('ប្រភេទប្រតិបត្តិការណ៍/Type of Operation', ['M: Member'], 0);
        $field('Language', ['Khmer', 'English'], 1);
        $field('ភេទ/Gender', ['ស្រី/Female', 'ប្រុស/Male'], 2);
        $field('អាយុ/Age Group', ['Y: 18-29', 'A: 30-60'], 3);
        $field('ជនជាតិ/Ethnicity', ['Khmer', 'Cham'], 4);
        $field('Disability', ['C: Difficulty seeing'], 5);

        $options = $this->getJson("/api/admin/events/{$event->id}/report-attendees")->assertOk()->json('data.demographic_options');

        $this->assertSame([
            'age' => ['Y: 18-29', 'A: 30-60'],
            'gender' => ['ស្រី/Female', 'ប្រុស/Male'],
            'ethnicity' => ['Khmer', 'Cham'],
            'disability' => ['C: Difficulty seeing'],
        ], $options);
    }

    public function test_the_registrant_list_pages_through_everyone_once_even_when_accounts_share_a_timestamp(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $event = $this->event();
        $this->freezeSecond();
        // An import or a busy morning: 150 accounts created in the same second.
        $registrations = collect(range(1, 150))->map(fn (int $i) => $this->register(User::factory()->create(['name' => "Bulk {$i}"]), $event, ['full_name' => "Bulk {$i}", 'registration_code' => "BULK-{$i}"]));

        $codes = collect();
        $page = 1;
        do {
            $response = $this->getJson("/api/admin/users?event_id={$event->id}&per_page=100&page={$page}")->assertOk();
            $codes->push(...collect($response->json('data'))->flatMap(fn (array $user) => collect($user['registrations'])->pluck('registration_code')));
        } while ($page++ < $response->json('last_page'));

        $this->assertCount(150, $codes);
        $this->assertCount(150, $codes->unique());
        // Newest first, the latest account breaking the tie.
        $this->assertSame($registrations->last()->registration_code, $codes->first());
    }

    public function test_event_report_attendees_require_an_admin(): void
    {
        $event = $this->event();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/admin/events/{$event->id}/report-attendees")->assertForbidden();
    }
}
