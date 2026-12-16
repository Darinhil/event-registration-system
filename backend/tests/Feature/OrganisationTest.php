<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Position;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganisationTest extends TestCase
{
    use RefreshDatabase;

    private function master(): User
    {
        $master = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($master);

        return $master;
    }

    private function teamId(string $name): int { return Team::where('name', $name)->value('id'); }

    public function test_the_organisations_teams_and_positions_are_there_from_the_start(): void
    {
        $this->master();
        $data = $this->getJson('/api/admin/organisation')->assertOk()->json('data');

        $this->assertContains('CREFA', array_column($data['teams'], 'name'));
        $this->assertSame('Executive Director', $data['positions'][0]['name']);
        $this->assertSame(['maker', 'checker', 'reviewer', 'verifier', 'approver'], $data['authorities']);
    }

    public function test_a_master_admin_assigns_a_position_and_authorities_in_several_teams(): void
    {
        $this->master();
        $staff = User::factory()->create(['role' => 'officer_2', 'name' => 'Staff One']);
        $officer = Position::where('name', 'Officer')->value('id');

        $this->putJson("/api/admin/admin-accounts/{$staff->id}/assignment", ['position_id' => $officer, 'teams' => [
            ['team_id' => $this->teamId('CREFA'), 'authorities' => ['verifier']],
            ['team_id' => $this->teamId('Operation'), 'authorities' => ['maker', 'checker']],
        ]])->assertOk()
            ->assertJsonPath('data.position.name', 'Officer')
            ->assertJsonPath('data.teams.0.name', 'CREFA')->assertJsonPath('data.teams.0.authorities', ['verifier'])
            ->assertJsonPath('data.teams.1.authorities', ['maker', 'checker']);

        // The list and the chain view show it.
        $this->getJson('/api/admin/admin-accounts')->assertJsonFragment(['name' => 'Staff One'])->assertJsonFragment(['authorities' => ['maker', 'checker']]);
        $crefa = collect($this->getJson('/api/admin/organisation')->json('data.teams'))->firstWhere('name', 'CREFA');
        $this->assertSame('Staff One', $crefa['chain']['verifier'][0]['name']);
        $this->assertSame([], $crefa['chain']['approver']);
        $this->assertSame(['from' => null, 'to' => 'CREFA: Verifier; Operation: Maker, Checker'], ActivityLog::where('action', 'account.assignment_changed')->first()->details['teams']);

        // Assigning again replaces everything they had.
        $this->putJson("/api/admin/admin-accounts/{$staff->id}/assignment", ['position_id' => null, 'teams' => []])->assertOk()->assertJsonPath('data.teams', []);
        $this->assertSame(0, $staff->teamAuthorities()->count());
    }

    public function test_assignments_are_checked(): void
    {
        $this->master();
        $staff = User::factory()->create(['role' => 'officer_1']);
        $attendee = User::factory()->create(['role' => 'attendee']);
        $crefa = $this->teamId('CREFA');

        $this->putJson("/api/admin/admin-accounts/{$staff->id}/assignment", ['teams' => [['team_id' => $crefa, 'authorities' => []]]])->assertJsonValidationErrors('teams.0.authorities');
        $this->putJson("/api/admin/admin-accounts/{$staff->id}/assignment", ['teams' => [['team_id' => $crefa, 'authorities' => ['boss']]]])->assertJsonValidationErrors('teams.0.authorities.0');
        $this->putJson("/api/admin/admin-accounts/{$staff->id}/assignment", ['teams' => [['team_id' => $crefa, 'authorities' => ['maker']], ['team_id' => $crefa, 'authorities' => ['checker']]]])->assertJsonValidationErrors('teams.1.team_id');
        $this->putJson("/api/admin/admin-accounts/{$attendee->id}/assignment", ['teams' => []])->assertNotFound();
    }

    public function test_teams_and_positions_are_added_renamed_archived_and_only_deleted_when_unused(): void
    {
        $this->master();
        $team = $this->postJson('/api/admin/teams', ['name' => 'WASH'])->assertCreated()->json('data');
        $this->postJson('/api/admin/teams', ['name' => 'WASH'])->assertJsonValidationErrors('name');
        $this->putJson("/api/admin/teams/{$team['id']}", ['name' => 'WASH-2', 'archived' => true])->assertOk()->assertJsonPath('data.name', 'WASH-2');
        $this->assertNotNull(Team::find($team['id'])->archived_at);

        $used = User::factory()->create(['role' => 'officer_1']);
        Team::find($this->teamId('CREFA'))->authorities()->create(['user_id' => $used->id, 'authority' => 'maker']);
        $this->deleteJson('/api/admin/teams/'.$this->teamId('CREFA'))->assertUnprocessable();
        $this->deleteJson("/api/admin/teams/{$team['id']}")->assertOk();

        $position = $this->postJson('/api/admin/positions', ['name' => 'Driver'])->assertCreated()->json('data');
        $used->forceFill(['position_id' => $position['id']])->save();
        $this->deleteJson("/api/admin/positions/{$position['id']}")->assertUnprocessable();
        $this->putJson("/api/admin/positions/{$position['id']}", ['archived' => true])->assertOk();
        $this->putJson("/api/admin/admin-accounts/{$used->id}/assignment", ['position_id' => $position['id'], 'teams' => []])->assertJsonValidationErrors('position_id');
    }

    public function test_only_master_admins_manage_it_and_staff_see_their_own_teams(): void
    {
        $staff = User::factory()->create(['role' => 'event_admin']);
        Team::find($this->teamId('ESCM'))->authorities()->create(['user_id' => $staff->id, 'authority' => 'checker']);
        Sanctum::actingAs($staff);

        $this->getJson('/api/admin/organisation')->assertForbidden();
        $this->postJson('/api/admin/teams', ['name' => 'Mine'])->assertForbidden();
        $this->putJson("/api/admin/admin-accounts/{$staff->id}/assignment", ['teams' => []])->assertForbidden();
        $mine = collect($this->getJson('/api/admin/teams')->assertOk()->json('data'))->firstWhere('name', 'ESCM');
        $this->assertSame(['checker'], $mine['my_authorities']);
    }
}
