<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A job title from the organisation's list (Executive Director, Officer…); each staff member has one. */
class Position extends Model
{
    protected $fillable = ['name', 'sort_order', 'archived_at'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'sort_order' => 'integer'];
    }

    public function users(): HasMany { return $this->hasMany(User::class); }

    public function scopeActive(Builder $query): Builder { return $query->whereNull('archived_at'); }
}
