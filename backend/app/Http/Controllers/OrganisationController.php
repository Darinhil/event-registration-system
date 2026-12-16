<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\FinanceBudget;
use App\Models\Position;
use App\Models\Team;
use App\Models\TeamAuthority;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Teams, positions, and who may sign which approval step in each team (Admin Accounts, Master Admins).
 * Finance vouchers and budgets follow these chains: FinanceVoucherController, FinanceBudgetController.
 */
class OrganisationController extends Controller
{
    /** Everything the Teams & Positions tabs show: each team's chain with names under every step. */
    public function index(): JsonResponse
    {
        $authorities = TeamAuthority::with('user:id,name,role')->get()->groupBy('team_id');
        $teams = Team::orderBy('name')->get()->map(function (Team $team) use ($authorities): array {
            $rows = $authorities->get($team->id, collect());

            return [
                'id' => $team->id,
                'name' => $team->name,
                'archived' => $team->archived_at !== null,
                'members' => $rows->groupBy('user_id')->map(fn ($own) => [
                    'id' => $own->first()->user->id,
                    'name' => $own->first()->user->name,
                    'authorities' => array_values(array_intersect(Team::AUTHORITIES, $own->pluck('authority')->all())),
                ])->sortBy('name')->values(),
                'chain' => collect(Team::AUTHORITIES)->mapWithKeys(fn (string $authority) => [
                    $authority => $rows->where('authority', $authority)->map(fn ($row) => ['id' => $row->user->id, 'name' => $row->user->name])->sortBy('name')->values(),
                ]),
            ];
        });
        $positions = Position::withCount('users')->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (Position $position) => ['id' => $position->id, 'name' => $position->name, 'archived' => $position->archived_at !== null, 'users_count' => $position->users_count]);

        return response()->json(['data' => ['teams' => $teams, 'positions' => $positions, 'authorities' => Team::AUTHORITIES]]);
    }

    /** The active teams for the finance forms, with the steps this person may sign in each. */
    public function myTeams(Request $request): JsonResponse
    {
        $mine = TeamAuthority::where('user_id', $request->user()->id)->get()->groupBy('team_id');

        return response()->json(['data' => Team::active()->orderBy('name')->get()->map(fn (Team $team) => [
            'id' => $team->id,
            'name' => $team->name,
            'my_authorities' => array_values(array_intersect(Team::AUTHORITIES, $mine->get($team->id, collect())->pluck('authority')->all())),
        ])]);
    }

    public function storeTeam(Request $request): JsonResponse
    {
        $team = Team::create($request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('teams', 'name')]]));
        ActivityLog::record('team.created', $team, [], $team->name);

        return response()->json(['data' => $team], 201);
    }

    public function updateTeam(Request $request, Team $team): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('teams', 'name')->ignore($team->id)],
            'archived' => ['sometimes', 'boolean'],
        ]);
        $team->fill(array_intersect_key($data, ['name' => true]));
        if (array_key_exists('archived', $data)) $team->archived_at = $data['archived'] ? ($team->archived_at ?? now()) : null;
        $team->save();
        $changes = ActivityLog::diff($team, ['name', 'archived_at']);
        if ($changes) ActivityLog::record('team.updated', $team, $changes, $team->name);

        return response()->json(['data' => $team]);
    }

    /** Only a team nobody uses yet can be deleted; otherwise archive it so past documents keep their team. */
    public function destroyTeam(Team $team): JsonResponse
    {
        $used = $team->authorities()->exists() || FinanceBudget::where('team_id', $team->id)->exists()
            || \App\Models\FinanceVoucher::where('payload->teamId', $team->id)->exists();
        abort_if($used, 422, 'This team has people or finance documents. Archive it instead, so past records keep their team.');
        ActivityLog::record('team.deleted', null, [], $team->name);
        $team->delete();

        return response()->json(['message' => 'Team deleted.']);
    }

    public function storePosition(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('positions', 'name')]]);
        $position = Position::create([...$data, 'sort_order' => (int) Position::max('sort_order') + 1]);
        ActivityLog::record('position.created', $position, [], $position->name);

        return response()->json(['data' => $position], 201);
    }

    public function updatePosition(Request $request, Position $position): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('positions', 'name')->ignore($position->id)],
            'archived' => ['sometimes', 'boolean'],
        ]);
        $position->fill(array_intersect_key($data, ['name' => true]));
        if (array_key_exists('archived', $data)) $position->archived_at = $data['archived'] ? ($position->archived_at ?? now()) : null;
        $position->save();
        $changes = ActivityLog::diff($position, ['name', 'archived_at']);
        if ($changes) ActivityLog::record('position.updated', $position, $changes, $position->name);

        return response()->json(['data' => $position]);
    }

    public function destroyPosition(Position $position): JsonResponse
    {
        abort_if($position->users()->exists(), 422, 'Someone has this position. Archive it instead, or give them another position first.');
        ActivityLog::record('position.deleted', null, [], $position->name);
        $position->delete();

        return response()->json(['message' => 'Position deleted.']);
    }

    /** Sets a staff member's position and their authorities in each team, replacing what they had. */
    public function assign(Request $request, User $user): JsonResponse
    {
        abort_unless($user->isStaff(), 404);
        $data = $request->validate([
            'position_id' => ['nullable', 'integer', Rule::exists('positions', 'id')->whereNull('archived_at')],
            'teams' => ['present', 'array', 'max:30'],
            'teams.*.team_id' => ['required', 'integer', 'distinct', Rule::exists('teams', 'id')],
            'teams.*.authorities' => ['required', 'array', 'min:1'],
            'teams.*.authorities.*' => ['required', 'string', 'distinct', Rule::in(Team::AUTHORITIES)],
        ], [
            'teams.*.team_id.distinct' => 'Each team can be added once. Tick several authorities in the same row instead.',
            'teams.*.authorities.required' => 'Tick at least one authority for each team, or remove the team.',
            'teams.*.authorities.min' => 'Tick at least one authority for each team, or remove the team.',
            'position_id.exists' => 'Choose a position from the list.',
        ]);

        $before = ['position' => $user->position?->name, 'teams' => $this->describe($user->teamsWithAuthorities())];
        DB::transaction(function () use ($user, $data): void {
            $user->forceFill(['position_id' => $data['position_id'] ?? null])->save();
            $user->teamAuthorities()->delete();
            foreach ($data['teams'] as $team) {
                foreach ($team['authorities'] as $authority) $user->teamAuthorities()->create(['team_id' => $team['team_id'], 'authority' => $authority]);
            }
        });
        $user->load('position');
        $after = ['position' => $user->position?->name, 'teams' => $this->describe($user->teamsWithAuthorities())];
        $changes = collect($after)->filter(fn ($value, $key) => $value !== $before[$key])->map(fn ($value, $key) => ['from' => $before[$key], 'to' => $value])->all();
        if ($changes) ActivityLog::record('account.assignment_changed', $user, $changes, $user->name);

        return response()->json(['data' => self::assignment($user)]);
    }

    /** What the Admin Accounts list shows for a person: position, and teams with their authorities. */
    public static function assignment(User $user): array
    {
        return ['position' => $user->position ? ['id' => $user->position->id, 'name' => $user->position->name] : null, 'teams' => $user->teamsWithAuthorities()];
    }

    /** "CREFA: Verifier; Operation: Maker", for the activity log. */
    private function describe(array $teams): ?string
    {
        return $teams ? implode('; ', array_map(fn (array $team) => $team['name'].': '.implode(', ', array_map('ucfirst', $team['authorities'])), $teams)) : null;
    }
}
