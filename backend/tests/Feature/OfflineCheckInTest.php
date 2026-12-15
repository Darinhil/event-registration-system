<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineCheckInTest extends TestCase
{
    use RefreshDatabase;

    private function event(array $overrides = []): Event
    {
        return Event::create(['name' => 'Green Day', 'starts_at' => now()->subHours(2), 'ends_at' => now()->addHours(6), 'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'published', ...$overrides]);
    }

    private function register(Event $event, string $name = 'Dara Sok'): Registration
    {
        return Registration::create(['user_id' => User::factory()->create()->id, 'event_id' => $event->id, 'event_name' => $event->name, 'event_date' => $event->starts_at, 'event_location' => $event->location, 'full_name' => $name, 'phone' => '012 345 678', 'registration_code' => 'GD-'.Str::random(5), 'qr_token' => (string) Str::uuid(), 'status' => 'confirmed']);
    }

    private function staff(string $name = 'Desk One'): User
    {
        $user = User::factory()->create(['role' => 'admin', 'name' => $name]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_the_guest_list_has_what_the_desk_needs_and_never_the_pass_code_itself(): void
    {
        $event = $this->event();
        $registration = $this->register($event);
        $this->staff();

        $guests = $this->getJson("/api/admin/events/{$event->id}/offline-guests")->assertOk()
            ->assertJsonPath('data.event.day', Event::today())
            ->json('data.guests');

        $this->assertSame([[
            'id' => $registration->id, 'code' => $registration->registration_code, 'token_hash' => hash('sha256', $registration->qr_token),
            'name' => 'Dara Sok', 'phone' => '012 345 678', 'status' => 'confirmed', 'checked_in_at' => null,
        ]], $guests);
        $this->assertStringNotContainsString($registration->qr_token, json_encode($guests));
        $this->assertDatabaseHas('activity_logs', ['action' => 'check_in.offline_list_saved', 'subject_label' => 'Green Day']);
    }

    public function test_scans_saved_offline_upload_with_the_time_they_were_made(): void
    {
        $event = $this->event();
        $registration = $this->register($event);
        $this->staff();
        $scannedAt = now()->subMinutes(40)->startOfSecond();

        $this->postJson("/api/admin/events/{$event->id}/offline-check-ins", ['scans' => [['client_id' => 'a1', 'registration_id' => $registration->id, 'scanned_at' => $scannedAt->toIso8601String(), 'photo_consent' => true]]])
            ->assertOk()->assertJsonPath('data.0.result', 'checked_in')->assertJsonPath('data.0.checked_in_by', 'Desk One');

        $checkIn = CheckIn::where('registration_id', $registration->id)->sole();
        $this->assertTrue($checkIn->checked_in_at->equalTo($scannedAt));
        $this->assertTrue($registration->fresh()->photo_consent);
        $this->assertDatabaseHas('activity_logs', ['action' => 'check_in.created']);
    }

    public function test_someone_scanned_at_two_offline_desks_is_checked_in_once_and_the_second_desk_is_told(): void
    {
        $event = $this->event();
        $registration = $this->register($event);
        $this->staff('Desk One');
        $scan = fn (string $id) => ['client_id' => $id, 'registration_id' => $registration->id, 'scanned_at' => now()->subMinutes(5)->toIso8601String()];
        $this->postJson("/api/admin/events/{$event->id}/offline-check-ins", ['scans' => [$scan('a1')]])->assertOk();

        $this->staff('Desk Two');
        $this->postJson("/api/admin/events/{$event->id}/offline-check-ins", ['scans' => [$scan('b1')]])->assertOk()
            ->assertJsonPath('data.0.result', 'already')
            ->assertJsonPath('data.0.message', 'Already checked in by Desk One.');
        // Re-sending a scan (a dropped connection mid-upload) changes nothing either.
        $this->postJson("/api/admin/events/{$event->id}/offline-check-ins", ['scans' => [$scan('a1')]])->assertOk()->assertJsonPath('data.0.result', 'already');

        $this->assertSame(1, CheckIn::where('registration_id', $registration->id)->count());
    }

    public function test_scans_are_refused_for_other_events_cancelled_registrations_and_after_the_last_day(): void
    {
        // Check-in goes by day, as online: a scan on the event's own day counts, one on a later day does not.
        $event = $this->event(['starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHours(8)]);
        $other = $this->register($this->event());
        $cancelled = $this->register($event, 'Cancelled Person');
        $cancelled->update(['status' => 'cancelled']);
        $late = $this->register($event, 'Late Person');
        $this->staff();

        $results = $this->postJson("/api/admin/events/{$event->id}/offline-check-ins", ['scans' => [
            ['client_id' => '1', 'registration_id' => $other->id, 'scanned_at' => now()->subHours(2)->toIso8601String()],
            ['client_id' => '2', 'registration_id' => $cancelled->id, 'scanned_at' => now()->subHours(2)->toIso8601String()],
            ['client_id' => '3', 'registration_id' => $late->id, 'scanned_at' => now()->subMinutes(10)->toIso8601String()],
        ]])->assertOk()->json('data');

        $this->assertSame(['refused', 'refused', 'refused'], array_column($results, 'result'));
        $this->assertSame('The event had ended when this was scanned.', $results[2]['message']);
        $this->assertSame(0, CheckIn::count());
    }

    public function test_only_the_events_organisers_can_take_its_guest_list(): void
    {
        $event = $this->event(['created_by' => User::factory()->create(['role' => 'event_admin'])->id]);
        $this->register($event);

        Sanctum::actingAs(User::factory()->create(['role' => 'event_admin']));
        $this->getJson("/api/admin/events/{$event->id}/offline-guests")->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));
        $this->getJson("/api/admin/events/{$event->id}/offline-guests")->assertForbidden();
    }
}
