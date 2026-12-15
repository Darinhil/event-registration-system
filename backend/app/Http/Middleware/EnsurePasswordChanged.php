<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone signed in with a password a Master Admin gave them can only read their own account,
 * choose a new password or sign out until they have chosen one (users.must_change_password).
 */
class EnsurePasswordChanged
{
    private const ALLOWED = ['api/me', 'api/me/password', 'api/me/profile-photo', 'api/auth/logout'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password && ! $request->is(...self::ALLOWED)) {
            return response()->json(['message' => 'Choose a new password before you continue.', 'code' => 'password_change_required'], 403);
        }

        return $next($request);
    }
}
