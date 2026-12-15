<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who changed what, and when. Rows are only ever added; entries older than two years
 * are removed by `php artisan model:prune` (scheduled nightly).
 */
class ActivityLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    /** Never stored, whatever a caller passes in. */
    private const SECRET = ['password', 'password_confirmation', 'current_password', 'new_password', 'new_password_confirmation', 'token', 'remember_token', 'qr_token', 'check_in_qr_token'];

    protected $fillable = ['actor_id', 'actor_name', 'action', 'subject_type', 'subject_id', 'subject_label', 'details', 'ip', 'user_agent', 'created_at'];

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_id'); }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subYears(2));
    }

    /**
     * Record one action by the signed-in person (or $actor). $subject is what it was done to;
     * $label names it in words that stay readable after the record itself is deleted.
     */
    public static function record(string $action, ?Model $subject = null, array $details = [], ?string $label = null, ?User $actor = null): self
    {
        $request = request();
        $actor ??= $request?->user();

        return static::create([
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name,
            'action' => $action,
            'subject_type' => $subject ? strtolower(class_basename($subject)) : null,
            'subject_id' => $subject?->getKey(),
            'subject_label' => $label !== null ? mb_substr($label, 0, 200) : null,
            'details' => self::clean($details) ?: null,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'created_at' => now(),
        ]);
    }

    /** The listed fields a save just changed, as field => [from, to]. */
    public static function diff(Model $model, array $fields): array
    {
        $before = $model->getPrevious();

        return collect($model->getChanges())->only($fields)
            ->map(fn ($to, string $field) => ['from' => $before[$field] ?? null, 'to' => $to])
            ->all();
    }

    private static function clean(array $details): array
    {
        $clean = [];
        foreach ($details as $key => $value) {
            if (in_array($key, self::SECRET, true)) continue;
            $clean[$key] = is_array($value) ? self::clean($value) : $value;
        }

        return $clean;
    }
}
