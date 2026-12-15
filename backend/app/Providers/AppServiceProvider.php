<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\ServiceProvider;
use App\Models\User;

class AppServiceProvider extends ServiceProvider
{
    /** A sign-in that hasn't been used for this many days stops working, on every device. */
    public const SIGN_IN_IDLE_DAYS = 30;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('manage-events', fn (User $user): bool => in_array($user->role, ['admin', 'event_admin'], true));
        Gate::define('use-personnel-portal', fn (User $user): bool => $user->isStaff());
        Gate::define('manage-admin-accounts', fn (User $user): bool => $user->isMasterAdmin());

        // An unused sign-in stops working after SIGN_IN_IDLE_DAYS, except for someone registered for an event that
        // hasn't ended: they register months ahead and must still open their pass and check in at the entrance.
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            if (! $isValid) return false;
            if (($token->last_used_at ?? $token->created_at)?->gt(now()->subDays(self::SIGN_IN_IDLE_DAYS))) return true;
            $user = $token->tokenable;

            return $user instanceof User && ! $user->isStaff() && $user->registrations()
                ->where('status', '!=', 'cancelled')
                ->whereHas('event', fn ($event) => $event->where('status', '!=', 'cancelled')->where('ends_at', '>=', now()))
                ->exists();
        });
    }
}
