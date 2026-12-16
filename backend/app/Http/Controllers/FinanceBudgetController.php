<?php

namespace App\Http\Controllers;

use App\Models\FinanceBudget;
use App\Models\Team;
use App\Models\User;
use App\Support\Approvals;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Project budgets: the owner (a Maker in the team) submits, then the team's Checker, Reviewer and
 * Approver sign in turn, each a different person (Approvals). Any of them can return it for changes.
 */
class FinanceBudgetController extends Controller
{
    /** At each status: the action that comes next, the status it leads to, and the authority that signs it. */
    private const NEXT_STEP = ['submitted' => ['check', 'checked', 'checker'], 'checked' => ['review', 'reviewed', 'reviewer'], 'reviewed' => ['approve', 'approved', 'approver']];

    /** Their own budgets, and others' waiting at a step they may sign. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $budgets = FinanceBudget::query()
            ->with(['user:id,name', 'team:id,name'])
            ->where(fn (Builder $query) => $query->where('user_id', $user->id)
                ->orWhere(fn (Builder $queue) => $queue->where('user_id', '!=', $user->id)->whereIn('workflow_status', array_keys(self::NEXT_STEP))))
            ->latest('updated_at')
            ->limit(250)
            ->get()
            ->filter(fn (FinanceBudget $budget) => $budget->user_id === $user->id || $this->canAct($budget, $user))
            ->map(fn (FinanceBudget $budget) => $this->present($budget, $user))
            ->values();

        return response()->json(['data' => $budgets]);
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $this->validatedPayload($request);
        $submit = ($payload['action'] ?? 'save') === 'submit';
        unset($payload['action']);
        if ($submit) Approvals::assertMaker($request->user(), $payload['teamId'] ?? null, 'budget');
        $status = $submit ? 'submitted' : 'draft';
        $payload['workflowEvents'] = $submit ? [$this->event($request->user(), 'submit')] : [];
        $budget = $request->user()->financeBudgets()->create($this->summary($payload, $status) + ['payload' => $payload]);

        return response()->json(['data' => $this->present($budget->load(['user:id,name', 'team:id,name']), $request->user())], 201);
    }

    public function update(Request $request, int $financeBudget): JsonResponse
    {
        $budget = FinanceBudget::query()->where('user_id', $request->user()->id)->findOrFail($financeBudget);
        abort_unless(in_array($budget->workflow_status, ['draft', 'returned'], true), 422, 'Only draft or returned budgets can be edited.');
        $payload = $this->validatedPayload($request);
        $submit = ($payload['action'] ?? 'save') === 'submit';
        unset($payload['action']);
        if ($submit) Approvals::assertMaker($request->user(), $payload['teamId'] ?? null, 'budget');
        $status = $submit ? 'submitted' : ($budget->workflow_status === 'returned' ? 'returned' : 'draft');
        $payload['workflowEvents'] = [...($budget->payload['workflowEvents'] ?? []), ...($submit ? [$this->event($request->user(), 'submit')] : [])];
        $budget->update($this->summary($payload, $status) + ['payload' => $payload]);

        return response()->json(['data' => $this->present($budget->fresh(['user:id,name', 'team:id,name']), $request->user())]);
    }

    public function transition(Request $request, int $financeBudget): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['action' => ['required', Rule::in(['check', 'review', 'approve', 'return'])]]);

        $budget = DB::transaction(function () use ($user, $financeBudget, $data): FinanceBudget {
            $budget = FinanceBudget::query()->lockForUpdate()->findOrFail($financeBudget);
            $step = self::NEXT_STEP[$budget->workflow_status] ?? null;
            abort_unless($step && in_array($data['action'], [$step[0], 'return'], true), 422, 'This workflow action is not available at the current stage.');
            abort_if($budget->user_id === $user->id || in_array($user->id, $this->signedSinceSubmit($budget), true), 403, 'A different staff member must complete each workflow stage.');
            abort_unless(Approvals::canSign($user, $budget->team_id, $step[2]), 403, 'You can’t sign this step. It needs '.Approvals::waitingFor($budget->team_id, $step[2]).'.');

            $payload = $budget->payload ?? [];
            $payload['workflowEvents'] = [...($payload['workflowEvents'] ?? []), $this->event($user, $data['action'])];
            $budget->update(['workflow_status' => $data['action'] === 'return' ? 'returned' : $step[1], 'payload' => $payload]);

            return $budget;
        });
        \App\Models\ActivityLog::record('finance_budget.'.$data['action'], $budget, ['status' => $budget->workflow_status], $budget->budget_number ?: 'Budget #'.$budget->id);

        return response()->json(['data' => $this->present($budget->fresh(['user:id,name', 'team:id,name']), $user)]);
    }

    private function canAct(FinanceBudget $budget, User $user): bool
    {
        $step = self::NEXT_STEP[$budget->workflow_status] ?? null;

        return $step !== null && $budget->user_id !== $user->id && ! in_array($user->id, $this->signedSinceSubmit($budget), true)
            && Approvals::canSign($user, $budget->team_id, $step[2]);
    }

    /** Who has signed since it was last sent for approval (a returned budget starts a fresh round). */
    private function signedSinceSubmit(FinanceBudget $budget): array
    {
        $events = $budget->payload['workflowEvents'] ?? [];
        $lastSubmit = collect($events)->keys()->filter(fn ($index) => ($events[$index]['action'] ?? null) === 'submit')->last();

        return collect($events)->slice($lastSubmit === null ? 0 : $lastSubmit + 1)->pluck('actor_id')->map(fn ($id) => (int) $id)->all();
    }

