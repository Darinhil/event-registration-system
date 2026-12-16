<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step a person may sign for one team, e.g. Dara is a Verifier in CREFA. */
class TeamAuthority extends Model
{
    protected $fillable = ['team_id', 'user_id', 'authority'];

    public function team(): BelongsTo { return $this->belongsTo(Team::class); }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
