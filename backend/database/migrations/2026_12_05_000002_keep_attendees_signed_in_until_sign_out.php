<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Attendees now stay signed in until they sign out (AuthController::issueToken). Attendees who are
 * signed in already keep that session too, instead of being sent to sign in once more when their
 * old 30-day token runs out. Expired tokens and staff tokens are left as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('expires_at', '>', now())
            ->whereIn('tokenable_id', DB::table('users')->whereNotIn('role', User::STAFF_ROLES)->select('id'))
            ->update(['expires_at' => null]);
    }

    // The old expiry dates aren't kept; those sessions simply last until sign-out.
    public function down(): void {}
};
