<?php

namespace Tests\Feature;

use App\Models\FinanceVoucher;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinanceVoucherWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /** A team whose chain is $people: [authority => [users]]. */
    private function team(array $people, string $name = 'CREFA'): Team
    {
        $team = Team::firstOrCreate(['name' => $name]);
        foreach ($people as $authority => $users) {
            foreach (is_array($users) ? $users : [$users] as $user) $team->authorities()->create(['user_id' => $user->id, 'authority' => $authority]);
        }

        return $team;
    }

    private function voucherPayload(array $overrides = []): array
    {
        return array_replace([
            'number' => 'GV-TEST-001',
            'date' => '2026-11-16',
            'name' => 'Voucher owner',
            'purpose' => 'Office supplies',
            'lines' => [['description' => 'Paper', 'amount' => 25]],
            // Status and audit details from the client must never override the server.
            'workflowStatus' => 'approved',
            'financeWorkflow' => ['events' => [['actor_id' => 999, 'status' => 'approved']]],
        ], $overrides);
    }

    private function createVoucher(User $owner, ?Team $team): int
    {
        Sanctum::actingAs($owner);

        return $this->postJson('/api/admin/finance-vouchers', $this->voucherPayload(['teamId' => $team?->id]))
            ->assertCreated()
            ->assertJsonPath('data.payload.workflowStatus', 'draft')
            ->assertJsonPath('data.payload.financeWorkflow.events', [])
            ->assertJsonPath('data.can_edit', true)
            ->json('data.id');
    }

    private function act(User $user, int $voucherId, string $action)
    {
        Sanctum::actingAs($user);

        return $this->patchJson("/api/admin/finance-vouchers/{$voucherId}/workflow", ['action' => $action]);
    }

    public function test_a_voucher_moves_through_its_teams_chain_and_records_each_signer(): void
    {
        [$maker, $checker, $verifier, $approver] = User::factory()->count(4)->create(['role' => 'officer_1']);
        $team = $this->team(['maker' => $maker, 'checker' => $checker, 'verifier' => $verifier, 'approver' => $approver]);
        $voucherId = $this->createVoucher($maker, $team);

        $this->act($maker, $voucherId, 'prepare')->assertOk()->assertJsonPath('data.payload.workflowStatus', 'prepared')
            ->assertJsonPath('data.payload.projectName', 'CREFA')->assertJsonPath('data.waiting_for', 'a Checker in CREFA');
        $this->getJson('/api/admin/finance-vouchers')->assertJsonCount(1, 'data')->assertJsonPath('data.0.can_act', false);
        $this->act($maker, $voucherId, 'check')->assertForbidden();

        // Only the team's Checker sees it in their queue.
        Sanctum::actingAs($verifier);
        $this->getJson('/api/admin/finance-vouchers')->assertJsonCount(0, 'data');
        Sanctum::actingAs($checker);
        $this->getJson('/api/admin/finance-vouchers')->assertJsonCount(1, 'data')->assertJsonPath('data.0.can_act', true);
        $this->act($checker, $voucherId, 'check')->assertOk()->assertJsonPath('data.payload.financeWorkflow.events.1.actor_id', $checker->id);
        Sanctum::actingAs($maker);
        $this->putJson("/api/admin/finance-vouchers/{$voucherId}", $this->voucherPayload())->assertUnprocessable();

        $this->act($approver, $voucherId, 'verify')->assertForbidden()->assertJsonPath('message', 'You can’t sign this step. It needs a Verifier in CREFA.');
        $this->act($verifier, $voucherId, 'verify')->assertOk()->assertJsonPath('data.waiting_for', 'an Approver in CREFA');
        $this->act($approver, $voucherId, 'approve')->assertOk()->assertJsonPath('data.payload.workflowStatus', 'approved')
            ->assertJsonPath('data.payload.financeWorkflow.events.3.actor_id', $approver->id)->assertJsonPath('data.can_edit', false);
    }

    public function test_authority_counts_only_in_its_own_team(): void
    {
        [$maker, $crefaChecker, $escmChecker] = User::factory()->count(3)->create(['role' => 'officer_2']);
        $crefa = $this->team(['maker' => $maker, 'checker' => $crefaChecker]);
        $this->team(['checker' => $escmChecker], 'ESCM');
        $voucherId = $this->createVoucher($maker, $crefa);
        $this->act($maker, $voucherId, 'prepare')->assertOk();

        $this->act($escmChecker, $voucherId, 'check')->assertForbidden();
        $this->act($crefaChecker, $voucherId, 'check')->assertOk();
    }

    public function test_one_person_holding_several_authorities_still_signs_only_one_step(): void
    {
        [$maker, $staffB, $other] = User::factory()->count(3)->create(['role' => 'officer_1']);
        $team = $this->team(['maker' => $maker, 'checker' => $staffB, 'verifier' => [$staffB, $other]]);
        $voucherId = $this->createVoucher($maker, $team);
        $this->act($maker, $voucherId, 'prepare')->assertOk();

        $this->act($staffB, $voucherId, 'check')->assertOk();
        $this->act($staffB, $voucherId, 'verify')->assertForbidden()->assertJsonPath('message', 'A different staff member must complete each workflow stage.');
        $this->act($other, $voucherId, 'verify')->assertOk();
    }

    public function test_sending_needs_a_team_where_the_owner_is_a_maker(): void
    {
        [$owner, $checker] = User::factory()->count(2)->create(['role' => 'officer_1']);
        $team = $this->team(['checker' => $checker]);

        $noTeam = $this->createVoucher($owner, null);
        $this->act($owner, $noTeam, 'prepare')->assertUnprocessable()->assertJsonPath('message', 'Choose the team (project) this voucher is for.');
        $notMaker = $this->createVoucher($owner, $team);
        $this->act($owner, $notMaker, 'prepare')->assertForbidden()->assertJsonPath('message', 'You’re not a Maker in CREFA, so you can’t send this voucher for approval. Ask a Master Admin to assign you.');
    }

    public function test_a_master_admin_can_step_in_at_any_stage_but_not_twice(): void
    {
        $maker = User::factory()->create(['role' => 'officer_1']);
        $master = User::factory()->create(['role' => 'admin']);
        $team = $this->team(['maker' => $maker]);
        $voucherId = $this->createVoucher($maker, $team);
        $this->act($maker, $voucherId, 'prepare')->assertOk();

        $this->act($master, $voucherId, 'check')->assertOk();
        $this->act($master, $voucherId, 'verify')->assertForbidden();
    }

    public function test_vouchers_sent_before_teams_existed_finish_under_the_old_rules(): void
    {
        $owner = User::factory()->create(['role' => 'officer_1']);
        [$manager, $eventAdmin] = [User::factory()->create(['role' => 'manager']), User::factory()->create(['role' => 'event_admin'])];
        $voucher = $owner->financeVouchers()->create(['voucher_number' => 'GV-OLD-1', 'payload' => ['workflowStatus' => 'prepared', 'financeWorkflow' => ['events' => [['action' => 'prepare', 'actor_id' => $owner->id]]], 'lines' => []]]);

        $this->act($manager, $voucher->id, 'check')->assertOk()->assertJsonPath('data.team', null);
        $this->act($manager, $voucher->id, 'verify')->assertForbidden();
        $this->act($eventAdmin, $voucher->id, 'verify')->assertOk()->assertJsonPath('data.waiting_for', 'a Master Admin to approve');
    }

    public function test_others_cannot_see_a_draft_or_a_voucher_they_cannot_sign(): void
    {
        $owner = User::factory()->create(['role' => 'officer_0']);
        $otherOfficer = User::factory()->create(['role' => 'officer_3']);
        $voucherId = $this->createVoucher($owner, $this->team(['maker' => $owner]));

        Sanctum::actingAs($otherOfficer);
        $this->getJson('/api/admin/finance-vouchers')->assertJsonCount(0, 'data');
        $this->getJson("/api/admin/finance-vouchers/{$voucherId}")->assertForbidden();
        $this->assertSame(1, FinanceVoucher::count());
    }
}
