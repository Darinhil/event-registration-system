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

class NoShowHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $name, int $daysAgo, array $extra = []): Event
    {
        return Event::create(array_merge(['name' => $name, 'starts_at' => now()->subDays($daysAgo)->subHours(3), 'ends_at' => now()->subDays($daysAgo), 'location' => 'Phnom Penh', 'capacity' => 100, 'enabled_fields' => [], 'status' => 'published'], $extra));
    }

    private function register(User $user, Event $event, bool $attended = false): Registration
    {
        $registration = Registration::create(['user_id' => $user->id, 'event_id' => $event->id, 'event_name' => $event->name, 'event_date' => $event->starts_at, 'event_location' => $event->location, 'full_name' => $user->name, 'registration_code' => 'NS-'.Str::random(8), 'qr_token' => (string) Str::uuid(), 'status' => 'confirmed']);
        if ($attended) CheckIn::create(['registration_id' => $registration->id, 'checked_in_at' => $event->starts_at->copy()->addMinutes(10)]);

        return $registration;
    }

    private function history(Event $event, string $email): array
    {
        $user = collect($this->getJson("/api/admin/users?event_id={$event->id}&per_page=100")->assertOk()->json('data'))->firstWhere('email', $email);

        return $user['attendance_history'];
    }

    public function test_each_registrant_carries_how_many_of_their_recent_finished_events_they_missed(): void
    {
        $person = User::factory()->create(['email' => 'often.away@example.com']);
        $this->register($person, $this->event('Attended', 30), attended: true);
        $this->register($person, $this->event('Missed one', 20));
        $this->register($person, $this->event('Missed two', 10));
        // Not counted: still to come, a draft, a cancelled event.
        $upcoming = $this->event('Next week', -7, ['starts_at' => now()->addDays(7), 'ends_at' => now()->addDays(7)->addHours(3)]);
        $this->register($person, $upcoming);
        $this->register($person, $this->event('Draft', 5, ['status' => 'draft']));
        $this->register($person, $this->event('Called off', 4, ['status' => 'cancelled']));

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->assertSame(['events' => 3, 'missed' => 2], $this->history($upcoming, 'often.away@example.com'));
    }

    public function test_only_the_latest_five_finished_events_count(): void
    {
        $person = User::factory()->create(['email' => 'reformed@example.com']);
        foreach (range(10, 6) as $daysAgo) $this->register($person, $this->event("Old {$daysAgo}", $daysAgo * 10));
        foreach (range(5, 1) as $daysAgo) $latest = $this->register($person, $this->event("Recent {$daysAgo}", $daysAgo), attended: $daysAgo !== 1);

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->assertSame(['events' => 5, 'missed' => 1], $this->history($latest->event, 'reformed@example.com'));
    }

    public function test_an_event_admin_only_sees_the_record_at_their_own_events(): void
    {
        $organiser = User::factory()->create(['role' => 'event_admin']);
        $person = User::factory()->create(['email' => 'shared@example.com']);
        $mine = $this->event('Mine', 3, ['created_by' => $organiser->id]);
        $this->register($person, $mine, attended: true);
        // Someone else's events stay private, missed or not.
        $this->register($person, $this->event('Theirs A', 8));
        $this->register($person, $this->event('Theirs B', 9));

        Sanctum::actingAs($organiser);
        $this->assertSame(['events' => 1, 'missed' => 0], $this->history($mine, 'shared@example.com'));
    }
}
