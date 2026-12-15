<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Services\CheckInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Check-in without internet: the desk saves the event's guest list on the staff device, checks
 * people in against it while offline, then uploads the saved scans with the time each was made.
 */
class OfflineCheckInController extends Controller
{
    public function __construct(private CheckInService $checkIns) {}

    /**
     * What the device needs to recognise a pass and nothing more: pass codes travel only as SHA-256
     * hashes, so a lost device cannot be used to forge passes. The list is for the day check-in is
     * open for; the browser deletes it once the event has ended.
     */
    public function guestList(Request $request, Event $event): JsonResponse
    {
        $day = $event->checkInDay();
        abort_unless($day, 422, 'This event has ended, so there is nothing to prepare.');
        abort_if($event->status === 'cancelled', 422, 'This event was cancelled.');

        $guests = $event->registrations()
            ->with(['checkIns:id,registration_id,attendance_date,checked_in_at', 'user:id,name,phone'])
            ->get(['id', 'user_id', 'registration_code', 'qr_token', 'full_name', 'phone', 'telephone', 'status'])
            ->map(fn (Registration $registration) => [
                'id' => $registration->id,
                'code' => $registration->registration_code,
                'token_hash' => hash('sha256', (string) $registration->qr_token),
                'name' => $registration->full_name ?: $registration->user?->name,
                'phone' => $registration->phone ?: $registration->telephone ?: $registration->user?->phone,
                'status' => $registration->status,
                'checked_in_at' => $registration->checkIns->first(fn (CheckIn $checkIn) => $checkIn->attendanceDay() === $day)?->checked_in_at?->toIso8601String(),
            ]);
        ActivityLog::record('check_in.offline_list_saved', $event, ['guests' => $guests->count(), 'day' => $day], $event->name);

        return response()->json(['data' => [
            'event' => ['id' => $event->id, 'name' => $event->name, 'starts_at' => $event->starts_at?->toIso8601String(), 'ends_at' => $event->ends_at?->toIso8601String(), 'location' => $event->location, 'day' => $day, 'day_number' => $event->isMultiDay() ? $event->dayNumber($day) : null],
            'saved_at' => now()->toIso8601String(),
            'guests' => $guests,
        ]]);
    }

    /** Scans saved offline, uploaded in one go. Each is answered on its own; sending one twice is harmless. */
    public function sync(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'scans' => ['required', 'array', 'max:500'],
            'scans.*.client_id' => ['required', 'string', 'max:64'],
            'scans.*.registration_id' => ['required', 'integer'],
            'scans.*.scanned_at' => ['required', 'date'],
            'scans.*.photo_consent' => ['nullable', 'boolean'],
        ]);

        $results = collect($data['scans'])->map(function (array $scan) use ($event, $request) {
            $registration = Registration::with(['event', 'checkIns.staff:id,name'])->where('event_id', $event->id)->find($scan['registration_id']);
            $answer = fn (string $result, string $message, ?CheckIn $checkIn = null) => [
                'client_id' => $scan['client_id'],
                'registration_id' => $scan['registration_id'],
                'name' => $registration?->full_name,
                'result' => $result,
                'message' => $message,
                'checked_in_at' => $checkIn?->checked_in_at?->toIso8601String(),
                'checked_in_by' => $checkIn?->staff?->name,
            ];
            if (! $registration) return $answer('refused', 'This person isn’t registered for this event.');
            if ($event->status === 'cancelled') return $answer('refused', 'This event was cancelled.');
            if (in_array(strtolower((string) $registration->status), ['cancelled', 'canceled', 'rejected', 'void'], true)) return $answer('refused', 'This registration is cancelled.');

            // The device's clock can be wrong; a scan can't be in the future.
            $at = Carbon::parse($scan['scanned_at'])->min(now());
            $day = $event->checkInDay($at);
            if (! $day) return $answer('refused', 'The event had ended when this was scanned.');

            try {
                $checkIn = $this->checkIns->recordCheckIn($registration, $request->user(), $day, $scan['photo_consent'] ?? null, $at);
                $checkIn->setRelation('staff', $request->user());

                return $answer('checked_in', 'Checked in.', $checkIn);
            } catch (ValidationException) {
                // Checked in already: by another desk, online, or this same scan sent before.
                $existing = $registration->checkIns()->with('staff:id,name')->where('attendance_date', $day)->first();

                return $answer('already', 'Already checked in'.($existing?->staff?->name ? " by {$existing->staff->name}" : '').'.', $existing);
            }
        })->values();

        return response()->json(['data' => $results]);
    }
}
