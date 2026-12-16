<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Identity;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** Roles that can sign in to the admin workspace. Keep in sync with frontend/src/stores/auth.js. */
    public const STAFF_ROLES = ['admin', 'event_admin', 'manager', 'officer_3', 'officer_2', 'officer_1', 'officer_0'];

    public function isStaff(): bool { return in_array($this->role, self::STAFF_ROLES, true); }

    /** Roles that must sign in with an authenticator app as well as their password (config/auth.php). */
    public function requiresTwoFactor(): bool { return in_array($this->role, config('auth.two_factor_roles'), true); }
    public function hasTwoFactor(): bool { return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null; }

    /** Their job title from the organisation's list. */
    public function position(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Position::class); }

    /** What they may sign in each team's approvals (Maker in Operation, Verifier in CREFA…). */
    public function teamAuthorities(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(TeamAuthority::class); }

    /** Their teams with the steps they may sign in each, as [{id, name, authorities}]. */
    public function teamsWithAuthorities(): array
    {
        $rows = $this->relationLoaded('teamAuthorities') ? $this->teamAuthorities->loadMissing('team') : $this->teamAuthorities()->with('team:id,name,archived_at')->get();

        return $rows->groupBy('team_id')
            ->map(fn ($rows) => ['id' => $rows->first()->team->id, 'name' => $rows->first()->team->name, 'archived' => $rows->first()->team->archived_at !== null,
                'authorities' => array_values(array_intersect(Team::AUTHORITIES, $rows->pluck('authority')->all()))])
            ->sortBy('name')->values()->all();
    }

    public function isMasterAdmin(): bool { return $this->role === 'admin'; }

    /** The phone number in one form, so signing in with "012345678" finds the account made with "012 345 678". */
    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            $user->phone_normalized = Identity::phone($user->phone);
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'username',
        'profile_photo',
        'personal_information',
        'professional_qualifications',
        'family_information',
        'personnel_profile',
        'personnel_profile_submitted_at',
        'password',
        'must_change_password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'personnel_profile',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'personal_information' => 'array',
            'professional_qualifications' => 'array',
            'family_information' => 'array',
            'personnel_profile' => 'array',
            'personnel_profile_submitted_at' => 'datetime',
        ];
    }

    public function registrations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Registration::class);
    }

    public function staffContracts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(StaffContract::class);
    }

    public function financeVouchers(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(FinanceVoucher::class);
    }

    public function financeBudgets(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(FinanceBudget::class);
    }
}
