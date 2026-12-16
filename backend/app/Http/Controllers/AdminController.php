<?php

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\FormField;
use App\Models\Registration;
use App\Models\User;
use App\Services\RegistrationService;
use App\Support\Gender;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AdminController extends Controller
{
    public function dashboard(\Illuminate\Http\Request $request): JsonResponse
    {
        $eventIds = Event::visibleTo($request->user())->select('id');
        $registrations = Registration::whereIn('event_id', $eventIds)->count();
        // People check in once per day: a registration counts once however many days it attended.
        $checkIns = Registration::whereIn('event_id', $eventIds)->whereHas('checkIns')->count();
        $users = Registration::whereIn('event_id', $eventIds)->distinct()->count('user_id');

        // Attendance per event per day (Day 1, Day 2...): days that have come, and the rest of any event on now.
        $today = Event::today();
        $events = Event::visibleTo($request->user())->where('status', '!=', 'draft')->whereNotNull('starts_at')->get(['id', 'name', 'starts_at', 'ends_at', 'status']);
        $present = $this->presentByEventDay($events->modelKeys());
        $registered = Registration::whereIn('event_id', $events->modelKeys())->selectRaw('event_id, count(*) as total')->groupBy('event_id')->pluck('total', 'event_id');
        $daily = $events->flatMap(fn (Event $event) => collect($this->eventDays($event, (int) ($registered[$event->id] ?? 0), $present[$event->id] ?? []))
            ->filter(fn (array $day) => $day['date'] <= $today || in_array($today, $event->days(), true))
            ->map(fn (array $day) => ['event_id' => $event->id, 'event_name' => $event->name, ...$day]))
            ->sortByDesc('date')->take(14)->sortBy([['date', 'asc'], ['event_name', 'asc']])->values();
        $todayRows = $daily->where('date', $today);

        return response()->json([
            'users' => $users, 'registrations' => $registrations, 'check_ins' => $checkIns,
            'today' => ['date' => $today, 'registered' => $todayRows->sum('registered'), 'present' => $todayRows->sum('present')],
            'daily' => $daily,
        ]);
    }

    /** Check-ins per event per day: [event_id => [Y-m-d => people checked in]]. */
    private function presentByEventDay(array $eventIds): array
    {
        if ($eventIds === []) return [];
        $present = [];
        CheckIn::query()->join('registrations', 'registrations.id', '=', 'check_ins.registration_id')
            ->whereIn('registrations.event_id', $eventIds)
            ->selectRaw('registrations.event_id as event_id, check_ins.attendance_date as day, count(distinct check_ins.registration_id) as total')
            ->groupBy('registrations.event_id', 'check_ins.attendance_date')
            ->get()
            ->each(function ($row) use (&$present): void {
                if ($row->day) $present[$row->event_id][substr((string) $row->day, 0, 10)] = (int) $row->total;
            });

        return $present;
    }

    /**
     * One row per day of the event: everyone registered is expected every day, so each day has
     * its present count, and the rest are absent once the day is over or not yet checked in before.
     */
    private function eventDays(Event $event, int $registered, array $presentByDate): array
    {
        $today = Event::today();
        $dates = collect($event->days())->merge(array_keys($presentByDate))->unique()->sort()->values();

        return $dates->map(function (string $date) use ($event, $registered, $presentByDate, $today) {
            $present = $presentByDate[$date] ?? 0;
            $missing = max($registered - $present, 0);
            $past = $date < $today;

            return [
                'date' => $date,
                'day_number' => $event->dayNumber($date),
                'label' => $event->dayLabel($date),
                'registered' => $registered,
                'present' => $present,
                'absent' => $past ? $missing : 0,
                'not_yet' => $past ? 0 : $missing,
                'rate' => $registered > 0 ? round($present / $registered * 1000) / 10 : 0.0,
                'is_past' => $past,
                'is_today' => $date === $today,
            ];
        })->all();
    }

    /** A person's status on one day: present, absent once the day is over, otherwise not yet. */
    private function dayStatus(string $date, ?CheckIn $checkIn): string
    {
        return $checkIn ? 'present' : ($date < Event::today() ? 'absent' : 'not_yet');
    }

    /**
     * Recent activity for the topbar bell: new registrations and check-ins on the
     * events this user can see. Read-only; "unread" is tracked by the browser.
     */
    public function notifications(\Illuminate\Http\Request $request): JsonResponse
    {
        $limit = 20;
        $eventIds = Event::visibleTo($request->user())->select('id');
        $name = fn (Registration $registration) => $registration->full_name ?: 'Someone';

        $registrations = Registration::whereIn('event_id', $eventIds)->whereNotNull('event_id')
            ->with('event:id,name')->latest()->latest('id')->limit($limit)
            ->get(['id', 'event_id', 'full_name', 'event_name', 'created_at'])
            ->map(fn (Registration $registration) => [
                'id' => "registration-{$registration->id}",
                'type' => 'registration',
                'title' => "{$name($registration)} registered",
                'event' => $registration->event?->name ?? $registration->event_name,
                'event_id' => $registration->event_id,
                'at' => $registration->created_at?->toIso8601String(),
            ]);

        $checkIns = CheckIn::whereHas('registration', fn ($query) => $query->whereIn('event_id', $eventIds))
            ->with('registration:id,event_id,full_name,event_name', 'registration.event:id,name')
            ->latest('checked_in_at')->latest('id')->limit($limit)->get()
            ->map(fn (CheckIn $checkIn) => [
                'id' => "check-in-{$checkIn->id}",
                'type' => 'check_in',
                'title' => "{$name($checkIn->registration)} checked in",
                'event' => $checkIn->registration->event?->name ?? $checkIn->registration->event_name,
                'event_id' => $checkIn->registration->event_id,
                'at' => ($checkIn->checked_in_at ?? $checkIn->created_at)?->toIso8601String(),
            ]);

        $items = $registrations->concat($checkIns)->sortByDesc('at')->take($limit)->values();

        return response()->json(['data' => $items]);
    }

    /**
     * Per-event report: registrations, check-ins, no-shows and attendance rate.
     * Feeds the admin Reports page and its CSV export.
     */
    public function reports(\Illuminate\Http\Request $request): JsonResponse
    {
        // Only the columns the report uses: banners (up to ~2 MB each) would overflow MySQL's sort buffer here.
        $events = Event::query()
            ->select(['id', 'name', 'location', 'starts_at', 'ends_at', 'status', 'capacity', 'form_config', 'created_by'])
            ->withCount(['registrations', 'registrations as checked_in_count' => fn ($query) => $query->whereHas('checkIns')])
            ->with(['registrations:id,event_id,gender,age,age_group,form_data', 'formFields'])
            ->visibleTo($request->user())
            ->latest('starts_at')
            ->get();
        $present = $this->presentByEventDay($events->modelKeys());

        return response()->json(['data' => $events->map(function (Event $event) use ($present) {
            $demographics = ['gender' => [], 'age' => [], 'nationality' => []];
            foreach ($event->registrations as $registration) {
                // append_form_values() reads the event's archived field labels; without this it reloads the whole event per registration.
                $registration->setRelation('event', $event);
                $registration->append_form_values($event->formFields);
                // Bilingual labels ("ជនជាតិ/Ethnicity") also answer to each language on its own ("ethnicity", "ជនជាតិ").
                $answers = collect();
                foreach ((array) ($registration->form_values ?? []) as $label => $value) {
                    $label = mb_strtolower(trim((string) $label));
                    foreach ([$label, ...array_map('trim', explode('/', $label))] as $key) {
                        if ($key !== '' && ! $answers->has($key)) $answers->put($key, $value);
                    }
                }
                $increment = function (string $group, $value) use (&$demographics): void {
                    $label = trim((string) $value);
                    if ($label !== '') $demographics[$group][$label] = ($demographics[$group][$label] ?? 0) + 1;
                };
                // Same reading as the attendee report: answers like "ស្រី/Female" count as female, not "Other".
                $increment('gender', ['male' => 'M', 'female' => 'F', 'other' => 'Other'][Gender::of($registration)] ?? '');
                $age = $registration->age_group ?: $answers->get('age group');
                if (! $age && $registration->age !== null) $age = $registration->age < 18 ? 'Under 18' : ($registration->age < 30 ? '18–29' : ($registration->age <= 45 ? '30–45' : ($registration->age < 60 ? '46–59' : '60+')));
                $increment('age', $age);
                $increment('nationality', $answers->get('nationality') ?: ($answers->get('ethnicity') ?: ($answers->get('race') ?: $answers->get('ជនជាតិ'))));
            }

            return [
            'id' => $event->id,
            'name' => $event->name,
            'location' => $event->location,
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            'status' => $event->status,
            'capacity' => $event->capacity,
            'registrations' => $event->registrations_count,
            'checked_in' => $event->checked_in_count,
            'not_checked_in' => max($event->registrations_count - $event->checked_in_count, 0),
            // A no-show only exists once the event is over; before that people may still arrive.
            'has_ended' => $this->eventHasEnded($event),
            'no_show' => $this->eventHasEnded($event) ? max($event->registrations_count - $event->checked_in_count, 0) : null,
            'attendance_rate' => $event->registrations_count > 0
                ? round($event->checked_in_count / $event->registrations_count * 1000) / 10
                : 0.0,
            'capacity_used' => $event->capacity > 0
                ? round($event->registrations_count / $event->capacity * 1000) / 10
                : 0.0,
            'demographics' => $demographics,
            // Everyone registers once and checks in once per day: Day 1, Day 2... attendance.
            'days' => $this->eventDays($event, $event->registrations_count, $present[$event->id] ?? []),
            ];
        })]);
    }
    private function eventHasEnded(Event $event): bool
    {
        $end = $event->ends_at ?? $event->starts_at;

        return $end !== null && $end->isPast();
    }

    /**
     * Attendee-level report for one event: every registration with its check-in
     * state, filterable by check-in status and search term. Unpaginated so the
     * Reports page can offer complete CSV downloads per segment.
     *
     * With a date it is that day's attendance (present, absent or not yet for each person);
     * without one it covers every day, with each person's status per day.
     */
    public function eventReportAttendees(\Illuminate\Http\Request $request, Event $event): JsonResponse
    {
        $search = mb_strtolower(trim((string) $request->query('search')));
        $checkIn = (string) $request->query('check_in');
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $request->query('date');

        $formFields = FormField::where('event_id', $event->id)->orderBy('sort_order')->get();
        // The choices of the form's age, gender, ethnicity and disability questions, for the report's filters.
        // Whole words only: "age" is inside "language" and "ភេទ" (gender) inside "ប្រភេទ" (type).
        $demographicOptions = ['age' => [], 'gender' => [], 'ethnicity' => [], 'disability' => []];
        foreach ($formFields as $field) {
            $label = mb_strtolower((string) $field->label);
            $words = preg_split('/[^\p{L}\p{M}]+/u', $label, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $has = fn (array $english) => array_intersect($words, $english) !== [];
            $group = match (true) {
                $has(['age']) || str_contains($label, 'អាយុ') => 'age',
                $has(['gender', 'sex', 'ភេទ']) => 'gender',
                $has(['ethnicity', 'nationality', 'race']) || str_contains($label, 'ជនជាតិ') => 'ethnicity',
                $has(['disability', 'disabilities']) || str_contains($label, 'ពិការ') => 'disability',
                default => null,
            };
            if ($group && $demographicOptions[$group] === []) {
                $demographicOptions[$group] = array_values(array_filter((array) $field->options, fn ($value) => is_string($value) && trim($value) !== ''));
            }
        }
        // Every registration and check-in of the event, matched by registration id. The event totals come from all
        // of them; the search and check-in filters only narrow the list.
        $registrations = $event->registrations()
            ->with(['user:id,name,email,phone', 'checkIns.staff:id,name', 'event:id,form_config'])
            ->latest()
            ->get();
        // The event's days, plus any day someone checked in on outside them (the dates were changed later), so
        // each person's columns and the day totals always count the same check-ins.
        $days = collect($event->days())
            ->merge($registrations->flatMap(fn (Registration $registration) => $registration->checkIns->map(fn (CheckIn $checkIn) => $checkIn->attendanceDay())))
            ->filter()->unique()->sort()->values()->all();

        $attendees = $registrations
            ->map(function (Registration $registration) use ($formFields, $date, $days) {
                $registration->append_form_values($formFields);
                // One check-in per registration per day (a unique index guarantees it); keyed by day all the same.
                $byDay = $registration->checkIns->keyBy(fn (CheckIn $checkIn) => $checkIn->attendanceDay());
                $shown = $date ? $byDay->get($date) : $registration->checkIns->sortByDesc('checked_in_at')->first();
                return [
                    'id' => $registration->id,
                    'registration_code' => $registration->registration_code,
                    'registered_at' => $registration->created_at?->toIso8601String(),
                    'name' => $registration->full_name ?: $registration->user?->name,
                    'email' => $registration->email ?: $registration->user?->email,
                    'phone' => $registration->phone ?: $registration->user?->phone,
                    'gender' => Gender::of($registration),
                    'status' => $registration->status,
                    'checked_in_at' => $shown?->checked_in_at?->toIso8601String(),
                    'checked_in_by' => $shown?->staff?->name,
                    'attendance' => $date ? $this->dayStatus($date, $shown) : null,
                    'days' => collect($days)->mapWithKeys(fn (string $day) => [$day => [
                        'status' => $this->dayStatus($day, $byDay->get($day)),
                        'checked_in_at' => $byDay->get($day)?->checked_in_at?->toIso8601String(),
                        'checked_in_by' => $byDay->get($day)?->staff?->name,
                    ]])->all(),
                    'days_present' => $byDay->keys()->filter()->count(),
                    // Only for the search below; not part of the response.
                    '_search' => mb_strtolower(implode(' ', [$registration->full_name, $registration->email, $registration->phone, $registration->registration_code, $registration->user?->name, $registration->user?->email])),
                    'profile' => array_filter([
                        'gender' => $registration->gender,
                        'age' => $registration->age,
                        'age_group' => $registration->age_group,
                        'disability_type' => $registration->disability_type,
                        'organization' => $registration->organization,
                        'position' => $registration->position,
                        'address' => $registration->address,
                        'emergency_contact' => $registration->emergency_contact_phone
                            ? trim(($registration->emergency_contact_name ? $registration->emergency_contact_name . ' · ' : '') . $registration->emergency_contact_phone)
                            : null,
                    ], fn ($value) => $value !== null && $value !== ''),
                    'form_answers' => (object) ($registration->form_values ?? []),
                ];
            });

        // Whole-event attendance, whatever the filters. A person who attended several days counts once in
        // "attended" and once per day in "check_ins"; a missing gender is counted as neither male nor female.
        $attended = $attendees->where('days_present', '>', 0);
        $attendance = [
            'registered' => $attendees->count(),
            'attended' => $attended->count(),
            'check_ins' => $attendees->sum('days_present'),
            'days' => count($days),
            'male_registered' => $attendees->where('gender', 'male')->count(),
            'female_registered' => $attendees->where('gender', 'female')->count(),
            'other_registered' => $attendees->where('gender', 'other')->count(),
            'unknown_registered' => $attendees->whereNull('gender')->count(),
            'male_attended' => $attended->where('gender', 'male')->count(),
            'female_attended' => $attended->where('gender', 'female')->count(),
        ];
        $presentOn = fn (string $day, ?string $gender = null) => $attendees
            ->filter(fn (array $row) => $row['days'][$day]['status'] === 'present' && ($gender === null || $row['gender'] === $gender))->count();
        $dailyTotals = collect($this->eventDays($event, $attendees->count(), collect($days)->mapWithKeys(fn (string $day) => [$day => $presentOn($day)])->filter()->all()))
            ->map(fn (array $day) => [...$day, 'male_present' => $presentOn($day['date'], 'male'), 'female_present' => $presentOn($day['date'], 'female')])
            ->all();

        $attendees = $attendees
            ->when($checkIn === 'in', fn ($rows) => $rows->filter(fn (array $row) => $date ? ($row['days'][$date]['status'] ?? null) === 'present' : $row['days_present'] > 0))
            ->when($checkIn === 'out', fn ($rows) => $rows->reject(fn (array $row) => $date ? ($row['days'][$date]['status'] ?? null) === 'present' : $row['days_present'] > 0))
            ->when($search !== '', fn ($rows) => $rows->filter(fn (array $row) => str_contains($row['_search'], $search)))
            ->map(fn (array $row) => collect($row)->except('_search')->all());

        return response()->json(['data' => [
            'event' => ['id' => $event->id, 'name' => $event->name, 'is_multi_day' => $event->isMultiDay()],
            'date' => $date,
            'demographic_options' => $demographicOptions,
            'summary' => [
                'total' => $attendees->count(),
                'checked_in' => $attendees->whereNotNull('checked_in_at')->count(),
                'not_checked_in' => $attendees->whereNull('checked_in_at')->count(),
                'absent' => $attendees->where('attendance', 'absent')->count(),
                'not_yet' => $attendees->where('attendance', 'not_yet')->count(),
            ],
            'attendance' => $attendance,
            // Every day of the event, whatever the filters, for the day picker and daily totals.
            'days' => $dailyTotals,
            'attendees' => $attendees->values(),
        ]]);
    }

    public function updateRegistrant(\App\Http\Requests\RegistrationRequest $request, Event $event, Registration $registration, RegistrationService $registrations): JsonResponse
    {
        abort_unless((int) $registration->event_id === (int) $event->id, 404);

        $data = $request->validated();
        abort_unless((int) $data['event_id'] === (int) $event->id, 403, 'This registration does not belong to that event.');
        $registrations->update($registration, $data);
        \App\Models\ActivityLog::record('registrant.updated', $registration, ['event' => $event->name], $registration->full_name ?: $registration->registration_code);

        return response()->json(['message' => 'Registrant updated successfully.']);
    }

    public function deleteRegistrant(Event $event, Registration $registration): JsonResponse
    {
        abort_unless((int) $registration->event_id === (int) $event->id, 404);

        $label = $registration->full_name ?: $registration->registration_code;
        $registration->delete();
        \App\Models\ActivityLog::record('registrant.deleted', $registration, ['event' => $event->name, 'registration_code' => $registration->registration_code], $label);

        return response()->json(['message' => 'Registrant deleted successfully.']);
    }

    public function users(\Illuminate\Http\Request $request)
    {
        $search = trim((string) $request->query('search'));
        $checkIn = (string) $request->query('check_in');
        $eventId = (int) $request->query('event_id');

        $formFields = $eventId > 0
            ? FormField::where('event_id', $eventId)->orderBy('sort_order')->get()
            : collect();

        $visibleEventIds = Event::visibleTo($request->user())->pluck('id');
        if ($eventId > 0 && ! $visibleEventIds->contains($eventId)) abort(403);
        // Every condition looks only at registrations for the events in scope.
        $inScope = fn ($q) => $q->whereIn('event_id', $eventId > 0 ? [$eventId] : $visibleEventIds);
        // Only contact details: organisers must not receive the person's HR record with their attendance.
        $page = User::query()
            ->select(['id', 'name', 'email', 'phone', 'created_at'])
            ->whereHas('registrations', $inScope)
            ->withCount(['registrations' => $inScope])
            ->with(['registrations' => $inScope, 'registrations.checkIn', 'registrations.event:id,form_config'])
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")))
            ->when($checkIn === 'in', fn ($query) => $query->whereHas('registrations', fn ($q) => $inScope($q)->whereHas('checkIn')))
            ->when($checkIn === 'out', fn ($query) => $query->whereHas('registrations', fn ($q) => $inScope($q)->whereDoesntHave('checkIn')))
            // The id breaks ties: accounts created in the same second (an import, a busy morning) could otherwise
            // change order between pages, so the registrant list and its exports would skip or repeat people.
            ->latest()->latest('id')
            ->paginate(min(max((int) $request->query('per_page', 25), 1), 100));
        $page->getCollection()->each(fn (User $user) => $user->registrations->each(function (Registration $registration) use ($formFields): void {
            $registration->append_form_values($formFields);
            $registration->makeHidden('event');
        }));
        // Their record at past events this viewer can see, so repeat no-shows stand out.
        $history = $this->attendanceHistory($page->getCollection()->pluck('id'), $visibleEventIds);
        $page->getCollection()->each(fn (User $user) => $user->setAttribute('attendance_history', $history[$user->id] ?? ['events' => 0, 'missed' => 0]));

        return $page->appends(array_filter([
            'search' => $search,
            'check_in' => $checkIn,
            'event_id' => $eventId > 0 ? $eventId : null,
        ]));
    }
    /** How many of a person's most recent finished events their attendance record looks at. */
    private const ATTENDANCE_HISTORY_EVENTS = 5;

    /**
     * Each person's latest finished events (published or closed, among the given ones): how many
     * they were registered for, and how many they never checked in to.
     *
     * @return array<int, array{events: int, missed: int}>
     */
    private function attendanceHistory(\Illuminate\Support\Collection $userIds, \Illuminate\Support\Collection $eventIds): array
    {
        if ($userIds->isEmpty() || $eventIds->isEmpty()) return [];

        return Registration::query()
            ->select(['registrations.id', 'registrations.user_id'])
            ->join('events', 'events.id', '=', 'registrations.event_id')
            ->whereIn('registrations.user_id', $userIds)
            ->whereIn('registrations.event_id', $eventIds)
            ->where('registrations.status', '!=', 'cancelled')
            ->whereIn('events.status', ['published', 'closed'])
            ->where('events.ends_at', '<', now())
            ->withExists('checkIns as attended')
            ->orderByDesc('events.starts_at')->orderByDesc('registrations.id')
            ->get()
            ->groupBy('user_id')
            ->map(function ($registrations): array {
                $recent = $registrations->take(self::ATTENDANCE_HISTORY_EVENTS);

                return ['events' => $recent->count(), 'missed' => $recent->reject->attended->count()];
            })
            ->all();
    }

    public function checkIns(\Illuminate\Http\Request $request) { return CheckIn::query()->whereHas('registration.event', fn ($q) => $q->visibleTo($request->user()))->with(['registration:id,user_id,event_id,registration_code,full_name,email,phone', 'registration.user:id,name,email,phone', 'staff:id,name,email'])->latest('checked_in_at')->latest('id')->paginate(min(max((int) $request->query('per_page', 25), 1), 100)); }

    /** Check-ins the desk log shows at a time; "Load older" fetches the next ones. */
    private const DESK_LOG_PAGE = 50;

    /**
     * Per-event check-in log + summary for the live check-in desk. Everyone registered is expected
     * every day, so the desk works one day at a time: today while the event is on (the day a
     * check-in counts for), otherwise its last day. "all" shows every day together.
     *
     * Totals are counted by the database and the log comes a page at a time, so the desk stays fast
     * for thousands of attendees. `after_id` returns only check-ins newer than the ones the desk has
     * (its live refresh); `before_at` + `before_id` the page after the oldest one it shows; `full`
     * every check-in of the day, for the export.
     */
    public function eventCheckIns(\Illuminate\Http\Request $request, Event $event): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'date' => ['nullable', 'regex:/^(all|\d{4}-\d{2}-\d{2})$/'],
            'after_id' => ['nullable', 'integer', 'min:0'],
            'before_at' => ['nullable', 'date', 'required_with:before_id'],
            'before_id' => ['nullable', 'integer', 'min:1', 'required_with:before_at'],
            'full' => ['sometimes', 'boolean'],
        ]);
        $days = $event->days();
        $date = $data['date'] ?? null ?: ($event->checkInDay() ?? (end($days) ?: null));
        if ($date === 'all') $date = null;

        $registrations = $event->registrations();
        $checkInsOfDay = fn () => CheckIn::query()->whereIn('registration_id', $event->registrations()->select('id'))->when($date, fn ($query) => $query->where('attendance_date', $date));
        $total = $registrations->count();
        $checkedIn = $checkInsOfDay()->distinct()->count('registration_id');

        $log = $checkInsOfDay()
            ->with(['registration:id,user_id,registration_code,full_name,email,phone,photo_consent,gift_received,after_check_in_answered_at,after_check_in_answers', 'registration.user:id,name,email,phone', 'registration.giftHandout.giver:id,name', 'staff:id,name'])
            ->orderByDesc('checked_in_at')->orderByDesc('id');
        if (isset($data['after_id'])) {
            $log->where('id', '>', $data['after_id']);
        } elseif (isset($data['before_at'])) {
            $at = \Illuminate\Support\Carbon::parse($data['before_at']);
            $log->where(fn ($query) => $query->where('checked_in_at', '<', $at)->orWhere(fn ($same) => $same->where('checked_in_at', $at)->where('id', '<', $data['before_id'])));
        }
        $full = $request->boolean('full');
        $afterQuestions = $event->afterCheckInQuestions();
        $rows = $full ? $log->limit(20000)->get() : $log->limit(self::DESK_LOG_PAGE + 1)->get();
        $hasMore = ! $full && ! isset($data['after_id']) && $rows->count() > self::DESK_LOG_PAGE;

        return response()->json(['data' => [
            'event' => ['id' => $event->id, 'name' => $event->name, 'starts_at' => $event->starts_at?->toIso8601String(), 'location' => $event->location, 'capacity' => $event->capacity, 'check_in_qr_token' => $event->checkInQrToken()],
            'summary' => ['expected' => $total, 'checked_in' => $checkedIn, 'remaining' => max($total - $checkedIn, 0), 'rate' => $total ? round($checkedIn / $total * 1000) / 10 : 0],
            'gifts' => GiftController::summary($event),
            // Answers attendees gave on their pass after checking in, for events that ask.
            'after_check_in' => [
                'enabled' => $afterQuestions !== [],
                'questions' => $afterQuestions,
                'answered' => (clone $registrations)->whereNotNull('after_check_in_answered_at')->count(),
                'photos_yes' => (clone $registrations)->whereNotNull('after_check_in_answered_at')->where('photo_consent', true)->count(),
                'gift_yes' => (clone $registrations)->where('gift_received', true)->count(),
            ],
            'date' => $date,
            'days' => $this->eventDays($event, $total, $this->presentByEventDay([$event->id])[$event->id] ?? []),
            'check_ins' => $rows->take($full ? $rows->count() : self::DESK_LOG_PAGE)->map(fn (CheckIn $checkIn) => $this->presentDeskCheckIn($checkIn, $event, $afterQuestions))->values(),
            'log' => ['total' => $checkInsOfDay()->count(), 'has_more' => $hasMore, 'page_size' => self::DESK_LOG_PAGE],
        ]]);
    }

    private function presentDeskCheckIn(CheckIn $checkIn, Event $event, array $afterQuestions = []): array
    {
        $registration = $checkIn->registration;

        return [
            'id' => $checkIn->id,
            'checked_in_at' => $checkIn->checked_in_at?->toIso8601String(),
            'attendance_date' => $checkIn->attendanceDay(),
            'day_number' => $event->dayNumber((string) $checkIn->attendanceDay()),
            'registration_id' => $registration->id,
            'registration_code' => $registration->registration_code,
            'name' => $registration->full_name ?: $registration->user?->name,
            'email' => $registration->email ?: $registration->user?->email,
            'phone' => $registration->phone ?: $registration->user?->phone,
            'photo_consent' => (bool) $registration->photo_consent,
            'gift_received' => $registration->gift_received,
            'answered_after_check_in' => $registration->after_check_in_answered_at !== null,
            'after_answers' => (object) $registration->afterCheckInAnswers($afterQuestions),
            'gift_given_at' => $registration->giftHandout?->given_at?->toIso8601String(),
            'gift_given_by' => $registration->giftHandout?->giver?->name,
            'checked_in_by' => $checkIn->staff?->name,
        ];
    }

    public function adminAccounts(): JsonResponse
    {
        return response()->json(['data' => User::whereIn('role', User::STAFF_ROLES)->with(['position', 'teamAuthorities.team'])->latest()->get()->map(fn (User $user) => $this->presentAccount($user))]);
    }

    public function createAdminAccount(\Illuminate\Http\Request $request): JsonResponse
    {
        // One account per email however it is typed: "Dara@Example.org" is dara@example.org.
        if (is_string($request->input('email'))) $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                $existing = User::whereRaw('lower(email) = ?', [$value])->first();
                if ($existing) $fail($existing->isStaff() ? 'This email already has an admin account.' : 'This email belongs to an attendee account. Use a different work email.');
            }],
            'phone' => ['nullable', 'string', 'max:30', ...$this->phoneRules()],
            // Staff accounts reach personal and finance records, so a password known from a public leak is refused.
            'password' => ['required', 'string', Password::min(8)->uncompromised()],
            'role' => ['required', Rule::in(User::STAFF_ROLES)],
            'must_change_password' => ['sometimes', 'boolean'],
        ]);
        $user = User::create([...$data, 'name' => trim($data['name']), 'must_change_password' => $data['must_change_password'] ?? true]);
        \App\Models\ActivityLog::record('account.created', $user, ['email' => $user->email, 'role' => $user->role], $user->name);
        return response()->json(['data' => $this->presentAccount($user)], 201);
    }

    public function updateAdminAccount(\Illuminate\Http\Request $request, User $user): JsonResponse
    {
        abort_unless($user->isStaff(), 404);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', ...$this->phoneRules($user)],
            'role' => ['sometimes', 'required', Rule::in(User::STAFF_ROLES)],
            'password' => ['sometimes', 'nullable', 'string', Password::min(8)->uncompromised()],
            'must_change_password' => ['sometimes', 'boolean'],
            'reset_two_factor' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('password', $data) && ! $data['password']) unset($data['password']);
        $resetTwoFactor = (bool) ($data['reset_two_factor'] ?? false);
        unset($data['reset_two_factor']);
        abort_if($resetTwoFactor && $request->user()->is($user), 422, 'You cannot reset your own two-step sign-in.');
        // Only Master Admins reach this route, so blocking self-demotion also guarantees one always remains.
        abort_if(isset($data['role']) && $data['role'] !== $user->role && $request->user()->is($user), 422, 'You cannot change your own role.');
        // Your own password is changed on your profile page, where the current one is asked for.
        abort_if((isset($data['password']) || isset($data['must_change_password'])) && $request->user()->is($user), 422, 'Change your own password from your profile.');
        // A password set by an admin is one the admin knows, so by default the person must replace it.
        if (isset($data['password']) && ! isset($data['must_change_password'])) $data['must_change_password'] = true;
        $user->update($data);
        $changes = \App\Models\ActivityLog::diff($user, ['name', 'phone', 'role']);
        if (isset($changes['role'])) \App\Models\ActivityLog::record('account.role_changed', $user, ['role' => $changes['role']], $user->name);
        if ($rest = array_diff_key($changes, ['role' => true])) \App\Models\ActivityLog::record('account.updated', $user, $rest, $user->name);
        if (isset($data['password'])) \App\Models\ActivityLog::record('account.password_reset', $user, ['must_change_password' => (bool) $data['must_change_password']], $user->name);
        // A reset password must lock out whoever had the old one.
        if (isset($data['password'])) $user->tokens()->delete();
        // A lost phone: they set up their authenticator app again at their next sign-in.
        if ($resetTwoFactor && $user->two_factor_secret) {
            $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
            $user->tokens()->delete();
            \App\Models\ActivityLog::record('account.two_factor_reset', $user, [], $user->name);
        }
        return response()->json(['data' => $this->presentAccount($user->fresh())]);
    }

    /** What the Admin Accounts page needs: no personnel or personal records. */
    private function presentAccount(User $user): array
    {
        return [...$user->only(['id', 'name', 'email', 'phone', 'role', 'must_change_password', 'created_at']), 'two_factor' => $this->twoFactorStatus($user), ...OrganisationController::assignment($user)];
    }

    /** 'on', 'required' (must set it up at next sign-in) or 'off'. */
    private function twoFactorStatus(User $user): string
    {
        return $user->hasTwoFactor() ? 'on' : ($user->requiresTwoFactor() ? 'required' : 'off');
    }

    /** A phone number in the same shape sign-up accepts, used by no other account however it is written. */
    private function phoneRules(?User $ignore = null): array
    {
        return ['regex:/^[+]?[0-9][0-9\s().-]{7,24}$/', function (string $attribute, mixed $value, \Closure $fail) use ($ignore): void {
            $taken = User::where('phone_normalized', \App\Support\Identity::phone($value))->when($ignore, fn ($query) => $query->whereKeyNot($ignore->id))->exists();
            if ($taken) $fail('Another account already uses this phone number.');
        }];
    }

    public function deleteAdminAccount(\Illuminate\Http\Request $request, User $user): JsonResponse
    {
        abort_unless($user->isStaff(), 404);
        abort_if($request->user()->is($user), 422, 'You cannot delete your own account.');
        $user->tokens()->delete();
        $user->delete();
        \App\Models\ActivityLog::record('account.deleted', $user, ['email' => $user->email, 'role' => $user->role], $user->name);
        return response()->json(['message' => 'Admin account deleted.']);
    }
}
