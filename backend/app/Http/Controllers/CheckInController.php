<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckInRequest;
use App\Http\Requests\CheckInPreviewRequest;
use App\Http\Resources\RegistrationResource;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Support\Identity;
use Illuminate\Validation\ValidationException;
use App\Services\CheckInService;
use Illuminate\Http\Request;

class CheckInController extends Controller
{
    public function __construct(private CheckInService $checkIns) {}
    public function lookup(Request $request): RegistrationResource
    {
        $data = $request->validate(['credential' => ['required_without:qr_token', 'nullable', 'string', 'max:2048'], 'qr_token' => ['nullable', 'uuid']]);
        $registration = $this->checkIns->findRegistration($data['credential'] ?? $data['qr_token'], $request->user());
        $registration->append_form_values();
        return new RegistrationResource($registration);
    }

    public function store(CheckInRequest $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validated();
        $photoConsent = array_key_exists('photo_consent', $data) && $data['photo_consent'] !== null
            ? $request->boolean('photo_consent')
            : null;
        try { $checkIn = $this->checkIns->checkIn($request->string('credential')->toString(), $request->user(), $request->input('entrance_token'), $photoConsent); }
        catch (ValidationException $exception) { if ($request->filled('qr_token')) throw ValidationException::withMessages(['qr_token' => $exception->getMessage()]); throw $exception; }
        return response()->json(['message' => 'Checked in successfully.', 'check_in' => $checkIn], 201);
    }

    public function preview(CheckInPreviewRequest $request): RegistrationResource
    {
        $user = $request->user();
        $registration = null;
        if ($request->filled('qr_token')) $registration = Registration::where('qr_token', $request->input('qr_token'))->first();
        elseif ($request->filled('event_id')) $registration = $user->registrations()->where('event_id', $request->integer('event_id'))->first();
        elseif ($request->filled('entrance_token')) {
            $event = Event::where('check_in_qr_token', $request->input('entrance_token'))->first();
            $registration = $event ? $user->registrations()->where('event_id', $event->id)->first() : null;
            // A valid entrance QR with no registration on this account is not a bad QR code: say so, and
            // point people who registered from another account (e.g. another phone format) to the desk.
            // The event comes back too, so the page can offer to register for it there and then.
            if ($event && ! $registration) abort(response()->json([
                'message' => $this->registeredElsewhere($event, $user)
                    ? 'You’re not registered for this event on this account, but someone with your phone number or email is. Sign in with the account you registered with, or ask the check-in desk to check you in.'
                    : 'You’re not registered for this event.',
                'event' => ['id' => $event->id, 'name' => $event->name, 'can_register' => app(\App\Services\RegistrationService::class)->closedReason($event) === null],
            ], 404));
        }
        if (! $registration) {
            if ($request->filled('event_id') && ! $user->registrations()->where('event_id', $request->integer('event_id'))->exists()) abort(404);
            throw ValidationException::withMessages(['qr_token' => 'Registration not found.']);
        }
        $canView = $registration->user_id === $user->id || ($user->isStaff() && $registration->event && $user->can('view', $registration->event));
        abort_unless($canView, 403);
        $registration->load('event')->append_form_values();
        return new RegistrationResource($registration);
    }

    public function search(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['event_id' => ['required', 'integer', 'exists:events,id'], 'query' => ['required', 'string', 'max:100']]);
        $event = Event::findOrFail($data['event_id']);
        abort_unless($request->user()->can('view', $event), 403);
        $query = trim($data['query']);
        // Phone numbers match however they are written: "012 345 678", "+855 12345678" and "12345678" are one number.
        $digits = preg_replace('/\D/', '', $query);
        $phone = preg_match('/\p{L}/u', $query) ? null : (Identity::phone($query) ?? (strlen($digits) >= 3 ? $digits : null));
        // Every word of the name, in any order: "Dara Sok" finds "Sok Dara".
        $words = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
        $matches = $event->registrations()->where(fn ($q) => $q->where('registration_code', 'like', "%{$query}%")->orWhere('email', 'like', "%{$query}%")
            ->orWhere(fn ($name) => collect($words)->each(fn ($word) => $name->where('full_name', 'like', "%{$word}%")))
            ->when($phone, fn ($q) => $q->orWhere('phone_normalized', 'like', "%{$phone}%")->orWhereRaw("REPLACE(REPLACE(COALESCE(telephone, ''), ' ', ''), '-', '') like ?", ["%{$digits}%"])))
            ->with(['event', 'checkIns'])->limit(10)->get();
        if ($matches->count() === 1) { $registration = $matches->first()->append_form_values(); return response()->json(['data' => ['registration' => (new RegistrationResource($registration))->resolve(), 'suggestions' => []]]); }
        // qr_token lets the desk open a registration that has no registration code.
        if ($matches->count() > 1) return response()->json(['data' => ['registration' => null, 'suggestions' => $matches->map(fn ($item) => ['id' => $item->id, 'full_name' => $item->full_name, 'registration_code' => $item->registration_code, 'qr_token' => $item->qr_token, 'email' => $item->email, 'phone' => $item->phone ?: $item->telephone, 'checked_in_at' => $item->currentCheckIn()?->checked_in_at?->toIso8601String()])]]);
        throw ValidationException::withMessages(['query' => 'No registration found for that search.']);
    }

    private function registeredElsewhere(Event $event, User $user): bool
    {
        $phone = Identity::phone($user->phone);
        $email = Identity::email($user->email);
        if (! $phone && ! $email) return false;

        return $event->registrations()->where(fn ($q) => $q
            ->when($phone, fn ($q) => $q->orWhere('phone_normalized', $phone))
            ->when($email, fn ($q) => $q->orWhereRaw('lower(email) = ?', [$email])))
            ->exists();
    }
}
