<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A team (project) such as CREFA: finance vouchers and budgets belong to one, and its people approve them. */
class Team extends Model
{
    /** The approval chain, in order. A different person must sign each step of one document. */
    public const AUTHORITIES = ['maker', 'checker', 'reviewer', 'verifier', 'approver'];

    protected $fillable = ['name', 'archived_at'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    public function authorities(): HasMany { return $this->hasMany(TeamAuthority::class); }

    public function scopeActive(Builder $query): Builder { return $query->whereNull('archived_at'); }

    /** Whether this person may sign this step for the team. */
    public function allows(User $user, string $authority): bool
    {
        return $this->authorities()->where('user_id', $user->id)->where('authority', $authority)->exists();
    }
}
