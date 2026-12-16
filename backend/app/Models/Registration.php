<?php

namespace App\Models;

use App\Support\Identity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Registration extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'event_id', 'form_data', 'registration_code', 'event_name', 'event_date', 'event_location', 'full_name', 'gender', 'age', 'phone', 'email', 'organization', 'profile_photo', 'emergency_contact_name', 'emergency_contact_phone', 'age_group', 'disability_type', 'address', 'business_entity', 'position', 'telephone', 'photo_consent', 'gift_received', 'after_check_in_answered_at', 'after_check_in_answers', 'signature', 'qr_token', 'status'];

    protected $appends = [];

    /** The phone number in one form, so "012 345 678" and "+855 12345678" are found as the same person. */
    protected static function booted(): void
    {
        static::saving(function (Registration $registration): void {
            $registration->phone_normalized = Identity::phone($registration->phone) ?? Identity::phone($registration->telephone);
        });
    }

    protected function casts(): array
    {
        return ['event_date' => 'datetime', 'photo_consent' => 'boolean', 'gift_received' => 'boolean', 'after_check_in_answered_at' => 'datetime', 'after_check_in_answers' => 'array', 'age' => 'integer', 'form_data' => 'array'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function event(): BelongsTo { return $this->belongsTo(Event::class); }

    /** One check-in per day of the event. */
    public function checkIns(): HasMany { return $this->hasMany(CheckIn::class); }
    /** The latest check-in: whether this person has checked in at all. */
    public function checkIn(): HasOne { return $this->hasOne(CheckIn::class)->latestOfMany(); }
    /** Answers after check-in by question id; photo consent and the gift come from their own columns once answered. */
    public function afterCheckInAnswers(array $questions): array
    {
        if (! $this->after_check_in_answered_at) return [];
        $stored = (array) ($this->after_check_in_answers ?? []);

        return collect($questions)->mapWithKeys(fn (array $question) => [
            $question['id'] => $question['maps_to'] ? $this->{$question['maps_to']} : ($stored[$question['id']] ?? null),
        ])->all();
    }

    /** The gift handed over at the event's gift desk, when the event gives one. */
    public function giftHandout(): HasOne { return $this->hasOne(GiftHandout::class); }

    /** The check-in for the day check-in is open for now (today while the event is on); once the event is over, the latest. */
    public function currentCheckIn(): ?CheckIn
    {
        $day = $this->event?->checkInDay();

        return $day
            ? $this->checkIns->first(fn (CheckIn $checkIn) => $checkIn->attendanceDay() === $day)
            : $this->checkIns->sortByDesc('checked_in_at')->first();
    }

    /** Organisers allow edits per event, until the deadline. An event that is over or cancelled is a closed record. */
    public function isEditable(): bool
    {
        $event = $this->event;
        if (! $event || ! ($event->form_config['settings']['allow_user_edit'] ?? false)) return false;
        if ($event->status === 'cancelled' || $event->ends_at?->isPast()) return false;

        return ! $event->registrationClosesAt()?->isPast();
    }

    /**
     * Attach "form_values": the answers the user submitted on the registration form,
     * resolved from form_data (keyed by field id) into label => value pairs. Only
     * fields whose answer has content are included. Pass a preloaded collection of
     * FormField models to avoid extra queries when resolving many registrations.
     */
    public function append_form_values($fields = null): self
    {
        $formData = (array) ($this->form_data ?? []);
        if ($formData === []) {
            $this->form_values = [];

            return $this;
        }

        $fields ??= $this->event?->formFields ?? FormField::whereIn('id', array_keys($formData))->get();
        // Fields removed after people registered keep their label here (see FormFieldSync).
        $archived = collect($this->event?->form_config['archived_fields'] ?? [])->mapWithKeys(fn ($label, $id) => [(int) $id => $label]);
        $labels = collect(collect($fields)->pluck('label', 'id')->all() + $archived->all());

        $values = [];
        foreach ($formData as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            if (is_array($value)) {
                $value = implode(', ', array_map(fn ($item) => (string) $item, $value));
            }
            // Single checkboxes are stored as booleans; show them as words in lists and exports.
            if (is_bool($value)) $value = $value ? 'Yes' : 'No';
            $label = $labels[$key] ?? $labels[(int) $key] ?? null;
            $values[$label ?? (is_string($key) ? $key : "field_{$key}")] = $value;
        }
        $this->form_values = $values;

        return $this;
    }
}
