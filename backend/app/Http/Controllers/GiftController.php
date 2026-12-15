<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\GiftHandout;
use App\Models\Registration;
use App\Services\CheckInService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The gift desk: staff scan a checked-in attendee's pass and hand over the event's gift,
 * once per registration. The record (who, when) replaces asking attendees if they got one.
 */
class GiftController extends Controller
{
    public function __construct(private CheckInService $checkIns) {}

    public function give(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'string', 'max:2048']]);
        $gift = $event->gift();
        abort_unless($gift['enabled'], 422, 'This event doesn’t give gifts. Turn it on in the registration form’s settings.');

        $registration = $this->checkIns->findRegistration($data['credential'], $request->user());
        $refuse = fn (string $message) => ValidationException::withMessages(['credential' => $message]);
        if ($registration->event_id !== $event->id) throw $refuse('This pass is for '.($registration->event?->name ?: 'another event').', not this one.');
        if (in_array(strtolower((string) $registration->status), ['cancelled', 'canceled', 'rejected', 'void'], true)) throw $refuse('This registration is cancelled, so no gift can be given.');
        if ($registration->checkIns->isEmpty()) throw $refuse('Check this person in first. Gifts go to people who checked in.');
        if ($given = $registration->giftHandout()->with('giver:id,name')->first()) throw $refuse($this->alreadyGiven($given));
        if ($gift['stock'] !== null && $event->giftHandouts()->count() >= $gift['stock']) throw $refuse("All {$gift['stock']} gifts have been given out.");

        try {
            $handout = $registration->giftHandout()->create(['event_id' => $event->id, 'given_by' => $request->user()->id, 'given_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            // Another desk handed it over a moment ago.
            throw $refuse($this->alreadyGiven($registration->giftHandout()->with('giver:id,name')->first()));
        }
        $handout->setRelation('giver', $request->user());
        \App\Models\ActivityLog::record('gift.given', $registration, ['event' => $event->name, 'gift' => $gift['name']], $registration->full_name ?: $registration->registration_code);

        return response()->json(['message' => 'Gift given.', 'data' => $handout->present(), 'summary' => $this->summary($event)], 201);
    }

    public function undo(Request $request, Event $event, Registration $registration): JsonResponse
    {
        abort_unless($registration->event_id === $event->id, 404);
        $handout = $registration->giftHandout;
        abort_unless($handout, 404, 'No gift was recorded for this person.');
        abort_unless($handout->canBeUndoneBy($request->user()), 403, 'A gift can only be undone within '.GiftHandout::UNDO_MINUTES.' minutes. Ask a Master Admin.');
        $handout->delete();
        \App\Models\ActivityLog::record('gift.undone', $registration, ['event' => $event->name, 'given_at' => $handout->given_at->toIso8601String()], $registration->full_name ?: $registration->registration_code);

        return response()->json(['message' => 'Gift undone.', 'summary' => $this->summary($event)]);
    }

    /** Totals for the desk: how many were given and how many are left when there is a stock. */
    public static function summary(Event $event): array
    {
        $gift = $event->gift();
        $given = $gift['enabled'] ? $event->giftHandouts()->count() : 0;

        return [...$gift, 'given' => $given, 'left' => $gift['stock'] === null ? null : max($gift['stock'] - $given, 0)];
    }

    private function alreadyGiven(?GiftHandout $handout): string
    {
        if (! $handout) return 'This person already received a gift.';
        $at = $handout->given_at->copy()->setTimezone(config('app.business_timezone'))->format('g:i A');

        return "Already received at {$at}".($handout->giver?->name ? ", given by {$handout->giver->name}" : '').'.';
    }
}
