<?php

namespace App\Support;

use App\Models\Team;
use App\Models\TeamAuthority;
use App\Models\User;

/**
 * Who may sign a step of a finance document (Admin Accounts → Assign): the people with that authority
 * in the document's team. Master Admins can step in at any stage. Documents made before teams existed
 * keep the old rule by role. Either way, a different person signs each step (the callers check that).
 */
final class Approvals
{
    /** Older documents with no team: who could sign each step by role. */
    private const LEGACY_ROLES = [
        'checker' => ['manager', 'event_admin', 'admin'],
        'reviewer' => ['event_admin', 'admin'],
        'verifier' => ['event_admin', 'admin'],
        'approver' => ['admin'],
    ];

    public static function canSign(User $user, ?int $teamId, string $authority): bool
    {
        if ($user->isMasterAdmin()) return true;
        if ($teamId) return TeamAuthority::where(['team_id' => $teamId, 'user_id' => $user->id, 'authority' => $authority])->exists();

        return in_array($user->role, self::LEGACY_ROLES[$authority] ?? [], true);
    }

    /** "a Checker in CREFA", or the old role wording for documents with no team. */
    public static function waitingFor(?int $teamId, string $authority): string
    {
        $team = $teamId ? Team::find($teamId)?->name : null;
        if ($team) return (str_starts_with($authority, 'a') ? 'an ' : 'a ').ucfirst($authority)." in {$team}";

        return match ($authority) {
            'checker' => 'a Manager, Event Admin or Master Admin to check',
            'reviewer' => 'an Event Admin or Master Admin to review',
            'verifier' => 'an Event Admin or Master Admin to verify',
            default => 'a Master Admin to approve',
        };
    }

    /** The team the person must be a Maker in to send a document for approval (Master Admins: any team). */
    public static function assertMaker(User $user, ?int $teamId, string $document): void
    {
        abort_unless($teamId, 422, "Choose the team (project) this {$document} is for.");
        $team = Team::find($teamId);
        abort_unless($team && $team->archived_at === null, 422, 'This team is archived. Choose another team.');
        abort_unless($user->isMasterAdmin() || $team->allows($user, 'maker'), 403, "You’re not a Maker in {$team->name}, so you can’t send this {$document} for approval. Ask a Master Admin to assign you.");
    }
}
