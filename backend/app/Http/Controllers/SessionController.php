<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** The devices signed in to your account, and signing the others out. */
class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentId = $this->currentId($request);
        $sessions = $request->user()->tokens()->latest('last_used_at')->latest('id')->get()
            ->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'device' => $token->name === 'web' ? 'Web browser' : $token->name,
                'signed_in_at' => $token->created_at?->toIso8601String(),
                'last_used_at' => ($token->last_used_at ?? $token->created_at)?->toIso8601String(),
                'current' => $token->id === $currentId,
            ])
            ->sortByDesc('current')->values();

        return response()->json(['data' => $sessions]);
    }

    public function destroyOthers(Request $request): JsonResponse
    {
        $count = $request->user()->tokens()->when($this->currentId($request), fn ($query, int $id) => $query->whereKeyNot($id))->delete();
        if ($count) ActivityLog::record('account.signed_out_elsewhere', $request->user(), ['devices' => $count], $request->user()->name);

        return response()->json(['message' => $count ? "Signed out of {$count} other ".($count === 1 ? 'device.' : 'devices.') : 'No other devices were signed in.', 'count' => $count]);
    }

    private function currentId(Request $request): ?int
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token->id : null;
    }
}
