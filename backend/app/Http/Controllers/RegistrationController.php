<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegistrationRequest;
use App\Http\Resources\RegistrationResource;
use App\Models\Registration;
use App\Services\QRCodeService;
use App\Services\RegistrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RegistrationController extends Controller
{
    public function __construct(private RegistrationService $registrations, private QRCodeService $qr) {}
    public function store(RegistrationRequest $request): JsonResponse { return response()->json(['data' => new RegistrationResource($this->registrations->create($request->user(), $request->validated()))], 201); }
    public function show(Request $request, Registration $registration): RegistrationResource
    {
        $this->authorizeView($request, $registration);

        $registration->load('checkIns', 'event');
        $registration->append_form_values();

        return new RegistrationResource($registration);
    }
    /** After check-in, the attendee answers the event's questions on their pass (its own, or the photo and gift pair). */
    public function answerAfterCheckIn(Request $request, Registration $registration): RegistrationResource
    {
        abort_unless($request->user()->id === $registration->user_id, 403, 'You can only answer for your own registration.');
        $questions = $registration->event?->afterCheckInQuestions() ?? [];
        abort_if($questions === [], 422, 'This event doesn’t ask these questions.');
        if (! $registration->checkIns()->exists()) throw ValidationException::withMessages(['registration' => 'You can answer these once you’ve checked in.']);

        // Answers come as answers[question id]; older pages sent photo_consent and gift_received directly.
        $answers = $request->input('answers');
        if (! is_array($answers)) {
            $answers = collect($questions)->filter(fn (array $question) => $question['maps_to'] && $request->has($question['maps_to']))
                ->mapWithKeys(fn (array $question) => [$question['id'] => $request->input($question['maps_to'])])->all();
        }
        $rules = [];
        $messages = [];
        foreach ($questions as $question) {
            $key = "answers.{$question['id']}";
            $rules[$key] = [$question['required'] ? 'required' : 'nullable', ...match ($question['type']) {
                'yes_no' => ['boolean'],
                'choice' => ['string', Rule::in($question['options'])],
                'rating' => ['integer', 'between:1,5'],
                default => ['string', 'max:1000'],
            }];
            $messages["{$key}.required"] = 'Please answer: '.$question['label'];
            $messages["{$key}.in"] = 'Choose one of the answers for: '.$question['label'];
        }
        $given = Validator::make(['answers' => $answers], $rules, $messages)->validate()['answers'] ?? [];

        $clean = [];
        $columns = [];
        foreach ($questions as $question) {
            $value = $given[$question['id']] ?? null;
            if ($value !== null) $value = match ($question['type']) { 'yes_no' => filter_var($value, FILTER_VALIDATE_BOOLEAN), 'rating' => (int) $value, default => trim((string) $value) };
            if ($question['maps_to']) {
                if ($value !== null) $columns[$question['maps_to']] = $value;
            } else {
                $clean[$question['id']] = $value === '' ? null : $value;
            }
        }
        $registration->update([...$columns, 'after_check_in_answers' => $clean ?: null, 'after_check_in_answered_at' => now()]);

        $registration->load('checkIns', 'event');
        $registration->append_form_values();
        return new RegistrationResource($registration);
    }
    public function update(RegistrationRequest $request, Registration $registration): RegistrationResource
    {
        abort_unless($request->user()->id === $registration->user_id, 403, 'You can only edit your own registration.');
        // Past the deadline gets its own message; every other reason means editing is off.
        if ($registration->event?->registrationClosesAt()?->isPast() && ! $registration->event->ends_at?->isPast()) {
            throw ValidationException::withMessages(['registration' => 'The registration editing deadline has passed.']);
        }
        abort_unless($registration->isEditable(), 403, 'Editing is closed for this registration.');
        if ((int) $request->validated()['event_id'] !== (int) $registration->event_id) {
            abort(403, 'This registration does not belong to that event.');
        }
        return new RegistrationResource($this->registrations->update($registration, $request->validated())->load('checkIns', 'event'));
    }
    public function destroy(Request $request, Registration $registration): JsonResponse
    {
        abort_unless($request->user()->id === $registration->user_id, 403, 'You can only delete your own registration.');
        // Keep attendance history intact: a registration that was used to check in,
        // or whose event is over, is part of the organiser's records.
        abort_if($registration->checkIn()->exists(), 422, 'You have already checked in to this event, so this registration can’t be cancelled.');
        abort_if($registration->event?->ends_at?->isPast(), 422, 'This event has ended, so the registration can’t be cancelled.');

        $registration->delete();

        return response()->json(['message' => 'Registration deleted successfully.']);
    }
    public function qr(Request $request, Registration $registration): JsonResponse
    {
        // The payload carries the qr_token, which is the check-in credential.
        $this->authorizeView($request, $registration);

        return response()->json(['payload' => $this->qr->payload($registration)]);
    }

    /** The attendee who owns the registration, or staff who can view its event. */
    private function authorizeView(Request $request, Registration $registration): void
    {
        $user = $request->user();
        $event = $registration->event;
        abort_unless($user->id === $registration->user_id || ($user->isStaff() && $event && $user->can('view', $event)), 403);
    }
}
