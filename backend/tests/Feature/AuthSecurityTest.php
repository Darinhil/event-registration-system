<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $token)
    {
        // A fresh guard per request, as in a real one.
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function leaked(string $password): void
    {
        $this->pwnedResponse = strtoupper(substr(sha1($password), 5)).':52000';
    }

    public function test_a_sign_in_unused_for_30_days_stops_working(): void
    {
        $user = User::factory()->create();
        $idle = $user->createToken('web');
        $idle->accessToken->forceFill(['last_used_at' => now()->subDays(31)])->save();
        $recent = $user->createToken('web');
        $recent->accessToken->forceFill(['last_used_at' => now()->subDays(29)])->save();
        $neverUsed = $user->createToken('web');
        $neverUsed->accessToken->forceFill(['created_at' => now()->subDays(31)])->save();

        $this->as($idle->plainTextToken)->getJson('/api/me')->assertUnauthorized();
        $this->as($neverUsed->plainTextToken)->getJson('/api/me')->assertUnauthorized();
        $this->as($recent->plainTextToken)->getJson('/api/me')->assertOk();
    }

    public function test_attendees_with_an_event_still_to_come_stay_signed_in_however_long_they_wait(): void
    {
        $attendee = User::factory()->create(['role' => 'attendee']);
        $event = \App\Models\Event::create(['name' => 'Spring Forum', 'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'published', 'starts_at' => now()->addDays(60), 'ends_at' => now()->addDays(60)->addHours(8)]);
        \App\Models\Registration::create(['user_id' => $attendee->id, 'event_id' => $event->id, 'event_name' => $event->name, 'event_date' => $event->starts_at, 'event_location' => $event->location, 'qr_token' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'confirmed']);
        $token = $attendee->createToken('web');
        $token->accessToken->forceFill(['last_used_at' => now()->subDays(90)])->save();

        $this->as($token->plainTextToken)->getJson('/api/me')->assertOk();

        // Once their last event is over, an unused sign-in expires like any other.
        $this->travelTo($event->ends_at->copy()->addDays(31));
        $this->as($token->plainTextToken)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_sign_ins_are_named_after_the_device(): void
    {
        User::factory()->create(['email' => 'sokha@example.test', 'password' => 'secret-pass']);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36')
            ->postJson('/api/auth/login', ['identifier' => 'sokha@example.test', 'password' => 'secret-pass'])->assertOk();

        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'Chrome on Windows']);
        $this->assertSame('Safari on iPhone', AuthController::deviceName('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Web browser', AuthController::deviceName(null));
    }

    public function test_you_can_see_your_devices_and_sign_the_others_out(): void
    {
        $user = User::factory()->create();
        $here = $user->createToken('Chrome on Windows')->plainTextToken;
        $phone = $user->createToken('Safari on iPhone')->plainTextToken;
        $user->createToken('web');

        $this->as($here)->getJson('/api/me/sessions')->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.device', 'Chrome on Windows')
            ->assertJsonPath('data.0.current', true)
            ->assertJsonFragment(['device' => 'Web browser']);

        $this->as($here)->deleteJson('/api/me/sessions/others')->assertOk()->assertJsonPath('count', 2);
        $this->as($here)->getJson('/api/me')->assertOk();
        $this->as($phone)->getJson('/api/me')->assertUnauthorized();
        $this->assertDatabaseHas('activity_logs', ['action' => 'account.signed_out_elsewhere', 'actor_id' => $user->id]);
    }

    public function test_api_responses_carry_security_headers(): void
    {
        $this->getJson('/api/settings')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_production_refuses_to_serve_with_unsafe_settings(): void
    {
        $this->app['env'] = 'production';

        config(['app.debug' => true, 'cors.allowed_origins' => ['https://events.example.org']]);
        $this->getJson('/api/settings')->assertStatus(503);

        config(['app.debug' => false, 'cors.allowed_origins' => ['*']]);
        $this->getJson('/api/settings')->assertStatus(503);

        config(['app.debug' => false, 'cors.allowed_origins' => ['https://events.example.org']]);
        $this->getJson('/api/settings')->assertOk();
    }

    public function test_staff_passwords_known_from_leaks_are_refused(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->leaked('Password123!');

        $this->postJson('/api/admin/admin-accounts', ['name' => 'Dara Sok', 'email' => 'dara@example.test', 'password' => 'Password123!', 'role' => 'manager'])
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->postJson('/api/admin/admin-accounts', ['name' => 'Dara Sok', 'email' => 'dara@example.test', 'password' => 'Kp7!rQ2x-Mv9', 'role' => 'manager'])
            ->assertCreated();
    }

    public function test_only_staff_are_held_to_the_leak_check_when_changing_their_own_password(): void
    {
        $this->leaked('Password123!');
        $body = ['current_password' => 'old-secret-1', 'new_password' => 'Password123!', 'new_password_confirmation' => 'Password123!'];

        Sanctum::actingAs(User::factory()->create(['role' => 'officer_1', 'password' => 'old-secret-1']));
        $this->patchJson('/api/me/password', $body)->assertUnprocessable()->assertJsonValidationErrors(['new_password']);

        Sanctum::actingAs(User::factory()->create(['role' => 'attendee', 'password' => 'old-secret-1']));
        $this->patchJson('/api/me/password', $body)->assertOk();
    }
}
