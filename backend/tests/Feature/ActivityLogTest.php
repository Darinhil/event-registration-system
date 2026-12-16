<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private function master(string $name = 'Maly Admin'): User
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => $name]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function event(array $settings = []): Event
    {
        return Event::create(['name' => 'Green Day', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(6), 'location' => 'Phnom Penh', 'capacity' => 50, 'enabled_fields' => [], 'status' => 'published', 'form_config' => ['settings' => $settings]]);
    }

    private function register(Event $event): Registration
    {
        return Registration::create(['user_id' => User::factory()->create()->id, 'event_id' => $event->id, 'event_name' => $event->name, 'event_date' => $event->starts_at, 'event_location' => $event->location, 'full_name' => 'Dara Sok', 'registration_code' => 'GD-'.Str::random(5), 'qr_token' => (string) Str::uuid(), 'status' => 'confirmed']);
    }

    private function last(string $action): ActivityLog
    {
        return ActivityLog::where('action', $action)->latest('id')->firstOrFail();
    }

    public function test_account_changes_are_logged_with_before_and_after_and_no_password(): void
    {
        $admin = $this->master();
        $id = $this->postJson('/api/admin/admin-accounts', ['name' => 'Dara Sok', 'email' => 'dara@example.test', 'password' => 'secret-pass-1', 'role' => 'manager'])->assertCreated()->json('data.id');
        $this->putJson("/api/admin/admin-accounts/{$id}", ['role' => 'event_admin', 'phone' => '012 345 678'])->assertOk();
        $this->putJson("/api/admin/admin-accounts/{$id}", ['password' => 'brand-new-pass'])->assertOk();
        $this->deleteJson("/api/admin/admin-accounts/{$id}")->assertOk();

        $this->assertSame(['email' => 'dara@example.test', 'role' => 'manager'], $this->last('account.created')->details);
        $role = $this->last('account.role_changed');
        $this->assertSame(['role' => ['from' => 'manager', 'to' => 'event_admin']], $role->details);
        $this->assertSame([$admin->id, 'Maly Admin', 'Dara Sok', 'user', $id], [$role->actor_id, $role->actor_name, $role->subject_label, $role->subject_type, $role->subject_id]);
        $this->assertSame('012 345 678', $this->last('account.updated')->details['phone']['to']);
        $this->assertSame(['must_change_password' => true], $this->last('account.password_reset')->details);
        $this->assertTrue(ActivityLog::where('action', 'account.deleted')->exists());
        $this->assertStringNotContainsString('brand-new-pass', ActivityLog::all()->toJson());
        $this->assertStringNotContainsString('secret-pass-1', ActivityLog::all()->toJson());
    }

    public function test_secrets_are_never_stored_even_when_passed_in(): void
    {
        $log = ActivityLog::record('test.action', null, ['password' => 'x', 'nested' => ['token' => 'y', 'kept' => 1]], 'Example');

        $this->assertSame(['nested' => ['kept' => 1]], $log->fresh()->details);
    }

    public function test_the_actor_name_survives_their_account_being_deleted(): void
    {
        $actor = $this->master('Gone Admin');
        $event = $this->event();
        $this->patchJson("/api/admin/events/{$event->id}/close")->assertOk();
        $actor->tokens()->delete();
        $actor->delete();

        $log = $this->last('event.closed');
        $this->assertNull($log->actor_id);
        $this->assertSame('Gone Admin', $log->actor_name);
    }

    public function test_check_ins_gifts_and_registrant_changes_are_logged(): void
    {
        $this->master();
        $event = $this->event(['gift_enabled' => true]);
        $registration = $this->register($event);

        $this->postJson('/api/check-ins', ['credential' => $registration->registration_code])->assertCreated();
        $this->postJson("/api/admin/events/{$event->id}/gifts", ['credential' => $registration->qr_token])->assertCreated();
        $this->deleteJson("/api/admin/events/{$event->id}/gifts/{$registration->id}")->assertOk();
        $this->deleteJson("/api/admin/events/{$event->id}/registrants/{$registration->id}")->assertOk();

        $checkIn = $this->last('check_in.created');
        $this->assertSame(['Dara Sok', 'Green Day', false], [$checkIn->subject_label, $checkIn->details['event'], $checkIn->details['self_check_in']]);
        $this->assertTrue(ActivityLog::where('action', 'gift.given')->exists());
        $this->assertTrue(ActivityLog::where('action', 'gift.undone')->exists());
        $this->assertSame('Dara Sok', $this->last('registrant.deleted')->subject_label);
    }

    public function test_finance_contract_settings_and_event_actions_are_logged(): void
    {
        $owner = User::factory()->create(['role' => 'officer_1', 'name' => 'Officer One']);
        $team = \App\Models\Team::where('name', 'CREFA')->firstOrFail();
        $team->authorities()->create(['user_id' => $owner->id, 'authority' => 'maker']);
        Sanctum::actingAs($owner);
        $voucherId = $this->postJson('/api/admin/finance-vouchers', ['teamId' => $team->id, 'number' => 'GV-LOG-001', 'date' => '2026-11-16', 'name' => 'Officer One', 'purpose' => 'Paper', 'lines' => [['description' => 'Paper', 'amount' => 25]]])->assertCreated()->json('data.id');
        $this->patchJson("/api/admin/finance-vouchers/{$voucherId}/workflow", ['action' => 'prepare'])->assertOk();
        $this->assertSame(['GV-LOG-001', 'prepared'], [$this->last('finance_voucher.prepare')->subject_label, $this->last('finance_voucher.prepare')->details['status']]);

        $this->master();
        $this->postJson('/api/admin/contracts', ['user_id' => $owner->id, 'contract_type' => 'full_time', 'position' => 'Program Officer', 'department' => 'Program', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'salary' => '750', 'currency' => 'USD'])->assertCreated();
        $this->assertSame('Officer One', $this->last('contract.created')->subject_label);

        $this->putJson('/api/admin/settings', ['site_name' => 'LLC Events', 'registration_notice' => '', 'maintenance_mode' => true])->assertOk();
        $settings = $this->last('settings.updated')->details;
        $this->assertSame(true, $settings['maintenance_mode']['to']);
        $this->assertSame('LLC Events', $settings['site_name']['to']);

        $event = $this->event();
        $this->patchJson("/api/admin/events/{$event->id}/cancel")->assertOk();
        $this->assertTrue(ActivityLog::where('action', 'event.cancelled')->where('subject_label', 'Green Day')->exists());
    }

    public function test_only_master_admins_see_and_export_the_log(): void
    {
        ActivityLog::record('account.created', null, [], 'Someone');
        foreach (['event_admin', 'manager', 'officer_1', 'attendee'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));
            $this->getJson('/api/admin/activity')->assertForbidden();
            $this->get('/api/admin/activity/export', ['Accept' => 'application/json'])->assertForbidden();
        }
    }

    public function test_the_log_filters_by_person_action_and_date_and_exports_csv(): void
    {
        $admin = $this->master();
        $other = User::factory()->create(['role' => 'manager', 'name' => 'Rithy Manager']);
        ActivityLog::record('account.role_changed', $other, ['role' => ['from' => 'officer_1', 'to' => 'manager']], 'Rithy Manager');
        ActivityLog::record('event.closed', null, [], 'Green Day', $other);
        ActivityLog::create(['action' => 'event.cancelled', 'subject_label' => 'Old event', 'created_at' => now()->subDays(10)]);

        $this->getJson("/api/admin/activity?person={$other->id}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/activity?action=account.')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.details.role.to', 'manager');
        $this->getJson('/api/admin/activity?from='.now()->subDay()->format('Y-m-d'))->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/activity?q=Green')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.actor.name', 'Rithy Manager');

        $csv = $this->get('/api/admin/activity/export?action=account.')->assertOk()->streamedContent();
        $this->assertStringContainsString('Time,Person,Action,About,Details,"IP address"', $csv);
        $this->assertStringContainsString('role: officer_1 → manager', $csv);
        $this->assertSame($admin->id, $this->last('activity.exported')->actor_id);
    }
}
