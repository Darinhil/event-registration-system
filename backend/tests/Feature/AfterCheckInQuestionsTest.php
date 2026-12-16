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

class AfterCheckInQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private function event(bool $asks = true): Event
    {
        return Event::create([
            'name' => 'Green Day',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(6),
            'location' => 'Phnom Penh',
            'capacity' => 50,
            'enabled_fields' => [],
            'status' => 'published',
            'form_config' => ['settings' => ['ask_after_check_in' => $asks]],
        ]);
    }

    private function register(User $attendee, Event $event, bool $checkedIn = true): Registration
    {
        $registration = Registration::create([
            'user_id' => $attendee->id,
            'event_id' => $event->id,
            'event_name' => $event->name,
            'event_date' => $event->starts_at,
            'event_location' => $event->location,
            'full_name' => 'Dara Sok',
            'qr_token' => (string) Str::uuid(),
            'status' => $checkedIn ? 'checked_in' : 'confirmed',
            'photo_consent' => true,
        ]);
        if ($checkedIn) CheckIn::create(['registration_id' => $registration->id, 'checked_in_at' => now()]);

        return $registration;
    }

    public function test_checked_in_attendee_answers_and_the_pass_shows_it(): void
    {
        $attendee = User::factory()->create();
        $registration = $this->register($attendee, $this->event());
        Sanctum::actingAs($attendee);

        $this->getJson("/api/registrations/{$registration->id}")->assertOk()
            ->assertJsonPath('data.ask_after_check_in', true)
            ->assertJsonPath('data.after_check_in_answered_at', null);

        $this->putJson("/api/registrations/{$registration->id}/after-check-in", ['photo_consent' => false, 'gift_received' => true])->assertOk()
            ->assertJsonPath('data.photo_consent', false)
            ->assertJsonPath('data.gift_received', true);

        $this->assertNotNull($registration->fresh()->after_check_in_answered_at);
    }

    public function test_both_answers_are_required(): void
    {
        $attendee = User::factory()->create();
        $registration = $this->register($attendee, $this->event());
        Sanctum::actingAs($attendee);

        $this->putJson("/api/registrations/{$registration->id}/after-check-in", ['photo_consent' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['answers.gift']);
        $this->assertNull($registration->fresh()->after_check_in_answered_at);
    }

    public function test_questions_wait_for_check_in_and_only_events_that_ask(): void
    {
        $attendee = User::factory()->create();
        Sanctum::actingAs($attendee);
        $notYet = $this->register($attendee, $this->event(), checkedIn: false);
        $notAsked = $this->register(User::factory()->create(), $this->event(asks: false));
        $notAsked->update(['user_id' => $attendee->id]);
        $answers = ['photo_consent' => true, 'gift_received' => true];

        $this->putJson("/api/registrations/{$notYet->id}/after-check-in", $answers)->assertUnprocessable()->assertJsonValidationErrors(['registration']);
        $this->putJson("/api/registrations/{$notAsked->id}/after-check-in", $answers)->assertStatus(422);
    }

    public function test_only_the_attendee_can_answer_for_their_registration(): void
    {
        $registration = $this->register(User::factory()->create(), $this->event());
        Sanctum::actingAs(User::factory()->create());

        $this->putJson("/api/registrations/{$registration->id}/after-check-in", ['photo_consent' => true, 'gift_received' => true])->assertForbidden();
    }

    public function test_check_in_desk_shows_each_answer_and_totals(): void
    {
        $event = $this->event();
        $answered = $this->register(User::factory()->create(), $event);
        $answered->update(['photo_consent' => true, 'gift_received' => true, 'after_check_in_answered_at' => now()]);
        $this->register(User::factory()->create(), $event);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $response = $this->getJson("/api/admin/events/{$event->id}/check-ins?date=all")->assertOk()
            ->assertJsonPath('data.after_check_in.enabled', true)
            ->assertJsonPath('data.after_check_in.answered', 1)
            ->assertJsonPath('data.after_check_in.photos_yes', 1)
            ->assertJsonPath('data.after_check_in.gift_yes', 1)
            ->assertJsonPath('data.after_check_in.questions.1.id', 'gift');

        $rows = collect($response->json('data.check_ins'))->keyBy('registration_id');
        $this->assertTrue($rows[$answered->id]['gift_received']);
        $this->assertTrue($rows[$answered->id]['answered_after_check_in']);
    }
}
