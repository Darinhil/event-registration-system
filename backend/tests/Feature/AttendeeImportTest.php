<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** An Excel/CSV list of people checked against an event's registrations, then applied only where certain. */
class AttendeeImportTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Phnom_Penh';

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => self::TZ]);
        $this->travelTo(Carbon::parse('2030-03-11 09:00', self::TZ));
        $this->event = Event::create([
            'name' => 'Youth Forum', 'location' => 'Phnom Penh', 'capacity' => 100, 'enabled_fields' => [], 'status' => 'published',
            'starts_at' => Carbon::parse('2030-03-10 08:00', self::TZ)->utc(), 'ends_at' => Carbon::parse('2030-03-12 17:00', self::TZ)->utc(),
        ]);
    }

    private function registration(array $attributes = [], ?User $user = null): Registration
    {
        $user ??= User::factory()->create(['email' => $attributes['email'] ?? null, 'phone' => $attributes['phone'] ?? null]);

        return Registration::create([
            'user_id' => $user->id, 'event_id' => $this->event->id, 'event_name' => $this->event->name, 'event_date' => $this->event->starts_at,
            'registration_code' => 'YF-'.Str::upper(Str::random(5)), 'qr_token' => (string) Str::uuid(), 'status' => 'confirmed', ...$attributes,
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function preview(array $rows): array
    {
        return $this->postJson("/api/admin/events/{$this->event->id}/attendee-import/preview", ['rows' => $rows])->assertOk()->json('data');
    }

    private function row(array $report, int $row): array
    {
        return collect($report['rows'])->firstWhere('row', $row);
    }

    public function test_the_report_sorts_people_into_matched_not_found_duplicate_review_and_issues(): void
    {
        $dara = $this->registration(['full_name' => 'Sok Dara', 'phone' => '012 345 678', 'email' => 'dara@example.com']);
        $this->registration(['full_name' => 'Chan Vanna', 'phone' => '097 111 222', 'email' => 'vanna@example.com']);
        // Registered twice for the event from two accounts.
        $this->registration(['full_name' => 'Keo Sophea', 'phone' => '011 222 333', 'email' => 'sophea@example.com']);
        $this->registration(['full_name' => 'KEO Sophea', 'phone' => '+855 11 222 333', 'email' => 'sophea2@example.com']);
        // Registered from a parent's account: self check-in can't find it.
        $parent = User::factory()->create(['name' => 'Lim Sopheap', 'email' => 'parent@example.com']);
        $this->registration(['full_name' => 'Lim Nita', 'phone' => '088 765 432', 'email' => null], $parent);
        $this->registration(['full_name' => 'Cancelled Person', 'phone' => '015 555 555', 'status' => 'cancelled']);
        User::factory()->create(['phone' => '070 707 070', 'email' => null]);

        $this->admin();
        $report = $this->preview([
            ['row' => 2, 'full_name' => 'DARA Sok', 'phone' => '+855 12 345 678'],
            ['row' => 3, 'full_name' => 'Sok Dara', 'phone' => '12345678'],
            ['row' => 4, 'full_name' => 'Keo Sophea', 'phone' => '011222333'],
            ['row' => 5, 'full_name' => 'Somebody Else', 'phone' => '097 111 222'],
            ['row' => 6, 'full_name' => 'Unknown Visitor', 'phone' => '070 707 070'],
            ['row' => 7, 'full_name' => 'Lim Nita', 'phone' => '088765432'],
            ['row' => 8, 'full_name' => 'Cancelled Person', 'phone' => '015555555'],
            ['row' => 9, 'full_name' => '', 'phone' => 'n/a', 'email' => 'not-an-email'],
        ]);

        $this->assertSame('matched', $this->row($report, 2)['status']);
        $this->assertSame($dara->id, $this->row($report, 2)['registration']['id']);
        $this->assertTrue($this->row($report, 2)['can_apply']);
        $this->assertSame('duplicate', $this->row($report, 3)['status']);
        $this->assertSame(2, $this->row($report, 3)['duplicate_of_row']);
        $this->assertSame('duplicate', $this->row($report, 4)['status']);
        $this->assertCount(2, $this->row($report, 4)['candidates']);
        $this->assertSame('review', $this->row($report, 5)['status']);
        $this->assertSame('not_found', $this->row($report, 6)['status']);
        $this->assertStringContainsString('have an account', implode(' ', $this->row($report, 6)['reasons']));
        $this->assertSame('issue', $this->row($report, 7)['status']);
        $this->assertTrue($this->row($report, 7)['can_apply']);
        $this->assertStringContainsString('parent@example.com', implode(' ', $this->row($report, 7)['reasons']));
        $this->assertSame('issue', $this->row($report, 8)['status']);
        $this->assertFalse($this->row($report, 8)['can_apply']);
        $this->assertSame('invalid', $this->row($report, 9)['status']);
        $this->assertSame(['matched' => 1, 'issue' => 2, 'duplicate' => 2, 'review' => 1, 'not_found' => 1, 'invalid' => 1, 'total' => 8], $report['summary']);

        // Checking the list changes nothing.
        $this->assertSame(0, CheckIn::count());
    }

    public function test_a_persons_own_email_account_is_not_reported_as_someone_elses(): void
    {
        // The list only has a phone and the account only an email: nothing to compare, so the name decides.
        $own = User::factory()->create(['name' => 'Rina', 'email' => 'rina@example.com', 'phone' => null]);
        $this->registration(['full_name' => 'Touch Rina', 'phone' => '015 444 555', 'email' => 'rina@example.com'], $own);
        $this->admin();

        $row = $this->row($this->preview([['row' => 2, 'full_name' => 'Touch Rina', 'phone' => '+855 15 444 555']]), 2);
        $this->assertSame('matched', $row['status']);
        $this->assertSame([], $row['reasons']);
    }

    public function test_a_large_list_is_matched_quickly(): void
    {
        $user = User::factory()->create(['name' => 'Bulk Organiser']);
        $rows = [];
        foreach (range(0, 1499) as $i) {
            $phone = sprintf('0%02d %03d %03d', 10 + $i % 89, 100 + intdiv($i, 89), $i % 1000);
            Registration::insert(['user_id' => $user->id, 'event_id' => $this->event->id, 'event_name' => $this->event->name, 'event_date' => $this->event->starts_at, 'full_name' => "Person {$i}", 'phone' => $phone, 'phone_normalized' => \App\Support\Identity::phone($phone), 'registration_code' => "BIG-{$i}", 'qr_token' => (string) Str::uuid(), 'status' => 'confirmed', 'photo_consent' => false, 'created_at' => now(), 'updated_at' => now()]);
            $rows[] = ['row' => $i + 2, 'phone' => '+855 '.substr(str_replace(' ', '', $phone), 1)];
        }
        $this->admin();

        $started = microtime(true);
        $report = $this->preview($rows);
        $this->assertLessThan(15, microtime(true) - $started, 'Matching 1500 rows should take seconds, not minutes.');
        $this->assertSame(1500, $report['summary']['issue']);
    }

    public function test_a_shared_family_phone_without_a_name_needs_review(): void
    {
        $this->registration(['full_name' => 'Sok Dara', 'phone' => '012 345 678']);
        $this->registration(['full_name' => 'Sok Bopha', 'phone' => '012345678']);
        $this->admin();

        $this->assertSame('review', $this->row($this->preview([['row' => 2, 'phone' => '012 345 678']]), 2)['status']);
    }

    public function test_applying_checks_in_confident_matches_for_each_day_without_duplicates_or_lost_history(): void
    {
        $dara = $this->registration(['full_name' => 'Sok Dara', 'phone' => '012 345 678', 'email' => null]);
        $vanna = $this->registration(['full_name' => 'Chan Vanna', 'phone' => '097 111 222', 'registration_code' => null]);
        $this->registration(['full_name' => 'Keo Sophea', 'phone' => '011 222 333']);
        $earlier = CheckIn::create(['registration_id' => $dara->id, 'attendance_date' => '2030-03-10', 'checked_in_at' => now()->subDay()]);
        $this->admin();
        $rows = [
            ['row' => 2, 'full_name' => 'Sok Dara', 'phone' => '+85512345678', 'email' => 'dara@example.com'],
            ['row' => 3, 'full_name' => 'Chan Vanna', 'phone' => '097111222'],
            ['row' => 4, 'full_name' => 'Somebody Else', 'phone' => '011 222 333'],
        ];
        $apply = fn (array $options) => $this->postJson("/api/admin/events/{$this->event->id}/attendee-import/apply", ['rows' => $rows, ...$options]);

        // Day 1 for Dara is already recorded; it is kept and not duplicated.
        $result = $apply(['check_in_date' => '2030-03-10', 'fill_missing_contact' => true])->assertOk()->json('data');
        $this->assertSame(['applied' => 2, 'checked_in' => 1, 'already_checked_in' => 1, 'updated' => 2, 'skipped' => 1], $result['summary']);
        $this->assertSame('dara@example.com', $dara->fresh()->email);
        $this->assertSame('012 345 678', $dara->fresh()->phone);
        $this->assertNotNull($vanna->fresh()->registration_code);
        $this->assertTrue($earlier->is(CheckIn::where('registration_id', $dara->id)->where('attendance_date', '2030-03-10')->sole()));

        // Day 2 is a separate check-in on the same registration; applying again adds nothing.
        $apply(['check_in_date' => '2030-03-11'])->assertOk()->assertJsonPath('data.summary.checked_in', 2);
        $apply(['check_in_date' => '2030-03-11'])->assertOk()->assertJsonPath('data.summary.checked_in', 0);
        $this->assertSame(['2030-03-10', '2030-03-11'], CheckIn::where('registration_id', $dara->id)->orderBy('attendance_date')->get()->map->attendanceDay()->all());
        $this->assertSame(2, CheckIn::where('registration_id', $vanna->id)->count());
        $this->assertSame(0, CheckIn::whereHas('registration', fn ($q) => $q->where('full_name', 'Keo Sophea'))->count());
        $this->assertSame(3, Registration::count());

        // Days that haven't happened or aren't part of the event are refused.
        $apply(['check_in_date' => '2030-03-12'])->assertStatus(422)->assertJsonValidationErrors('check_in_date');
        $apply(['check_in_date' => '2030-04-01'])->assertStatus(422)->assertJsonValidationErrors('check_in_date');
    }

    public function test_only_organisers_of_the_event_can_import(): void
    {
        $this->event->update(['created_by' => User::factory()->create(['role' => 'event_admin'])->id]);
        Sanctum::actingAs(User::factory()->create(['role' => 'event_admin']));
        $this->postJson("/api/admin/events/{$this->event->id}/attendee-import/preview", ['rows' => [['full_name' => 'Sok Dara']]])->assertForbidden();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/admin/events/{$this->event->id}/attendee-import/preview", ['rows' => [['full_name' => 'Sok Dara']]])->assertForbidden();
    }
}
