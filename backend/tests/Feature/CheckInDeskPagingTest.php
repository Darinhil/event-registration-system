<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckInDeskPagingTest extends TestCase
{
    use RefreshDatabase;

    /** An event on today with $registered people, the first $checkedIn of them checked in one second apart. */
    private function event(int $registered, int $checkedIn, string $prefix = 'BD'): Event
    {
        $event = Event::create(['name' => 'Big Day', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(6), 'location' => 'Phnom Penh', 'capacity' => 500, 'enabled_fields' => [], 'status' => 'published']);
        $user = User::factory()->create();
        foreach (range(1, $registered) as $i) {
            $registration = Registration::create(['user_id' => $user->id, 'event_id' => $event->id, 'event_name' => $event->name, 'event_date' => $event->starts_at, 'event_location' => $event->location, 'full_name' => "Person {$i}", 'registration_code' => "{$prefix}-{$i}", 'qr_token' => (string) Str::uuid(), 'status' => 'confirmed']);
            if ($i <= $checkedIn) CheckIn::create(['registration_id' => $registration->id, 'checked_in_at' => now()->subSeconds(1000 - $i)]);
        }

        return $event;
    }

    public function test_totals_are_exact_while_the_log_comes_fifty_at_a_time_newest_first(): void
    {
        $event = $this->event(130, 120);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $first = $this->getJson("/api/admin/events/{$event->id}/check-ins")->assertOk()->json('data');
        $this->assertSame(['expected' => 130, 'checked_in' => 120, 'remaining' => 10], array_intersect_key($first['summary'], array_flip(['expected', 'checked_in', 'remaining'])));
        $this->assertCount(50, $first['check_ins']);
        $this->assertSame('Person 120', $first['check_ins'][0]['name']);
        $this->assertSame(['total' => 120, 'has_more' => true, 'page_size' => 50], $first['log']);

        // "Load older" continues from the oldest one shown, without gaps or repeats.
        $names = collect($first['check_ins'])->pluck('name');
        $cursor = collect($first['check_ins'])->last();
        do {
            $page = $this->getJson("/api/admin/events/{$event->id}/check-ins?".http_build_query(['before_at' => $cursor['checked_in_at'], 'before_id' => $cursor['id']]))->assertOk()->json('data');
            $names = $names->merge(collect($page['check_ins'])->pluck('name'));
            $cursor = collect($page['check_ins'])->last();
        } while ($page['log']['has_more']);

        $this->assertSame(collect(range(120, 1))->map(fn ($i) => "Person {$i}")->all(), $names->all());
    }

    public function test_the_live_refresh_returns_only_newer_check_ins(): void
    {
        $event = $this->event(5, 3);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $newest = $this->getJson("/api/admin/events/{$event->id}/check-ins")->json('data.check_ins.0.id');

        $this->postJson('/api/check-ins', ['credential' => 'BD-5'])->assertCreated();

        $fresh = $this->getJson("/api/admin/events/{$event->id}/check-ins?after_id={$newest}")->assertOk()->json('data');
        $this->assertSame(['Person 5'], collect($fresh['check_ins'])->pluck('name')->all());
        $this->assertSame(4, $fresh['summary']['checked_in']);
    }

    public function test_the_export_gets_every_check_in_of_the_day(): void
    {
        $event = $this->event(80, 75);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->getJson("/api/admin/events/{$event->id}/check-ins?full=1")->assertOk()->assertJsonCount(75, 'data.check_ins')->assertJsonPath('data.log.has_more', false);
    }

    public function test_the_desk_runs_a_fixed_number_of_queries_however_big_the_event(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $count = function (Event $event): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson("/api/admin/events/{$event->id}/check-ins")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->assertSame($count($this->event(10, 10, 'SMALL')), $count($this->event(120, 120, 'LARGE')));
    }
}
