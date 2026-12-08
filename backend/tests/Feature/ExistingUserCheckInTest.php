<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Support\Identity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * People who registered could not check in when the phone number they typed later was written
 * differently from the one on their account or registration: they could not sign in to the account
 * they registered with, self check-in blamed the QR code, and the desk search did not find them.
 */
class ExistingUserCheckInTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Phnom_Penh';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => self::TZ]);
        $this->travelTo(Carbon::parse('2030-03-10 09:00', self::TZ));
    }

    private function event(): Event
    {
        return Event::create([
            'name' => 'Youth Forum', 'location' => 'Phnom Penh', 'capacity' => 100, 'enabled_fields' => [], 'status' => 'published',
            'starts_at' => Carbon::parse('2030-03-10 08:00', self::TZ)->utc(), 'ends_at' => Carbon::parse('2030-03-11 17:00', self::TZ)->utc(),
            'check_in_qr_token' => (string) Str::uuid(),
        ]);
    }

    private function registration(Event $event, User $user, array $attributes = []): Registration
    {
        return Registration::create([
            'user_id' => $user->id, 'event_id' => $event->id, 'event_name' => $event->name, 'event_date' => $event->starts_at,
            'full_name' => 'Sok Dara', 'phone' => '012 345 678', 'email' => 'dara@example.com',
            'registration_code' => 'YOUTH-FORUM-'.Str::random(4), 'qr_token' => (string) Str::uuid(), 'status' => 'confirmed', ...$attributes,
        ]);
    }

    public function test_phone_numbers_compare_however_they_are_written(): void
    {
        foreach (['012 345 678', '012-345-678', '+855 12 345 678', '+855 012 345 678', '85512345678', '12345678', '០១២ ៣៤៥ ៦៧៨'] as $written) {
            $this->assertSame('012345678', Identity::phone($written), $written);
        }
        $this->assertNull(Identity::phone('dara@example.com'));
        $this->assertSame(1.0, Identity::nameSimilarity('Sok Dara', 'DARA sok'));
        $this->assertGreaterThanOrEqual(Identity::SAME_NAME, Identity::nameSimilarity('Sokha Leng', 'Sokhar Leng'));
        $this->assertLessThan(Identity::SIMILAR_NAME, Identity::nameSimilarity('Sok Dara', 'Chan Vanna'));
    }

    public function test_sign_in_and_sign_up_treat_a_phone_number_written_differently_as_the_same_account(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Sok Dara', 'identifier' => '012 345 678', 'password' => 'password123'])->assertCreated();

        $this->postJson('/api/auth/login', ['identifier' => '+855 12 345 678', 'password' => 'password123'])->assertOk()->assertJsonPath('data.name', 'Sok Dara');
        $this->postJson('/api/auth/login', ['identifier' => '012345678', 'password' => 'wrong-password'])->assertStatus(422);
        $this->postJson('/api/auth/register', ['name' => 'Sok Dara', 'identifier' => '012345678', 'password' => 'password123'])
            ->assertStatus(422)->assertJsonValidationErrors('identifier');
        $this->assertSame(1, User::count());
    }

    public function test_a_second_account_cannot_register_the_same_person_again(): void
    {
        $event = $this->event();
        $this->registration($event, User::factory()->create(['phone' => '012 345 678']));

        Sanctum::actingAs(User::factory()->create());
        $register = fn (array $person) => $this->postJson('/api/registrations', ['event_id' => $event->id, 'gender' => 'male', 'age' => 25, 'organization' => 'NGO', ...$person]);
        $register(['full_name' => 'DARA Sok', 'phone' => '+855 12 345 678', 'email' => 'other@example.com'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $register(['full_name' => 'Sok Dara', 'phone' => '099 999 999', 'email' => 'DARA@example.com'])->assertStatus(422)->assertJsonValidationErrors('email');
        // A family member sharing the phone is a different person.
        $register(['full_name' => 'Chan Vanna', 'phone' => '012345678', 'email' => 'vanna@example.com'])->assertCreated();
    }

    public function test_self_check_in_explains_a_registration_made_from_another_account(): void
    {
        $event = $this->event();
        $this->registration($event, User::factory()->create(['phone' => '012 345 678']));

        Sanctum::actingAs(User::factory()->create(['email' => null, 'phone' => '+85512345678']));
        $this->postJson('/api/check-ins/preview', ['entrance_token' => $event->check_in_qr_token])
            ->assertNotFound()->assertJsonPath('message', fn ($message) => str_contains($message, 'on this account'));

        Sanctum::actingAs(User::factory()->create(['email' => 'nobody@example.com']));
        $this->postJson('/api/check-ins/preview', ['entrance_token' => $event->check_in_qr_token])
            ->assertNotFound()->assertJsonPath('message', 'You’re not registered for this event.')
            // The page offers to register for this very event.
            ->assertJsonPath('event.id', $event->id)->assertJsonPath('event.name', $event->name)->assertJsonPath('event.can_register', true);

        // An entrance QR that belongs to no event is still a bad code.
        $this->postJson('/api/check-ins/preview', ['entrance_token' => (string) Str::uuid()])->assertStatus(422);
    }

    public function test_the_desk_finds_registrations_by_any_phone_format_and_names_in_any_order(): void
    {
        $event = $this->event();
        $dara = $this->registration($event, User::factory()->create());
        $this->registration($event, User::factory()->create(), ['full_name' => 'Chan Vanna', 'phone' => '097 111 222', 'email' => 'vanna@example.com']);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        foreach (['+855 12 345 678', '012345678', '12345678', '345 678', 'Dara Sok', 'dara sok'] as $query) {
            $this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => $query])
                ->assertOk()->assertJsonPath('data.registration.id', $dara->id);
        }
    }

    public function test_a_registration_without_a_code_can_be_picked_from_search_suggestions_and_checked_in(): void
    {
        $event = $this->event();
        $legacy = $this->registration($event, User::factory()->create(), ['registration_code' => null]);
        $this->registration($event, User::factory()->create(), ['full_name' => 'Sok Dary', 'phone' => '097 111 222', 'email' => 'dary@example.com']);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $suggestion = collect($this->postJson('/api/admin/check-ins/search', ['event_id' => $event->id, 'query' => 'Sok'])->assertOk()->json('data.suggestions'))
            ->firstWhere('id', $legacy->id);
        $this->assertSame($legacy->qr_token, $suggestion['qr_token']);
        $this->postJson('/api/check-ins', ['credential' => $suggestion['qr_token']])->assertCreated();
    }
}