    private function event(User $user, string $action): array
    {
        return ['action' => $action, 'actor_id' => $user->id, 'actor_name' => $user->name, 'acted_at' => now()->toIso8601String()];
    }

    private function present(FinanceBudget $budget, User $viewer): array
    {
        $step = self::NEXT_STEP[$budget->workflow_status] ?? null;

        return [
            ...$budget->only(['id', 'user_id', 'team_id', 'budget_number', 'department', 'project_name', 'fiscal_year', 'workflow_status', 'payload', 'created_at', 'updated_at']),
            'owner_name' => $budget->user?->name,
            'team' => $budget->team ? ['id' => $budget->team->id, 'name' => $budget->team->name] : null,
            'is_owner' => $budget->user_id === $viewer->id,
            'can_act' => $this->canAct($budget, $viewer),
            'waiting_for' => $step ? Approvals::waitingFor($budget->team_id, $step[2]) : null,
        ];
    }

    private function validatedPayload(Request $request): array
    {
        $submit = $request->input('action') === 'submit';
        $payload = $request->validate([
            'budgetNumber' => ['required', 'string', 'max:80'],
            'department' => ['required', Rule::in(['HR and Operations', 'Activities'])],
            'teamId' => [$submit ? 'required' : 'nullable', 'integer', Rule::exists('teams', 'id')->whereNull('archived_at')],
            'projectName' => ['nullable', 'string', 'max:150'],
            'fiscalYear' => ['nullable', 'integer', 'between:2000,2200'],
            'currency' => ['required', Rule::in(['USD', 'KHR'])],
            'purpose' => ['nullable', 'string', 'max:5000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.description' => [$submit ? 'required' : 'nullable', 'string', 'max:2000'],
            'lines.*.budgetCode' => ['nullable', 'string', 'max:100'],
            'lines.*.amount' => [$submit ? 'required' : 'nullable', 'numeric', 'min:0'],
            'action' => ['sometimes', Rule::in(['save', 'submit'])],
        ], ['teamId.required' => 'Choose the team (project) this budget is for.']);
        // The team is the project: reports group by its name.
        if (! empty($payload['teamId'])) $payload['projectName'] = Team::find($payload['teamId'])->name;

        return $payload;
    }

    private function summary(array $payload, string $status): array
    {
        return [
            'team_id' => $payload['teamId'] ?? null,
            'budget_number' => $payload['budgetNumber'],
            'department' => $payload['department'],
            'project_name' => $payload['projectName'] ?? 'Unassigned',
            'fiscal_year' => $payload['fiscalYear'] ?? null,
            'workflow_status' => $status,
        ];
    }
}
