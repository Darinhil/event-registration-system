<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RegistrationResource extends JsonResource
{
    /**
     * People register once and check in once per day with the same pass. "checked_in_at" above is
     * the check-in for the day check-in is open for (today while the event is on); this adds that
     * day and every day of the event with its check-in.
     */
    private function attendance(): array
    {
        $event = $this->event;
        if (! $event) return ['is_multi_day' => false, 'check_in_day' => null, 'attendance_days' => []];
        $day = $event->checkInDay();
        $checkIns = $this->checkIns->keyBy(fn ($checkIn) => $checkIn->attendanceDay());

        return [
            'is_multi_day' => $event->isMultiDay(),
            'check_in_day' => $day ? ['date' => $day, 'day_number' => $event->dayNumber($day), 'label' => $event->dayLabel($day)] : null,
            'check_in_closed_reason' => $event->status === 'cancelled' ? 'This event was cancelled, so check-in is closed.' : ($day ? null : 'This event has ended, so check-in is closed.'),
            'attendance_days' => collect($event->days())->map(fn (string $date) => [
                'date' => $date,
                'day_number' => $event->dayNumber($date),
                'checked_in_at' => $checkIns->get($date)?->checked_in_at?->toIso8601String(),
            ])->all(),
        ];
    }

    // form_data is returned as an object: JsonResource re-indexes nested arrays whose keys are all
    // numeric, which turned answers keyed by field id ({"1": .., "2": ..}) into a list and shifted them.
    public function toArray(Request $request): array { $settings = $this->event?->form_config['settings'] ?? []; $deadline = $settings['registration_end'] ?? null; $isStaff = (bool) $request->user()?->isStaff(); $isOwner = (int) $request->user()?->id === (int) $this->user_id; return ['id' => $this->id, 'registration_code' => $this->registration_code, 'event_id' => $this->event_id, 'form_data' => $this->when(! $isStaff || $isOwner, (object) ($this->form_data ?? [])), 'form_values' => $this->form_values, 'event_name' => $this->event_name, 'event_date' => $this->event_date?->toIso8601String(), 'event_location' => $this->event_location, 'full_name' => $this->full_name, 'gender' => $this->gender, 'age' => $this->age, 'phone' => $this->phone, 'email' => $this->email, 'organization' => $this->organization, 'address' => $this->address, 'business_entity' => $this->business_entity, 'position' => $this->position, 'telephone' => $this->telephone, 'profile_photo' => $this->profile_photo, 'emergency_contact_name' => $this->emergency_contact_name, 'emergency_contact_phone' => $this->emergency_contact_phone, 'age_group' => $this->age_group, 'disability_type' => json_decode($this->disability_type ?: '[]', true), 'photo_consent' => $this->photo_consent, 'signature' => $this->signature, 'qr_token' => $this->qr_token, 'status' => $this->status, 'updated_at' => $this->updated_at?->toIso8601String(), 'registration_deadline' => $deadline, 'allow_user_edit' => (bool) ($settings['allow_user_edit'] ?? false), 'success_message' => $settings['success_message'] ?? null, 'ask_after_check_in' => (bool) ($settings['ask_after_check_in'] ?? false), 'after_check_in' => $this->afterCheckIn(), 'gift' => $this->giftInfo(), 'gift_received' => $this->gift_received, 'after_check_in_answered_at' => $this->after_check_in_answered_at?->toIso8601String(), 'can_edit' => $this->isEditable(),'checked_in_at' => $this->currentCheckIn()?->checked_in_at?->toIso8601String(), ...$this->attendance(), 'event_starts_at' => $this->whenLoaded('event', fn () => $this->event?->starts_at?->toIso8601String()), 'event_ends_at' => $this->whenLoaded('event', fn () => $this->event?->ends_at?->toIso8601String()), 'event_current_location' => $this->whenLoaded('event', fn () => $this->event?->location), 'event_current_location_url' => $this->whenLoaded('event', fn () => $this->event?->location_url), 'can_cancel' => ! $this->checkIns->isNotEmpty() && ! ($this->relationLoaded('event') && ($this->event?->ends_at?->isPast() ?? false))]; }

    /** The event's gift, and when and by whom it was handed over (staff record it at the gift desk). */
    private function giftInfo(): array
    {
        $gift = $this->event?->gift();
        if (! ($gift['enabled'] ?? false)) return ['enabled' => false];

        return ['enabled' => true, 'name' => $gift['name'], ...($this->giftHandout?->present() ?? ['given_at' => null, 'given_by' => null])];
    }

    /** The questions after check-in, and this attendee's answers by question id. */
    private function afterCheckIn(): array
    {
        $questions = $this->event?->afterCheckInQuestions() ?? [];

        return ['questions' => $questions, 'answers' => (object) $this->resource->afterCheckInAnswers($questions)];
    }
}
