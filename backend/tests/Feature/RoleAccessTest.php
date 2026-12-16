<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleExamplesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    /** What each role reaches: event pages, admin accounts, the Personnel Portal and Finance Management. */
    private const ACCESS = [
        'admin' => ['events' => 200, 'accounts' => 200, 'portal' => 200, 'finance' => 200],
        'event_admin' => ['events' => 200, 'accounts' => 403, 'portal' => 200, 'finance' => 200],
        'manager' => ['events' => 403, 'accounts' => 403, 'portal' => 200, 'finance' => 200],
        'officer_3' => ['events' => 403, 'accounts' => 403, 'portal' => 200, 'finance' => 200],
        'officer_2' => ['events' => 403, 'accounts' => 403, 'portal' => 200, 'finance' => 200],
        'officer_1' => ['events' => 403, 'accounts' => 403, 'portal' => 200, 'finance' => 200],
        'officer_0' => ['events' => 403, 'accounts' => 403, 'portal' => 200, 'finance' => 200],
        'attendee' => ['events' => 403, 'accounts' => 403, 'portal' => 403, 'finance' => 403],
    ];

    public function test_example_accounts_cover_every_role_and_sign_in(): void
    {
        $this->seed(RoleExamplesSeeder::class);

        $this->assertEqualsCanonicalizing([...User::STAFF_ROLES, 'attendee'], array_keys(RoleExamplesSeeder::ACCOUNTS));
        foreach (RoleExamplesSeeder::ACCOUNTS as $role => [, $email]) {
            $response = $this->postJson('/api/auth/login', ['identifier' => $email, 'password' => RoleExamplesSeeder::PASSWORD])->assertOk();
            // Master Admins first set up their authenticator app (TwoFactorTest).
            if ($role === 'admin') $response->assertJsonPath('two_factor', 'setup');
            else $response->assertJsonPath('data.role', $role)->assertJsonPath('data.must_change_password', false);
        }
    }

    public function test_each_role_reaches_only_its_own_pages(): void
    {
        foreach (self::ACCESS as $role => $expected) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));
            $this->getJson('/api/admin/events')->assertStatus($expected['events']);
            $this->getJson('/api/admin/users')->assertStatus($expected['events']);
            $this->getJson('/api/admin/dashboard')->assertStatus($expected['events']);
            $this->getJson('/api/admin/admin-accounts')->assertStatus($expected['accounts']);
            $this->getJson('/api/me/overtime')->assertStatus($expected['portal']);
            $this->getJson('/api/admin/notifications')->assertStatus($expected['portal']);
            $this->getJson('/api/admin/finance-vouchers')->assertStatus($expected['finance']);
        }
    }

    public function test_portal_only_staff_cannot_create_events(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));

        $this->postJson('/api/admin/events', ['name' => 'Side event'])->assertForbidden();
        $this->assertDatabaseCount('events', 0);
    }
}
