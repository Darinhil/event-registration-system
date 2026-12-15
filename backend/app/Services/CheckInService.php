<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class CheckInService
{
    /**
     * Resolve a QR payload, bare qr_token or registration code to a registration
     * the given user may act on: staff for events they can view, and (when
     * $allowOwner is set) attendees for their own pass. Anything else is reported
     * as "not found" so codes for other people's registrations can't be probed.
     */
    public function findRegistration(string $credential, User $user, bool $allowOwner = false): Registration
    {
        $credential = trim($credential);
        $payload = json_decode($credential, true);
        $token = is_array($payload) ? ($payload['qr_token'] ?? null) : (Str::isUuid($credential) ? $credential : null);
        $registrationCode = is_array($payload) ? ($payload['registration_code'] ?? null) : $credential;

        $registration = ($token || $registrationCode) ? Registration::query()
            ->with(['checkIns', 'event'])
            ->when($token, fn ($query) => $query->where('qr_token', $token))
            ->when(! $token, fn ($query) => $query->where('registration_code', $registrationCode))
            ->first() : null;

        $allowed = $registration && (
            ($allowOwner && $registration->user_id === $user->id)
            || ($user->isStaff() && $registration->event && $user->can('view', $registration->event))
        );
        if (! $allowed) { throw ValidationException::withMessages(['credential' => 'Registration not found. Check the QR code or attendee code.']); }

        return $registration;
    }

    /**
     * Staff check people in from the desk. Attendees checking themselves in must
     * also present the event's entrance token, which only the QR poster at the
     * venue carries — so self check-in proves they are actually there.
     *
     * People register once and use the same pass every day: each check-in is filed under the
     * event day it is for (today while the event is on), once per day.
     */
    public function checkIn(string $credential, User $user, ?string $entranceToken = null, ?bool $photoConsent = null): CheckIn
    {
        $registration = $this->findRegistration($credential, $user, allowOwner: true);
        if ($registration->event?->status === 'cancelled') { throw ValidationException::withMessages(['credential' => 'This event was cancelled, so check-in is closed.']); }
        $atDesk = $user->isStaff() && $registration->event && $user->can('view', $registration->event);
        $venueToken = (string) $registration->event?->check_in_qr_token;
        if (! $atDesk && ($venueToken === '' || ! is_string($entranceToken) || ! hash_equals($venueToken, $entranceToken))) {
            throw ValidationException::withMessages(['entrance_token' => 'Scan the check-in QR code at the event entrance to check in.']);
        }
        $day = $registration->event?->checkInDay();
        if (! $day) { throw ValidationException::withMessages(['credential' => 'This event has ended, so check-in is closed.']); }

        return $this->recordCheckIn($registration, $user, $day, $photoConsent);
    }

    /**
     * File one check-in for one day of the event. A registration is checked in at most once per day;
     * its other days and earlier check-ins are never touched.
     */
    public function recordCheckIn(Registration $registration, User $user, string $day, ?bool $photoConsent = null, ?\Illuminate\Support\Carbon $at = null): CheckIn
    {
        $event = $registration->event;
        $alreadyIn = fn () => ValidationException::withMessages(['credential' => $event?->isMultiDay()
            ? 'This registration is already checked in for '.$event->dayLabel($day).'.'
            : 'This registration is already checked in.']);
        if ($registration->checkIns()->where('attendance_date', $day)->exists()) { throw $alreadyIn(); }

        // Two desks can scan the same pass at once; the unique index (one per registration per day) decides who wins.
        try {
            return DB::transaction(function () use ($registration, $user, $photoConsent, $day, $at): CheckIn {
                $checkIn = $registration->checkIns()->create(['attendance_date' => $day, 'checked_in_at' => $at ?? now(), 'checked_in_by' => $user->id]);
                $registration->update([
                    'status' => 'checked_in',
                    ...($photoConsent === null ? [] : ['photo_consent' => $photoConsent]),
                ]);
                \App\Models\ActivityLog::record('check_in.created', $registration, ['event' => $registration->event?->name, 'day' => $day, 'self_check_in' => $user->id === $registration->user_id, 'offline' => $at !== null], $registration->full_name ?: $registration->registration_code, $user);

                return $checkIn;
            });
        } catch (UniqueConstraintViolationException) {
            throw $alreadyIn();
        }
    }
}
