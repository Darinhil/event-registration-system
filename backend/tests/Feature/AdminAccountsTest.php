<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAccountsTest extends TestCase
{
    use RefreshDatabase;

    private function master(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_master_admin_creates_account_without_exposing_password(): void
    {
        Sanctum::actingAs($this->master());

        $response = $this->postJson('/api/admin/admin-accounts', ['name' => 'Dara Sok', 'email' => 'dara@example.test', 'password' => 'secret-pass', 'role' => 'manager'])
            ->assertCreated()
            ->assertJsonPath('data.role', 'manager');

        $this->assertArrayNotHasKey('password', $response->json('data'));
        $this->assertDatabaseHas('users', ['email' => 'dara@example.test', 'role' => 'manager']);
    }

    public function test_create_validates_email_password_and_role(): void
    {
        Sanctum::actingAs($this->master());
        User::factory()->create(['email' => 'taken@example.test']);

        $this->postJson('/api/admin/admin-accounts', ['name' => 'X', 'email' => 'taken@example.test', 'password' => 'short', 'role' => 'superuser'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password', 'role']);
    }

    public function test_only_master_admin_can_manage_accounts(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'event_admin']));

        $this->getJson('/api/admin/admin-accounts')->assertForbidden();
        $this->postJson('/api/admin/admin-accounts', ['name' => 'X', 'email' => 'x@example.test', 'password' => 'secret-pass', 'role' => 'admin'])->assertForbidden();
    }

    public function test_master_admin_changes_another_accounts_role(): void
    {
        Sanctum::actingAs($this->master());
        $member = User::factory()->create(['role' => 'event_admin']);

        $this->putJson("/api/admin/admin-accounts/{$member->id}", ['role' => 'officer_2'])->assertOk()->assertJsonPath('data.role', 'officer_2');
    }

    public function test_master_admin_cannot_change_own_role_or_delete_self(): void
    {
        $me = $this->master();
        Sanctum::actingAs($me);

        $this->putJson("/api/admin/admin-accounts/{$me->id}", ['role' => 'event_admin'])->assertUnprocessable();
        $this->deleteJson("/api/admin/admin-accounts/{$me->id}")->assertUnprocessable();
        $this->assertSame('admin', $me->fresh()->role);
    }

    public function test_the_list_shows_account_details_only(): void
    {
        Sanctum::actingAs($this->master());
        User::factory()->create(['role' => 'manager', 'personal_information' => ['idNumber' => 'SECRET']]);

        $response = $this->getJson('/api/admin/admin-accounts')->assertOk();
        $this->assertStringNotContainsString('SECRET', $response->getContent());
        $this->assertEqualsCanonicalizing(['id', 'name', 'email', 'phone', 'role', 'must_change_password', 'created_at', 'two_factor', 'position', 'teams'], array_keys($response->json('data.0')));
    }

    public function test_emails_are_one_account_however_they_are_typed(): void
    {
        Sanctum::actingAs($this->master());
        User::factory()->create(['email' => 'dara@example.test', 'role' => 'event_admin']);
        User::factory()->create(['email' => 'guest@example.test', 'role' => 'attendee']);

        $this->postJson('/api/admin/admin-accounts', ['name' => 'Dara', 'email' => ' Dara@Example.TEST ', 'password' => 'secret-pass', 'role' => 'manager'])
            ->assertJsonValidationErrors(['email' => 'already has an admin account']);
        $this->postJson('/api/admin/admin-accounts', ['name' => 'Guest', 'email' => 'GUEST@example.test', 'password' => 'secret-pass', 'role' => 'manager'])
            ->assertJsonValidationErrors(['email' => 'attendee account']);
        $this->postJson('/api/admin/admin-accounts', ['name' => 'Sokha', 'email' => 'Sokha@Example.TEST', 'password' => 'secret-pass', 'role' => 'manager'])
            ->assertCreated()->assertJsonPath('data.email', 'sokha@example.test');
    }

    public function test_phone_is_optional_and_used_by_one_account(): void
    {
        Sanctum::actingAs($this->master());
        User::factory()->create(['phone' => '012 345 678']);

        $this->postJson('/api/admin/admin-accounts', ['name' => 'A', 'email' => 'a@example.test', 'phone' => '+855 12 345 678', 'password' => 'secret-pass', 'role' => 'officer_1'])
            ->assertJsonValidationErrors(['phone' => 'already uses this phone number']);
        $this->postJson('/api/admin/admin-accounts', ['name' => 'A', 'email' => 'a@example.test', 'phone' => 'call me', 'password' => 'secret-pass', 'role' => 'officer_1'])
            ->assertJsonValidationErrors('phone');
        $this->postJson('/api/admin/admin-accounts', ['name' => 'A', 'email' => 'a@example.test', 'phone' => '', 'password' => 'secret-pass', 'role' => 'officer_1'])
            ->assertCreated()->assertJsonPath('data.phone', null);
    }

    public function test_a_new_account_must_choose_its_own_password_before_doing_anything_else(): void
    {
        Sanctum::actingAs($this->master());
        $this->postJson('/api/admin/admin-accounts', ['name' => 'Dara', 'email' => 'dara@example.test', 'password' => 'given-pass-1', 'role' => 'event_admin'])
            ->assertCreated()->assertJsonPath('data.must_change_password', true);

        $token = $this->postJson('/api/auth/login', ['identifier' => 'dara@example.test', 'password' => 'given-pass-1'])
            ->assertOk()->assertJsonPath('data.must_change_password', true)->json('token');
        $this->app['auth']->forgetGuards();
        $headers = ['Authorization' => "Bearer {$token}"];

        $this->getJson('/api/admin/events', $headers)->assertForbidden()->assertJsonPath('code', 'password_change_required');
        $this->getJson('/api/me', $headers)->assertOk();
        $this->patchJson('/api/me/password', ['current_password' => 'given-pass-1', 'new_password' => 'my-own-pass', 'new_password_confirmation' => 'my-own-pass'], $headers)->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/admin/events', $headers)->assertOk();
        $this->assertFalse(User::where('email', 'dara@example.test')->first()->must_change_password);
    }

    public function test_an_account_can_be_created_without_forcing_a_password_change(): void
    {
        Sanctum::actingAs($this->master());

        $this->postJson('/api/admin/admin-accounts', ['name' => 'Dara', 'email' => 'dara@example.test', 'password' => 'given-pass-1', 'role' => 'event_admin', 'must_change_password' => false])
            ->assertCreated()->assertJsonPath('data.must_change_password', false);
    }

    public function test_a_password_reset_by_an_admin_must_be_replaced_unless_the_admin_says_otherwise(): void
    {
        $me = $this->master();
        Sanctum::actingAs($me);
        $member = User::factory()->create(['role' => 'manager']);

        $this->putJson("/api/admin/admin-accounts/{$member->id}", ['password' => 'reset-pass-1'])->assertOk()->assertJsonPath('data.must_change_password', true);
        $this->putJson("/api/admin/admin-accounts/{$member->id}", ['password' => 'reset-pass-2', 'must_change_password' => false])->assertOk()->assertJsonPath('data.must_change_password', false);
        $this->putJson("/api/admin/admin-accounts/{$me->id}", ['password' => 'reset-pass-3'])->assertUnprocessable();
    }

    public function test_attendee_accounts_cannot_be_edited_or_deleted_here(): void
    {
        Sanctum::actingAs($this->master());
        $attendee = User::factory()->create(['role' => 'user']);

        $this->putJson("/api/admin/admin-accounts/{$attendee->id}", ['role' => 'admin'])->assertNotFound();
        $this->deleteJson("/api/admin/admin-accounts/{$attendee->id}")->assertNotFound();
    }
}
