<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GiftHandout extends Model
{
    /** How long the person who gave a gift (or the event's owner) may take it back as a mistake. */
    public const UNDO_MINUTES = 5;

    protected $fillable = ['registration_id', 'event_id', 'given_by', 'given_at'];

    protected function casts(): array
    {
        return ['given_at' => 'datetime'];
    }

    public function registration(): BelongsTo { return $this->belongsTo(Registration::class); }
    public function event(): BelongsTo { return $this->belongsTo(Event::class); }
    public function giver(): BelongsTo { return $this->belongsTo(User::class, 'given_by'); }

    /** Within a few minutes anyone at the desk may undo it; after that only a Master Admin. */
    public function canBeUndoneBy(User $user): bool
    {
        return $user->isMasterAdmin() || $this->given_at->gt(now()->subMinutes(self::UNDO_MINUTES));
    }

    public function present(): array
    {
        return [
            'given_at' => $this->given_at?->toIso8601String(),
            'given_by' => $this->giver?->name,
        ];
    }
}
