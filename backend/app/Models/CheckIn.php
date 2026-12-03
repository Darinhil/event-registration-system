<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckIn extends Model
{
    use HasFactory;

    protected $fillable = ['registration_id', 'attendance_date', 'checked_in_at', 'checked_in_by'];

    /**
     * Each check-in is for one day of the event (attendance_date, a plain Y-m-d string: a date
     * cast would store a time too). One made without a day counts for the day check-in is open
     * for, as the check-in service would file it.
     */
    protected static function booted(): void
    {
        static::creating(function (CheckIn $checkIn): void {
            if ($checkIn->attendance_date) return;
            $checkIn->attendance_date = Registration::find($checkIn->registration_id)?->event?->checkInDay()
                ?? ($checkIn->checked_in_at ?? now())->copy()->setTimezone(config('app.business_timezone'))->toDateString();
        });
    }

    public function attendanceDay(): ?string
    {
        return $this->attendance_date ? substr((string) $this->attendance_date, 0, 10) : null;
    }

    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime'];
    }

    public function registration(): BelongsTo { return $this->belongsTo(Registration::class); }
    public function staff(): BelongsTo { return $this->belongsTo(User::class, 'checked_in_by'); }
}