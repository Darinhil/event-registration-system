<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinanceBudgetWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $maker;
    private User $checker;
    private User $reviewer;
    private User $approver;
    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->maker, $this->checker, $this->reviewer, $this->approver] = User::factory()->count(4)->create(['role' => 'officer_1']);
        $this->team = Team::where('name', 'AWR')->firstOrFail();
        foreach (['maker' => $this->maker, 'checker' => $this->checker, 'reviewer' => $this->reviewer, 'approver' => $this->approver] as $authority => $user) {
            $this->team->authorities()->create(['user_id' => $user->id, 'authority' => $authority]);
        }
    }

    private function submit(User $owner, array $overrides = [])
    {
        Sanctum::actingAs($owner);

        return $this->postJson('/api/admin/finance-budgets', array_replace(['budgetNumber' => 'BUD-1', 'department' => 'Activities', 'teamId' => $this->team->id, 'currency' => 'USD', 'lines' => [['description' => 'Training', 'amount' => 500]], 'action' => 'submit'], $overrides));
    }

    private function act(User $user, int $budgetId, string $action)
    {
        Sanctum::actingAs($user);

        return $this->patchJson("/api/admin/finance-budgets/{$budgetId}/workflow", ['action' => $action]);
    }

    public function test_the_owner_can_no_longer_approve_their_own_budget(): void
    {
        $id = $this->submit($this->maker)->assertCreated()->assertJsonPath('data.project_name', 'AWR')->assertJsonPath('data.waiting_for', 'a Checker in AWR')->json('data.id');

        foreach (['check', 'review', 'approve', 'return'] as $action) $this->act($this->maker, $id, $action)->assertStatus($action === 'check' || $action === 'return' ? 403 : 422);
    }

    public function test_a_budget_moves_through_its_teams_checker_reviewer_and_approver(): void
    {
        $id = $this->submit($this->maker)->json('data.id');

        Sanctum::actingAs($this->reviewer);
        $this->getJson('/api/admin/finance-budgets')->assertJsonCount(0, 'data');
        Sanctum::actingAs($this->checker);
        $this->getJson('/api/admin/finance-budgets')->assertJsonCount(1, 'data')->assertJsonPath('data.0.can_act', true)->assertJsonPath('data.0.owner_name', $this->maker->name);

        $this->act($this->reviewer, $id, 'review')->assertUnprocessable();
        $this->act($this->checker, $id, 'check')->assertOk()->assertJsonPath('data.workflow_status', 'checked');
        $this->act($this->approver, $id, 'review')->assertForbidden();
        $this->act($this->reviewer, $id, 'review')->assertOk()->assertJsonPath('data.waiting_for', 'an Approver in AWR');
        $this->act($this->approver, $id, 'approve')->assertOk()->assertJsonPath('data.workflow_status', 'approved')->assertJsonPath('data.waiting_for', null);
    }

    public function test_a_returned_budget_is_fixed_by_its_owner_and_starts_a_fresh_round(): void
    {
        $id = $this->submit($this->maker)->json('data.id');
        $this->act($this->checker, $id, 'check')->assertOk();
        $this->act($this->reviewer, $id, 'return')->assertOk()->assertJsonPath('data.workflow_status', 'returned');

        Sanctum::actingAs($this->maker);
        $this->putJson("/api/admin/finance-budgets/{$id}", ['budgetNumber' => 'BUD-1', 'department' => 'Activities', 'teamId' => $this->team->id, 'currency' => 'USD', 'lines' => [['description' => 'Training', 'amount' => 450]], 'action' => 'submit'])
            ->assertOk()->assertJsonPath('data.workflow_status', 'submitted');
        // The same checker can sign again in the new round.
        $this->act($this->checker, $id, 'check')->assertOk();
    }

    public function test_sending_a_budget_needs_a_team_where_the_owner_is_a_maker(): void
    {
        $this->submit($this->maker, ['teamId' => null])->assertJsonValidationErrors('teamId');
        $this->submit($this->checker)->assertForbidden();
        // A draft can be saved without a team.
        $this->submit($this->checker, ['teamId' => null, 'action' => 'save'])->assertCreated()->assertJsonPath('data.workflow_status', 'draft');
    }
}
