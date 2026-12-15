<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\FormField;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckInFlowTest extends TestCase
{
    use RefreshDatabase;

    private function event(): Event
    {
        return Event::create([
            'name' => 'Community Tech Summit',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeek()->addHours(8),
            'location' => 'Phnom Penh',
            'capacity' => 50,
            'enabled_fields' => [],
            'status' => 'published',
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

    public function test_preview_returns_form_answers_for_a_scanned_token(): void
    {
        $attendee = User::factory()->create();
        $event = $this->event();
        $shirt = FormField::create(['event_id' => $event->id, 'label' => 'T-shirt Size', 'type' => 'select', 'options' => ['S', 'M', 'L'], 'sort_order' => 0]);
        $registration = $this->register($attendee, $event, [
            'full_name' => 'Sokha Leng',
            'email' => 'sokha@example.com',
            'form_data' => [$shirt->id => 'M'],
        ]);
        Sanctum::actingAs($attendee);

        $response = $this->postJson('/api/check-ins/preview', ['qr_token' => $registration->qr_token]);

        $response->assertOk();
        $data = $response->json('data');
        $this->assertSame('Sokha Leng', $data['full_name']);
        $this->assertSame($event->id, $data['event_id']);
        $this->assertSame('M', $data['form_values']['T-shirt Size']);
    }

    public function test_preview_rejects_unknown_tokens(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/check-ins/preview', ['qr_token' => (string) Str::uuid()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('qr_token');
    }

    public function test_attendee_cannot_preview_another_attendees_registration(): void
    {
        $event = $this->event();
        $registration = $this->register(User::factory()->create(), $event, ['full_name' => 'Someone Else']);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/check-ins/preview', ['qr_token' => $registration->qr_token])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson('/api/check-ins/preview', ['qr_token' => $registration->qr_token])->assertOk();
    }

    public function test_admin_lookup_returns_form_answers_and_staff_route_is_protected(): void
    {
        $event = $this->event();
        $org = FormField::create(['event_id' => $event->id, 'label' => 'Organization', 'type' => 'text', 'sort_order' => 0]);
        $registration = $this->register(User::factory()->create(), $event, [
            'full_name' => 'Dara Chan',
            'form_data' => [$org->id => 'NGO Cambodia'],
        ]);

        // Attendees must not reach the admin lookup.
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/admin/check-ins/lookup', ['qr_token' => $registration->qr_token])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $response = $this->postJson('/api/admin/check-ins/lookup', ['qr_token' => $registration->qr_token]);

        $response->assertOk();
        $data = $response->json('data');
        $this->assertSame('Dara Chan', $data['full_name']);
        $this->assertSame('NGO Cambodia', $data['form_values']['Organization']);
        $this->assertArrayNotHasKey('form_data', $data);
    }

    public function test_attendee_can_check_in_and_admin_sees_them_in_the_log(): void
    {
        $attendee = User::factory()->create();
        $event = $this->event();
        $registration = $this->register($attendee, $event, ['full_name' => 'Sokha Leng']);
        Sanctum::actingAs($attendee);
        $entrance = $event->checkInQrToken();

        $this->postJson('/api/check-ins', ['qr_token' => $registration->qr_token, 'entrance_token' => $entrance])
            ->assertCreated()
            ->assertJsonPath('check_in.registration_id', $registration->id);

        // A second scan of the same token must not create a duplicate.
        $this->postJson('/api/check-ins', ['qr_token' => $registration->qr_token, 'entrance_token' => $entrance])
            ->assertStatus(422)
            ->assertJsonValidationErrors('qr_token');

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $response = $this->getJson("/api/admin/events/{$event->id}/check-ins");

        $response->assertOk();
        $payload = $response->json('data');
        $this->assertSame($event->id, $payload['event']['id']);
        $this->assertSame(1, $payload['summary']['expected']);
        $this->assertSame(1, $payload['summary']['checked_in']);
        $this->assertSame(0, $payload['summary']['remaining']);
        $this->assertSame('Sokha Leng', $payload['check_ins'][0]['name']);
        $this->assertSame(['total' => 1, 'has_more' => false, 'page_size' => 50], $payload['log']);
    }

    public function test_attendee_self_check_in_requires_scanning_the_entrance_qr(): void
    {
        $attendee = User::factory()->create();
        $event = $this->event();
        $other = $this->event();
        $registration = $this->register($attendee, $event);
        $otherToken = $other->checkInQrToken();
        Sanctum::actingAs($attendee);

        // No entrance token: the event has none yet, and none was sent.
        $this->postJson('/api/check-ins', ['credential' => $registration->qr_token])
            ->assertStatus(422)->assertJsonValidationErrors('entrance_token');

        $token = $event->checkInQrToken();
        $this->postJson('/api/check-ins', ['credential' => $registration->qr_token])
            ->assertStatus(422)->assertJsonValidationErrors('entrance_token');
        // Another event's poster doesn't count.
        $this->postJson('/api/check-ins', ['credential' => $registration->qr_token, 'entrance_token' => $otherToken])
            ->assertStatus(422)->assertJsonValidationErrors('entrance_token');
        $this->assertDatabaseCount('check_ins', 0);

        // A replaced poster stops working.
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson("/api/admin/events/{$event->id}/check-in-qr")->assertOk();
        Sanctum::actingAs($attendee);
        $this->postJson('/api/check-ins', ['credential' => $registration->qr_token, 'entrance_token' => $token])
            ->assertStatus(422)->assertJsonValidationErrors('entrance_token');

        $this->postJson('/api/check-ins', ['credential' => $registration->qr_token, 'entrance_token' => $event->fresh()->check_in_qr_token])
            ->assertCreated();
    }

    public function test_attendees_can_self_check_in_after_either_media_consent_response(): void
    {
        $event = $this->event();
        $entranceToken = $event->checkInQrToken();
        $agreed = $this->register(User::factory()->create(), $event, ['registration_code' => 'SELF-CONSENT-YES']);
        $declined = $this->register(User::factory()->create(), $event, ['registration_code' => 'SELF-CONSENT-NO']);

        Sanctum::actingAs($agreed->user);
        $this->postJson('/api/check-ins', [
            'credential' => $agreed->qr_token,
            'entrance_token' => $entranceToken,
            'photo_consent' => true,
        ])->assertCreated();

        Sanctum::actingAs($declined->user);
        $this->postJson('/api/check-ins', [
            'credential' => $declined->qr_token,
            'entrance_token' => $entranceToken,
            'photo_consent' => false,
        ])->assertCreated();

        $this->assertTrue($agreed->fresh()->photo_consent);
        $this->assertFalse($declined->fresh()->photo_consent);
        $this->assertDatabaseCount('check_ins', 2);

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $checkIns = collect($this->getJson("/api/admin/events/{$event->id}/check-ins")
            ->assertOk()
            ->json('data.check_ins'));
        $this->assertFalse($checkIns->firstWhere('registration_id', $declined->id)['photo_consent']);
        $this->assertTrue($checkIns->firstWhere('registration_id', $agreed->id)['photo_consent']);
    }

    public function test_staff_desk_check_in_does_not_need_the_entrance_qr(): void
    {
        $registration = $this->register(User::factory()->create(), $this->event());
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson('/api/check-ins', ['credential' => $registration->qr_token])->assertCreated();
    }

    public function test_staff_check_in_records_either_media_consent_response(): void
    {
        $event = $this->event();
        $agreed = $this->register(User::factory()->create(), $event, ['registration_code' => 'CONSENT-YES']);
        $declined = $this->register(User::factory()->create(), $event, ['registration_code' => 'CONSENT-NO']);
        $existingConsent = $this->register(User::factory()->create(), $event, [
            'registration_code' => 'CONSENT-EXISTING',
            'photo_consent' => true,
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson('/api/check-ins', ['credential' => $agreed->qr_token, 'photo_consent' => true])
            ->assertCreated();
        $this->postJson('/api/check-ins', ['credential' => $declined->qr_token, 'photo_consent' => false])
            ->assertCreated();
        $this->postJson('/api/check-ins', ['credential' => $existingConsent->qr_token])
            ->assertCreated();

        $this->assertTrue($agreed->fresh()->photo_consent);
        $this->assertFalse($declined->fresh()->photo_consent);
        $this->assertTrue($existingConsent->fresh()->photo_consent);
        $this->assertDatabaseCount('check_ins', 3);
    }

    public function test_event_check_in_log_requires_admin(): void
    {
        $event = $this->event();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/admin/events/{$event->id}/check-ins")->assertForbidden();
    }

    public function test_attendee_can_preview_via_event_id_or_entrance_token(): void
    {
        $attendee = User::factory()->create();
        $event = $this->event();
        $registration = $this->register($attendee, $event, ['full_name' => 'Sokha Leng']);
        Sanctum::actingAs($attendee);

        // By plain event_id (deep link fallback).
        $this->postJson('/api/check-ins/preview', ['event_id' => $event->id])
            ->assertOk()
            ->assertJsonPath('data.id', $registration->id);

        // By the regenerable entrance token embedded in the QR URL.
        $token = $event->checkInQrToken();
        $this->postJson('/api/check-ins/preview', ['entrance_token' => $token])
            ->assertOk()
            ->assertJsonPath('data.id', $registration->id);

        // A different attendee with no registration gets a clear 404.
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/check-ins/preview', ['event_id' => $event->id])->assertNotFound();
    }

    public function test_admin_can_regenerate_the_entrance_qr_token(): void
    {
        $event = $this->event();
        $oldToken = $event->checkInQrToken();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson("/api/admin/events/{$event->id}/check-in-qr")
            ->assertOk();

        $newToken = $event->fresh()->check_in_qr_token;
        $this->assertNotSame($oldToken, $newToken);

        // Old printed token no longer resolves; new one does.
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/check-ins/preview', ['entrance_token' => $oldToken])
            ->assertStatus(422)
            ->assertJsonValidationErrors('qr_token');
    }

    public function test_desk_search_finds_attendee_by_registration_code(): void
    {
        $event = $this->event();
        $registration = $this->register(User::factory()->create(), $event, [
            'full_name' => 'Sokha Leng',
            'email' => 'sokha@example.com',
            'registration_code' => 'CTS-001',
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        // Case-insensitive exact code.
        $response = $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => 'cts-001'])
            ->assertOk();
        $this->assertSame($registration->id, $response->json('data.registration.id'));
        $this->assertSame('Sokha Leng', $response->json('data.registration.full_name'));

        // Partial code also resolves when unique.
        $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => 'CTS-'])
            ->assertOk()
            ->assertJsonPath('data.registration.id', $registration->id);

        // Unknown code gives a helpful validation error.
        $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => 'NOPE-999'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('query');
    }

    public function test_desk_lookup_and_search_return_the_event_registration_message(): void
    {
        $event = $this->event();
        $event->update(['form_config' => ['settings' => ['success_message' => 'Show this confirmation at the registration desk.']]]);
        $registration = $this->register(User::factory()->create(), $event, [
            'full_name' => 'Sokha Leng',
            'registration_code' => 'CTS-MESSAGE',
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->getJson('/api/admin/check-ins/lookup?credential='.$registration->qr_token)
            ->assertOk()
            ->assertJsonPath('data.success_message', 'Show this confirmation at the registration desk.');

        $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => 'CTS-MESSAGE'])
            ->assertOk()
            ->assertJsonPath('data.registration.success_message', 'Show this confirmation at the registration desk.');
    }

    public function test_desk_search_suggests_when_multiple_people_match(): void
    {
        $event = $this->event();
        $this->register(User::factory()->create(), $event, ['full_name' => 'Dara Sok', 'email' => 'a@example.com', 'registration_code' => 'CTS-001']);
        $this->register(User::factory()->create(), $event, ['full_name' => 'Dara Chan', 'email' => 'b@example.com', 'registration_code' => 'CTS-002']);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $response = $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => 'Dara'])
            ->assertOk();

        $this->assertNull($response->json('data.registration'));
        $this->assertCount(2, $response->json('data.suggestions'));
    }

    public function test_desk_search_finds_attendee_by_phone_ignoring_spacing(): void
    {
        $event = $this->event();
        $other = Event::create(['name' => 'Other', 'starts_at' => now()->addWeek(), 'location' => 'X', 'capacity' => 5, 'enabled_fields' => [], 'status' => 'published']);
        $registration = $this->register(User::factory()->create(), $event, ['full_name' => 'Sokha Leng', 'phone' => '012 345 678', 'registration_code' => 'CTS-001']);
        $this->register(User::factory()->create(), $other, ['full_name' => 'Elsewhere', 'phone' => '012345678', 'registration_code' => 'OTH-001']);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => '012-345-678'])
            ->assertOk()
            ->assertJsonPath('data.registration.id', $registration->id);

        // Short digit runs do not match every phone number.
        $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => '78'])
            ->assertStatus(422);
    }

    public function test_desk_search_is_admin_only(): void
    {
        $event = $this->event();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => 'CTS-001'])
            ->assertForbidden();
    }

    public function test_desk_search_finds_attendees_registered_through_the_api(): void
    {
        // Register through the real endpoint so the code is the generated one.
        $event = $this->event();
        $event->formFields()->create(['label' => 'Name', 'type' => 'text', 'required' => true, 'sort_order' => 0]);
        $event->formFields()->create(['label' => 'Email', 'type' => 'email', 'required' => true, 'sort_order' => 1]);
        $attendee = User::factory()->create();
        Sanctum::actingAs($attendee);
        $fields = $event->formFields()->get()->keyBy('label');
        $this->postJson('/api/registrations', ['event_id' => $event->id, 'form_data' => [
            $fields['Name']->id => 'Ravy Sot',
            $fields['Email']->id => 'ravy@example.com',
        ]])->assertCreated();

        $code = $attendee->registrations()->first()->registration_code;
        $this->assertNotNull($code, 'Registrations created via the API must carry a code.');

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => $code])
            ->assertOk()
            ->assertJsonPath('data.registration.full_name', 'Ravy Sot');
    }

    public function test_attendee_cannot_check_in_or_look_up_someone_else(): void
    {
        $event = $this->event();
        $registration = $this->register(User::factory()->create(), $event, ['full_name' => 'Someone Else', 'registration_code' => 'CTS-777']);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/check-ins', ['qr_token' => $registration->qr_token])->assertStatus(422);
        $this->postJson('/api/check-ins', ['credential' => 'CTS-777'])->assertStatus(422);
        $this->getJson('/api/admin/check-ins/lookup?credential=CTS-777')->assertForbidden();
        $this->assertDatabaseCount('check_ins', 0);
    }

    public function test_registration_qr_payload_is_only_given_to_its_owner_or_staff(): void
    {
        $owner = User::factory()->create();
        $registration = $this->register($owner, $this->event());

        $this->getJson("/api/registrations/{$registration->id}/qr")->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/registrations/{$registration->id}/qr")->assertForbidden();

        Sanctum::actingAs($owner);
        $this->getJson("/api/registrations/{$registration->id}/qr")->assertOk()->assertJsonFragment(['payload' => json_encode(['registration_id' => $registration->id, 'qr_token' => $registration->qr_token])]);
    }

    public function test_non_master_staff_can_only_check_in_to_their_own_events(): void
    {
        $officer = User::factory()->create(['role' => 'event_admin']);
        $own = Event::create([...$this->event()->only(['name', 'starts_at', 'ends_at', 'location', 'capacity', 'status']), 'enabled_fields' => [], 'created_by' => $officer->id]);
        $foreign = $this->register(User::factory()->create(), $this->event());
        $mine = $this->register(User::factory()->create(), $own);
        Sanctum::actingAs($officer);

        $this->postJson('/api/admin/check-ins/lookup', ['qr_token' => $foreign->qr_token])->assertStatus(422);
        $this->postJson('/api/check-ins', ['qr_token' => $foreign->qr_token])->assertStatus(422);
        $this->postJson('/api/check-ins', ['qr_token' => $mine->qr_token])->assertCreated();
    }

    public function test_cancelled_events_refuse_check_in(): void
    {
        $attendee = User::factory()->create();
        $event = $this->event();
        $registration = $this->register($attendee, $event);
        $event->update(['status' => 'cancelled']);
        Sanctum::actingAs($attendee);

        $this->postJson('/api/check-ins', ['qr_token' => $registration->qr_token, 'entrance_token' => $event->checkInQrToken()])->assertStatus(422);
        $this->assertDatabaseCount('check_ins', 0);
    }
}
