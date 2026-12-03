<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Register once, then check in with the same QR code once on each day of the event. */
class DailyCheckInTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Phnom_Penh';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => self::TZ]);
        // Before the event: Day 1 is March 10, Day 2 is March 11.
        $this->onDay('2030-03-05');
    }

    private function onDay(string $date, string $time = '10:00'): void
    {
        $this->travelTo(Carbon::parse("{$date} {$time}", self::TZ));
    }

    private function event(array $overrides = []): Event
    {
        return Event::create([
            'name' => 'Annual Community Event',
            'starts_at' => Carbon::parse('2030-03-10 08:00', self::TZ)->utc(),
            'ends_at' => Carbon::parse('2030-03-11 17:00', self::TZ)->utc(),
            'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'published',
            ...$overrides,
        ]);
    }

    private function register(Event $event, string $name, string $email): array
    {
        Sanctum::actingAs(User::factory()->create());

        return $this->postJson('/api/registrations', ['event_id' => $event->id, 'full_name' => $name, 'gender' => 'female', 'age' => 25, 'phone' => '097 123 456', 'email' => $email, 'organization' => 'NGO Cambodia'])
            ->assertCreated()->json('data');
    }

    private function desk(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_one_registration_and_qr_code_checks_in_once_on_each_day(): void
    {
        $event = $this->event();
        $sokha = $this->register($event, 'Sokha Leng', 'sokha@example.com');

        // Registering once covers the whole event.
        $this->postJson('/api/registrations', ['event_id' => $event->id, 'full_name' => 'Sokha Leng', 'gender' => 'female', 'age' => 25, 'phone' => '097 123 456', 'email' => 'sokha@example.com', 'organization' => 'NGO Cambodia'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->desk();
        $this->onDay('2030-03-10', '09:15');
        $this->postJson('/api/check-ins', ['credential' => $sokha['qr_token']])->assertCreated()->assertJsonPath('check_in.attendance_date', '2030-03-10');
        $this->postJson('/api/check-ins', ['credential' => $sokha['qr_token']])
            ->assertStatus(422)->assertJsonPath('errors.credential.0', 'This registration is already checked in for Day 1 (Sun, Mar 10, 2030).');

        // Day 2: the same QR code works again, once.
        $this->onDay('2030-03-11', '09:10');
        $this->postJson('/api/check-ins', ['credential' => $sokha['qr_token']])->assertCreated()->assertJsonPath('check_in.attendance_date', '2030-03-11');
        $this->postJson('/api/check-ins', ['credential' => $sokha['qr_token']])->assertStatus(422);

        $times = CheckIn::where('registration_id', $sokha['id'])->orderBy('attendance_date')->get()
            ->map(fn (CheckIn $checkIn) => $checkIn->attendanceDay().' '.$checkIn->checked_in_at->setTimezone(self::TZ)->format('H:i'))->all();
        $this->assertSame(['2030-03-10 09:15', '2030-03-11 09:10'], $times);

        // Once the event is over there is no day left to check in for.
        $this->onDay('2030-03-12');
        $this->postJson('/api/check-ins', ['credential' => $sokha['qr_token']])
            ->assertStatus(422)->assertJsonPath('errors.credential.0', 'This event has ended, so check-in is closed.');
    }

    public function test_an_early_check_in_counts_for_day_one(): void
    {
        $event = $this->event();
        $sokha = $this->register($event, 'Sokha Leng', 'sokha@example.com');
        $this->desk();

        $this->postJson('/api/check-ins', ['credential' => $sokha['qr_token']])->assertCreated()->assertJsonPath('check_in.attendance_date', '2030-03-10');
    }

    public function test_the_pass_shows_each_days_check_in(): void
    {
        $event = $this->event();
        $sokha = $this->register($event, 'Sokha Leng', 'sokha@example.com');
        $owner = User::find(\App\Models\Registration::find($sokha['id'])->user_id);
        $this->desk();
        $this->onDay('2030-03-10');
        $this->postJson('/api/check-ins', ['credential' => $sokha['qr_token']])->assertCreated();

        // On Day 2 the pass is ready for Day 2, and still shows Day 1's check-in.
        $this->onDay('2030-03-11');
        Sanctum::actingAs($owner);
        $pass = $this->getJson("/api/registrations/{$sokha['id']}")->assertOk()->json('data');
        $this->assertNull($pass['checked_in_at']);
        $this->assertSame(['date' => '2030-03-11', 'day_number' => 2, 'label' => 'Day 2 (Mon, Mar 11, 2030)'], $pass['check_in_day']);
        $this->assertNotNull($pass['attendance_days'][0]['checked_in_at']);
        $this->assertNull($pass['attendance_days'][1]['checked_in_at']);

        // Self check-in at the venue on Day 2 with the same registration.
        $entrance = $event->checkInQrToken();
        $this->postJson('/api/check-ins/preview', ['entrance_token' => $entrance])->assertOk()->assertJsonPath('data.checked_in_at', null);
        $this->postJson('/api/check-ins', ['credential' => $sokha['qr_token'], 'entrance_token' => $entrance])->assertCreated();
    }

    public function test_daily_reports_show_present_absent_and_not_yet(): void
    {
        $event = $this->event();
        $alice = $this->register($event, 'Alice', 'alice@example.com');
        $bob = $this->register($event, 'Bob', 'bob@example.com');
        $this->register($event, 'Chan', 'chan@example.com');
        $this->desk();

        $this->onDay('2030-03-10');
        $this->postJson('/api/check-ins', ['credential' => $alice['qr_token']])->assertCreated();
        $this->postJson('/api/check-ins', ['credential' => $bob['qr_token']])->assertCreated();
        $this->onDay('2030-03-11');
        $this->postJson('/api/check-ins', ['credential' => $alice['qr_token']])->assertCreated();

        // Day 1 is over: one absent. Day 2 is still on: one present, two not yet.
        $report = $this->getJson("/api/admin/events/{$event->id}/report-attendees?date=2030-03-11")->assertOk()->json('data');
        $this->assertSame(['present', 'not_yet', 'not_yet'], collect($report['attendees'])->sortBy('name')->pluck('attendance')->values()->all());
        $this->assertSame(1, $report['summary']['checked_in']);
        $this->assertSame(2, $report['summary']['not_yet']);
        $this->assertSame([[3, 2, 1, 0], [3, 1, 0, 2]], array_map(fn ($day) => [$day['registered'], $day['present'], $day['absent'], $day['not_yet']], $report['days']));

        $dayOne = $this->getJson("/api/admin/events/{$event->id}/report-attendees?date=2030-03-10&search=Chan")->json('data');
        $this->assertSame('absent', $dayOne['attendees'][0]['attendance']);

        // Combined: each person's status per day.
        $combined = collect($this->getJson("/api/admin/events/{$event->id}/report-attendees")->json('data.attendees'))->keyBy('name');
        $this->assertSame(['present', 'present'], array_column($combined['Alice']['days'], 'status'));
        $this->assertSame(['present', 'not_yet'], array_column($combined['Bob']['days'], 'status'));

        // Dashboard: Day 1 and Day 2 separately.
        $dashboard = $this->getJson('/api/admin/dashboard')->assertOk()->json();
        $this->assertSame([[1, 2], [2, 1]], array_map(fn ($day) => [$day['day_number'], $day['present']], $dashboard['daily']));
        $this->assertSame(['date' => '2030-03-11', 'registered' => 3, 'present' => 1], $dashboard['today']);
        $this->assertSame(2, $dashboard['check_ins']);

        // Reports list and the check-in desk carry the same days; the desk opens on today.
        $listed = collect($this->getJson('/api/admin/reports')->json('data'))->firstWhere('id', $event->id);
        $this->assertSame([2, 1], array_column($listed['days'], 'present'));
        $this->getJson("/api/admin/events/{$event->id}/check-ins")
            ->assertJsonPath('data.date', '2030-03-11')->assertJsonPath('data.summary.expected', 3)->assertJsonPath('data.summary.checked_in', 1);
        $this->getJson("/api/admin/events/{$event->id}/check-ins?date=2030-03-10")->assertJsonPath('data.summary.checked_in', 2);
        $this->getJson("/api/admin/events/{$event->id}/check-ins?date=all")->assertJsonCount(3, 'data.check_ins');
    }
}
