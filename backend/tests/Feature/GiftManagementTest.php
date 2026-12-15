<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\GiftHandout;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GiftManagementTest extends TestCase
{
    use RefreshDatabase;

    private function event(array $settings = ['gift_enabled' => true, 'gift_name' => 'Tote bag'], ?User $owner = null): Event
    {
        return Event::create([
            'name' => 'Green Day',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(6),
            'location' => 'Phnom Penh',
            'capacity' => 50,
            'enabled_fields' => [],
            'status' => 'published',
            'created_by' => $owner?->id,
            'form_config' => ['settings' => $settings],
        ]);
    }

    private function register(Event $event, bool $checkedIn = true, string $status = 'confirmed'): Registration
    {
        $registration = Registration::create([
            'user_id' => User::factory()->create()->id,
            'event_id' => $event->id,
            'event_name' => $event->name,
            'event_date' => $event->starts_at,
            'event_location' => $event->location,
            'full_name' => 'Dara Sok',
            'registration_code' => 'GD-'.Str::random(6),
            'qr_token' => (string) Str::uuid(),
            'status' => $checkedIn ? 'checked_in' : $status,
        ]);
        if ($checkedIn) CheckIn::create(['registration_id' => $registration->id, 'checked_in_at' => now()]);

        return $registration;
    }

    private function staff(): User
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Sokha Desk']);
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_staff_give_a_gift_once_and_the_pass_shows_it(): void
    {
        $event = $this->event();
        $registration = $this->register($event);
        $this->staff();

        $this->postJson("/api/admin/events/{$event->id}/gifts", ['credential' => $registration->qr_token])->assertCreated()
            ->assertJsonPath('data.given_by', 'Sokha Desk')
            ->assertJsonPath('summary.given', 1);

        $this->postJson("/api/admin/events/{$event->id}/gifts", ['credential' => $registration->registration_code])->assertUnprocessable()
            ->assertJsonValidationErrors(['credential'])
            ->assertJsonFragment(['credential' => ['Already received at '.now(config('app.business_timezone'))->format('g:i A').', given by Sokha Desk.']]);

        $this->assertSame(1, GiftHandout::count());
        Sanctum::actingAs($registration->user);
        $this->getJson("/api/registrations/{$registration->id}")->assertOk()
            ->assertJsonPath('data.gift.enabled', true)
            ->assertJsonPath('data.gift.name', 'Tote bag')
            ->assertJsonPath('data.gift.given_by', 'Sokha Desk');
    }

    public function test_only_checked_in_active_registrations_of_this_event_get_a_gift(): void
    {
        $event = $this->event();
        $other = $this->event();
        $this->staff();
        $give = fn (Registration $registration) => $this->postJson("/api/admin/events/{$event->id}/gifts", ['credential' => $registration->qr_token]);

        $give($this->register($event, checkedIn: false))->assertUnprocessable()->assertJsonFragment(['credential' => ['Check this person in first. Gifts go to people who checked in.']]);
        $give($this->register($other))->assertUnprocessable()->assertJsonValidationErrors(['credential']);
        $cancelled = $this->register($event);
        $cancelled->update(['status' => 'cancelled']);
        $give($cancelled)->assertUnprocessable()->assertJsonValidationErrors(['credential']);

        $this->assertSame(0, GiftHandout::count());
    }

    public function test_events_without_a_gift_desk_refuse_and_stock_runs_out(): void
    {
        $this->staff();
        $noGift = $this->event(['gift_enabled' => false]);
        $this->postJson("/api/admin/events/{$noGift->id}/gifts", ['credential' => $this->register($noGift)->qr_token])->assertStatus(422);

        $limited = $this->event(['gift_enabled' => true, 'gift_stock' => 1]);
        $this->postJson("/api/admin/events/{$limited->id}/gifts", ['credential' => $this->register($limited)->qr_token])->assertCreated()->assertJsonPath('summary.left', 0);
        $this->postJson("/api/admin/events/{$limited->id}/gifts", ['credential' => $this->register($limited)->qr_token])->assertUnprocessable()
            ->assertJsonFragment(['credential' => ['All 1 gifts have been given out.']]);
    }

    public function test_a_gift_can_be_undone_within_five_minutes_and_later_only_by_a_master_admin(): void
    {
        $owner = User::factory()->create(['role' => 'event_admin']);
        $event = $this->event(owner: $owner);
        $recent = $this->register($event);
        $old = $this->register($event);
        GiftHandout::create(['registration_id' => $recent->id, 'event_id' => $event->id, 'given_by' => $owner->id, 'given_at' => now()->subMinutes(2)]);
        GiftHandout::create(['registration_id' => $old->id, 'event_id' => $event->id, 'given_by' => $owner->id, 'given_at' => now()->subMinutes(30)]);

        Sanctum::actingAs($owner);
        $this->deleteJson("/api/admin/events/{$event->id}/gifts/{$recent->id}")->assertOk()->assertJsonPath('summary.given', 1);
        $this->deleteJson("/api/admin/events/{$event->id}/gifts/{$old->id}")->assertForbidden();

        $this->staff();
        $this->deleteJson("/api/admin/events/{$event->id}/gifts/{$old->id}")->assertOk();
        $this->assertSame(0, GiftHandout::count());
    }

    public function test_portal_staff_and_other_organisers_cannot_use_the_gift_desk(): void
    {
        $event = $this->event(owner: User::factory()->create(['role' => 'event_admin']));
        $registration = $this->register($event);

        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));
        $this->postJson("/api/admin/events/{$event->id}/gifts", ['credential' => $registration->qr_token])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'event_admin']));
        $this->postJson("/api/admin/events/{$event->id}/gifts", ['credential' => $registration->qr_token])->assertForbidden();
        $this->assertSame(0, GiftHandout::count());
    }

    public function test_desk_shows_gift_totals_and_who_gave_each_gift(): void
    {
        $event = $this->event(['gift_enabled' => true, 'gift_name' => 'Tote bag', 'gift_stock' => 10]);
        $given = $this->register($event);
        $this->register($event);
        $admin = $this->staff();
        GiftHandout::create(['registration_id' => $given->id, 'event_id' => $event->id, 'given_by' => $admin->id, 'given_at' => now()]);

        $response = $this->getJson("/api/admin/events/{$event->id}/check-ins?date=all")->assertOk()
            ->assertJsonPath('data.gifts.given', 1)
            ->assertJsonPath('data.gifts.left', 9)
            ->assertJsonPath('data.gifts.name', 'Tote bag');

        $rows = collect($response->json('data.check_ins'))->keyBy('registration_id');
        $this->assertSame('Sokha Desk', $rows[$given->id]['gift_given_by']);
    }

    public function test_attendees_are_not_asked_about_the_gift_when_the_desk_records_it(): void
    {
        $event = $this->event(['gift_enabled' => true, 'ask_after_check_in' => true]);
        $registration = $this->register($event);
        Sanctum::actingAs($registration->user);

        $this->putJson("/api/registrations/{$registration->id}/after-check-in", ['photo_consent' => true, 'gift_received' => true])->assertOk();
        $this->assertNull($registration->fresh()->gift_received);
    }
}
