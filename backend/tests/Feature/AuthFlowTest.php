<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_signup_with_email_or_phone_returns_a_token(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Sokha', 'identifier' => 'sokha@example.com', 'password' => 'secret123'])
            ->assertCreated()->assertJsonStructure(['data' => ['id', 'email'], 'token'])->assertJsonPath('data.role', 'attendee');

        $this->postJson('/api/auth/register', ['name' => 'Dara', 'identifier' => '+855 12 345 678', 'password' => 'secret123'])
            ->assertCreated()->assertJsonPath('data.phone', '+855 12 345 678');
    }

    public function test_signup_rejects_short_passwords_and_duplicate_accounts(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Sokha', 'identifier' => 'sokha@example.com', 'password' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors('password');

        User::factory()->create(['email' => 'taken@example.com']);
        $this->postJson('/api/auth/register', ['name' => 'Copy', 'identifier' => 'taken@example.com', 'password' => 'secret123'])
            ->assertStatus(422)->assertJsonValidationErrors('identifier');
    }

    public function test_signup_cannot_assign_itself_a_staff_role(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Eve', 'identifier' => 'eve@example.com', 'password' => 'secret123', 'role' => 'admin'])
            ->assertCreated();

        $this->assertSame('attendee', User::where('email', 'eve@example.com')->value('role'));
    }

    public function test_login_accepts_email_or_phone_and_rejects_wrong_passwords(): void
    {
        User::factory()->create(['email' => 'sokha@example.com', 'phone' => '012345678', 'password' => 'secret123']);

        $this->postJson('/api/auth/login', ['identifier' => 'sokha@example.com', 'password' => 'secret123'])->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/api/auth/login', ['identifier' => '012345678', 'password' => 'secret123'])->assertOk();
        $this->postJson('/api/auth/login', ['identifier' => 'sokha@example.com', 'password' => 'wrong-pass'])->assertStatus(422);
    }

    public function test_login_is_rate_limited(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->postJson('/api/auth/login', ['identifier' => 'nobody@example.com', 'password' => 'wrong-pass'])->assertStatus(422);
        }

        $this->postJson('/api/auth/login', ['identifier' => 'nobody@example.com', 'password' => 'wrong-pass'])->assertStatus(429);
    }

    public function test_protected_routes_return_json_401_without_a_token(): void
    {
        $this->getJson('/api/me')->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_attendees_stay_signed_in_until_they_sign_out_and_can_check_in_months_later(): void
    {
        $event = Event::create([
            'name' => 'Spring Forum', 'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'published',
            'starts_at' => now()->addMonths(3), 'ends_at' => now()->addMonths(3)->addHours(8), 'check_in_qr_token' => (string) Str::uuid(),
        ]);
        $token = $this->postJson('/api/auth/register', ['name' => 'Sok Dara', 'identifier' => '012 345 678', 'password' => 'password123'])->json('token');
        $this->withToken($token)->postJson('/api/registrations', ['event_id' => $event->id, 'full_name' => 'Sok Dara', 'gender' => 'male', 'age' => 25, 'phone' => '012 345 678', 'email' => 'dara@example.com', 'organization' => 'NGO'])->assertCreated();
        $this->assertNull(PersonalAccessToken::findToken($token)->expires_at);

        // The event day, months later: the same sign-in still opens the pass and checks in at the entrance QR.
        $this->travelTo($event->starts_at->copy()->addHour());
        $this->app['auth']->forgetGuards();
        $registration = $this->withToken($token)->postJson('/api/check-ins/preview', ['entrance_token' => $event->check_in_qr_token])->assertOk()->json('data');
        $this->withToken($token)->postJson('/api/check-ins', ['credential' => $registration['qr_token'], 'entrance_token' => $event->check_in_qr_token, 'photo_consent' => true])->assertCreated();

        // Signing out still ends the session.
        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_staff_sessions_still_expire_after_a_working_day(): void
    {
        User::factory()->create(['email' => 'desk@example.com', 'password' => 'password123', 'role' => 'event_admin']);
        $token = $this->postJson('/api/auth/login', ['identifier' => 'desk@example.com', 'password' => 'password123'])->json('token');
        $this->assertTrue(PersonalAccessToken::findToken($token)->expires_at->between(now()->addHours(11), now()->addHours(13)));

        $this->travel(13)->hours();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_signed_in_attendees_keep_their_session_after_the_upgrade(): void
    {
        $attendee = User::factory()->create(['role' => 'attendee']);
        $staff = User::factory()->create(['role' => 'admin']);
        $current = $attendee->createToken('web', ['*'], now()->addDays(10))->accessToken;
        $expired = $attendee->createToken('web', ['*'], now()->subDay())->accessToken;
        $staffToken = $staff->createToken('web', ['*'], now()->addHours(12))->accessToken;

        (require database_path('migrations/2026_12_05_000002_keep_attendees_signed_in_until_sign_out.php'))->up();

        $this->assertNull($current->fresh()->expires_at);
        $this->assertNotNull($expired->fresh()->expires_at);
        $this->assertNotNull($staffToken->fresh()->expires_at);
    }
}
