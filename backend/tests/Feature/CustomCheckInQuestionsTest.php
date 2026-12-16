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

class CustomCheckInQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTIONS = [
        ['id' => 'photo', 'type' => 'yes_no', 'label' => 'May we post photos of you?', 'required' => true, 'maps_to' => 'photo_consent'],
        ['id' => 'session', 'type' => 'choice', 'label' => 'Which session was most useful?', 'label_km' => 'វគ្គណាមានប្រយោជន៍ជាងគេ?', 'options' => ['Morning', 'Afternoon'], 'required' => true],
        ['id' => 'rating', 'type' => 'rating', 'label' => 'How was the venue?', 'required' => true],
        ['id' => 'ideas', 'type' => 'text', 'label' => 'Anything we should change?', 'required' => false],
    ];

    private function event(array $settings = []): Event
    {
        return Event::create(['name' => 'Green Day', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(6), 'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'published', 'form_config' => ['settings' => ['ask_after_check_in' => true, 'after_check_in_questions' => self::QUESTIONS, ...$settings]]]);
    }

    private function checkedIn(Event $event): Registration
    {
        $registration = Registration::create(['user_id' => User::factory()->create()->id, 'event_id' => $event->id, 'event_name' => $event->name, 'event_date' => $event->starts_at, 'event_location' => $event->location, 'full_name' => 'Dara Sok', 'qr_token' => (string) Str::uuid(), 'status' => 'checked_in']);
        CheckIn::create(['registration_id' => $registration->id, 'checked_in_at' => now()]);

        return $registration;
    }

    public function test_organisers_save_their_own_questions_and_bad_ones_are_refused(): void
    {
        $owner = User::factory()->create(['role' => 'event_admin']);
        $event = Event::create(['name' => 'Green Day', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(6), 'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'draft', 'created_by' => $owner->id]);
        Sanctum::actingAs($owner);
        $save = fn (array $questions) => $this->putJson("/api/admin/events/{$event->id}/form-builder", ['fields' => [], 'config' => ['settings' => ['ask_after_check_in' => true, 'after_check_in_questions' => $questions]]]);

        $save(self::QUESTIONS)->assertOk();
        $this->assertSame(['photo', 'session', 'rating', 'ideas'], array_column($event->fresh()->afterCheckInQuestions(), 'id'));

        $save([['id' => 'x', 'type' => 'essay', 'label' => 'Bad type', 'required' => true]])->assertUnprocessable()->assertJsonValidationErrors(['config.settings.after_check_in_questions.0.type']);
        $save([['id' => 'same', 'type' => 'text', 'label' => 'One'], ['id' => 'same', 'type' => 'text', 'label' => 'Two']])->assertUnprocessable();
        $save(array_map(fn ($i) => ['id' => "q{$i}", 'type' => 'text', 'label' => "Question {$i}"], range(1, 11)))->assertUnprocessable();
    }

    public function test_every_setting_on_the_settings_tab_is_saved(): void
    {
        $owner = User::factory()->create(['role' => 'admin']);
        $event = Event::create(['name' => 'Green Day', 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(10)->addHours(6), 'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'draft']);
        Sanctum::actingAs($owner);
        $settings = [
            'registration_start' => now()->toDateString(), 'registration_end' => now()->addDays(5)->toDateString(), 'allow_user_edit' => false,
            'max_participants' => 40, 'one_per_account' => false, 'success_message' => 'See you there!', 'show_privacy_policy' => true,
            'require_agreement' => true, 'terms_url' => 'https://example.org/terms', 'ask_after_check_in' => true, 'gift_enabled' => true, 'gift_name' => 'Tote bag', 'gift_stock' => 30,
        ];

        $this->putJson("/api/admin/events/{$event->id}/form-builder", ['fields' => [], 'config' => ['settings' => $settings]])->assertOk();

        $this->assertSame($settings, array_intersect_key($event->fresh()->form_config['settings'], $settings));
        $this->putJson("/api/admin/events/{$event->id}/form-builder", ['fields' => [], 'config' => ['settings' => ['max_participants' => 0, 'terms_url' => 'not a link']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['config.settings.max_participants', 'config.settings.terms_url']);
    }

    public function test_attendees_answer_every_kind_of_question_on_their_pass(): void
    {
        $registration = $this->checkedIn($this->event());
        Sanctum::actingAs($registration->user);

        $this->getJson("/api/registrations/{$registration->id}")->assertOk()
            ->assertJsonCount(4, 'data.after_check_in.questions')
            ->assertJsonPath('data.after_check_in.questions.1.label_km', 'វគ្គណាមានប្រយោជន៍ជាងគេ?');

        $this->putJson("/api/registrations/{$registration->id}/after-check-in", ['answers' => ['photo' => false, 'session' => 'Afternoon', 'rating' => 4, 'ideas' => '  More shade  ']])->assertOk()
            ->assertJsonPath('data.after_check_in.answers.session', 'Afternoon')
            ->assertJsonPath('data.after_check_in.answers.rating', 4)
            ->assertJsonPath('data.after_check_in.answers.ideas', 'More shade')
            ->assertJsonPath('data.after_check_in.answers.photo', false);

        // A question tied to photo consent still updates that column, which the desk and exports read.
        $this->assertFalse($registration->fresh()->photo_consent);
        $this->assertSame(['session' => 'Afternoon', 'rating' => 4, 'ideas' => 'More shade'], $registration->fresh()->after_check_in_answers);
    }

    public function test_answers_are_checked_against_each_question(): void
    {
        $registration = $this->checkedIn($this->event());
        Sanctum::actingAs($registration->user);
        $answer = fn (array $answers) => $this->putJson("/api/registrations/{$registration->id}/after-check-in", ['answers' => $answers]);

        $answer(['photo' => true, 'session' => 'Evening', 'rating' => 9])->assertUnprocessable()->assertJsonValidationErrors(['answers.session', 'answers.rating']);
        $answer(['photo' => true, 'rating' => 3])->assertUnprocessable()->assertJsonValidationErrors(['answers.session'])
            ->assertJsonFragment(['answers.session' => ['Please answer: Which session was most useful?']]);
        // The optional text question can be left out.
        $answer(['photo' => true, 'session' => 'Morning', 'rating' => 5])->assertOk()->assertJsonPath('data.after_check_in.answers.ideas', null);
    }

    public function test_the_desk_shows_every_answer_for_its_export(): void
    {
        $event = $this->event();
        $registration = $this->checkedIn($event);
        Sanctum::actingAs($registration->user);
        $this->putJson("/api/registrations/{$registration->id}/after-check-in", ['answers' => ['photo' => true, 'session' => 'Morning', 'rating' => 3]])->assertOk();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson("/api/admin/events/{$event->id}/check-ins?date=all")->assertOk()
            ->assertJsonCount(4, 'data.after_check_in.questions')
            ->assertJsonPath('data.check_ins.0.after_answers.session', 'Morning')
            ->assertJsonPath('data.check_ins.0.after_answers.photo', true);
    }

    public function test_events_without_their_own_questions_keep_the_photo_and_gift_pair(): void
    {
        $event = Event::create(['name' => 'Old Event', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(6), 'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'published', 'form_config' => ['settings' => ['ask_after_check_in' => true]]]);

        $this->assertSame(['photo', 'gift'], array_column($event->afterCheckInQuestions(), 'id'));
        $event->update(['form_config' => ['settings' => ['ask_after_check_in' => true, 'gift_enabled' => true]]]);
        $this->assertSame(['photo'], array_column($event->fresh()->afterCheckInQuestions(), 'id'));
    }
}
