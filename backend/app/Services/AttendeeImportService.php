<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Support\Identity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reconciles a list of people (an Excel/CSV export, a paper sign-in sheet) with an event's
 * registrations, so organisers can see who is registered, who is missing, who is registered twice
 * and whose registration can't be checked in.
 *
 * Matching is by phone number first, with name and email as verification; a registration code in the
 * list is the strongest match. analyze() never changes anything. apply() re-runs the analysis and only
 * acts on rows matched to exactly one registration with confidence: it can file a check-in for an
 * event day and fill in contact details the registration is missing. It never overwrites a value,
 * never deletes, and never creates users or registrations; uncertain rows are left for staff.
 */
class AttendeeImportService
{
    public const MAX_ROWS = 2000;

    public const STATUSES = ['matched', 'issue', 'duplicate', 'review', 'not_found', 'invalid'];

    private const CLOSED_STATUSES = ['cancelled', 'canceled', 'rejected', 'void'];

    public function __construct(private CheckInService $checkIns, private RegistrationService $registrations) {}

    /**
     * @param  array<int, array{row?: int, full_name?: ?string, phone?: ?string, email?: ?string, registration_code?: ?string}>  $rows
     */
    public function analyze(Event $event, array $rows): array
    {
        // Keyed once: re-keying every registration per row made a 2000-row file take over a minute.
        $registrations = $event->registrations()->with(['user:id,name,email,phone,phone_normalized', 'checkIns'])->get()->keyBy('id');
        $index = $this->index($registrations);
        $checkInDay = $event->status === 'cancelled' ? null : $event->checkInDay();

        $results = [];
        foreach (array_values($rows) as $position => $row) {
            $results[] = $this->matchRow($row, $position, $event, $registrations, $index, $checkInDay);
        }
        $this->flagRepeatedRows($results);
        $this->explainUnmatched($event, $results);

        return [
            'summary' => collect(self::STATUSES)->mapWithKeys(fn ($status) => [$status => 0])
                ->merge(collect($results)->countBy('status'))->put('total', count($results))->all(),
            'check_in_day' => $checkInDay,
            'days' => collect($event->days())->map(fn ($date) => ['date' => $date, 'day_number' => $event->dayNumber($date), 'label' => $event->dayLabel($date)])->all(),
            'rows' => $results,
        ];
    }

    /**
     * Act on the rows that analyze() matches with confidence. $day files a check-in for that event
     * day (skipped where one exists); $fillMissing copies the list's phone/email onto a registration
     * that has none. Registrations missing a code or QR token get one so they can be checked in.
     */
    public function apply(Event $event, array $rows, User $staff, ?string $day, bool $fillMissing): array
    {
        if ($day !== null) {
            if ($event->status === 'cancelled') throw ValidationException::withMessages(['check_in_date' => 'This event was cancelled, so check-in is closed.']);
            if (! in_array($day, $event->days(), true)) throw ValidationException::withMessages(['check_in_date' => 'Choose one of the event’s days.']);
            if ($day > Event::today()) throw ValidationException::withMessages(['check_in_date' => 'Check-ins can’t be recorded for a day that hasn’t happened yet.']);
        }

        $analysis = $this->analyze($event, $rows);
        $outcomes = [];
        foreach ($analysis['rows'] as $result) {
            if (! $result['can_apply']) continue;
            $outcomes[] = DB::transaction(fn () => $this->applyRow($event, $result, $staff, $day, $fillMissing));
        }
        $outcomes = collect($outcomes);

        return [
            'summary' => [
                'applied' => $outcomes->count(),
                'checked_in' => $outcomes->where('checked_in', true)->count(),
                'already_checked_in' => $outcomes->where('already_checked_in', true)->count(),
                'updated' => $outcomes->filter(fn ($outcome) => $outcome['updated'] !== [])->count(),
                'skipped' => count($analysis['rows']) - $outcomes->count(),
            ],
            'rows' => $outcomes->values()->all(),
        ];
    }

    private function applyRow(Event $event, array $result, User $staff, ?string $day, bool $fillMissing): array
    {
        $registration = Registration::whereKey($result['registration']['id'])->lockForUpdate()->firstOrFail();
        $registration->setRelation('event', $event);
        $input = $result['input'];
        $updated = [];

        if (! $registration->registration_code) $updated['registration_code'] = $this->registrations->nextRegistrationCode($event);
        if (! $registration->qr_token) $updated['qr_token'] = (string) Str::uuid();
        if ($fillMissing) {
            if (! $registration->phone && ! $registration->telephone && $input['phone']) $updated['phone'] = $input['phone'];
            if (! $registration->email && Identity::email($input['email'])) $updated['email'] = Identity::email($input['email']);
        }
        if ($updated !== []) $registration->forceFill($updated)->save();

        $checkedIn = false;
        $alreadyCheckedIn = false;
        if ($day !== null) {
            try {
                $this->checkIns->recordCheckIn($registration, $staff, $day);
                $checkedIn = true;
            } catch (ValidationException) {
                $alreadyCheckedIn = true;
            }
        }

        return [
            'row' => $result['row'],
            'registration_id' => $registration->id,
            'registration_code' => $registration->registration_code,
            'full_name' => $registration->full_name,
            'updated' => array_keys($updated),
            'checked_in' => $checkedIn,
            'already_checked_in' => $alreadyCheckedIn,
        ];
    }

    /** Lookups by code, phone and email; a registration is also reachable through its account's phone and email. */
    private function index(Collection $registrations): array
    {
        $index = ['code' => [], 'phone' => [], 'email' => [], 'tokens' => [], 'name_keys' => []];
        foreach ($registrations as $registration) {
            if ($registration->registration_code) $index['code'][Str::upper($registration->registration_code)] = $registration->id;
            if ($tokens = Identity::nameTokens($registration->full_name ?: $registration->user?->name)) {
                $index['tokens'][$registration->id] = $tokens;
                foreach ($this->nameKeys($tokens) as $key) $index['name_keys'][$key][] = $registration->id;
            }
            foreach (array_unique(array_filter([$registration->phone_normalized, Identity::phone($registration->telephone), $registration->user?->phone_normalized])) as $phone) {
                $index['phone'][$phone][] = $registration->id;
            }
            foreach (array_unique(array_filter([Identity::email($registration->email), Identity::email($registration->user?->email)])) as $email) {
                $index['email'][$email][] = $registration->id;
            }
        }

        return $index;
    }

    /** @param  Collection<int, Registration>  $byId  the event's registrations keyed by id */
    private function matchRow(array $row, int $position, Event $event, Collection $byId, array $index, ?string $checkInDay): array
    {
        $input = [
            'full_name' => $this->text($row['full_name'] ?? null),
            'phone' => $this->text($row['phone'] ?? null),
            'email' => $this->text($row['email'] ?? null),
            'registration_code' => $this->text($row['registration_code'] ?? null),
        ];
        $result = ['row' => (int) ($row['row'] ?? $position + 2), 'input' => $input, 'status' => 'not_found', 'reasons' => [], 'warnings' => [], 'registration' => null, 'candidates' => [], 'can_apply' => false];

        // Validate before matching: a value that isn't a phone number or email is not used to match.
        $phone = Identity::phone($input['phone']);
        $email = Identity::email($input['email']);
        if ($input['phone'] && ! $phone) $result['warnings'][] = "“{$input['phone']}” is not a valid phone number, so it was not used.";
        if ($input['email'] && ! $email) $result['warnings'][] = "“{$input['email']}” is not a valid email address, so it was not used.";
        if (! $input['full_name'] && ! $phone && ! $email && ! $input['registration_code']) {
            return [...$result, 'status' => 'invalid', 'reasons' => ['The row has no name, valid phone number, email or registration code to match on.']];
        }
        $result['keys'] = ['phone' => $phone, 'email' => $email, 'name' => implode(' ', Identity::nameTokens($input['full_name']))];

        // Every registration that shares something with the row, and what it shares.
        $candidates = [];
        $code = $input['registration_code'] ? Str::upper($input['registration_code']) : null;
        if ($code && isset($index['code'][$code])) $candidates[$index['code'][$code]]['code'] = true;
        foreach ($phone ? ($index['phone'][$phone] ?? []) : [] as $id) $candidates[$id]['phone'] = true;
        foreach ($email ? ($index['email'][$email] ?? []) : [] as $id) $candidates[$id]['email'] = true;
        if ($tokens = Identity::nameTokens($input['full_name'])) {
            // The full comparison is slow, so only names sharing a word or their first letters are compared.
            $ids = array_unique(array_merge(...array_map(fn ($key) => $index['name_keys'][$key] ?? [], $this->nameKeys($tokens))));
            foreach ($ids as $id) {
                if (Identity::tokenSimilarity($tokens, $index['tokens'][$id], Identity::SAME_NAME) >= Identity::SAME_NAME) $candidates[$id]['name_only'] = true;
            }
        }
        if ($code && ! isset($index['code'][$code])) $result['warnings'][] = "Registration code {$input['registration_code']} does not exist for this event.";

        $strong = [];
        $weak = [];
        foreach ($candidates as $id => $shared) {
            $registration = $byId[$id];
            $similarity = $input['full_name'] ? Identity::nameSimilarity($input['full_name'], $registration->full_name ?: $registration->user?->name) : null;
            $contact = ! empty($shared['phone']) || ! empty($shared['email']);
            $nameAgrees = $similarity === null || $similarity >= Identity::SAME_NAME;
            $isStrong = (! empty($shared['code']) && ($contact || $similarity === null || $similarity >= Identity::SIMILAR_NAME))
                || (! empty($shared['phone']) && ! empty($shared['email']))
                || ($contact && $nameAgrees);
            $candidate = [...$this->summarize($registration, $checkInDay), 'matched_on' => array_keys(array_filter([
                'registration_code' => ! empty($shared['code']), 'phone' => ! empty($shared['phone']), 'email' => ! empty($shared['email']),
                'name' => $similarity !== null && $similarity >= Identity::SAME_NAME,
            ])), 'name_similarity' => $similarity === null ? null : round($similarity, 2)];
            $isStrong ? $strong[] = $candidate : $weak[] = $candidate;
        }

        // Several different people behind one phone number or email (a family), and no name to tell them apart.
        $samePerson = collect($strong)->every(fn ($c) => Identity::nameSimilarity($c['full_name'], $strong[0]['full_name']) >= Identity::SAME_NAME);
        if (count($strong) > 1 && ! $samePerson) {
            return [...$result, 'status' => 'review', 'candidates' => $strong,
                'reasons' => ['This phone number or email belongs to '.count($strong).' different registrations ('.implode(', ', array_map(fn ($c) => $c['full_name'] ?: $c['registration_code'], $strong)).'). Add the name to tell them apart.']];
        }
        if (count($strong) > 1) {
            return [...$result, 'status' => 'duplicate', 'candidates' => $strong,
                'reasons' => ['This person is registered '.count($strong).' times for this event ('.implode(', ', array_map(fn ($c) => $c['registration_code'] ?: "#{$c['id']}", $strong)).'). Keep one registration and check in with it.']];
        }
        if (count($strong) === 1) {
            return $this->describeMatch([...$result, 'registration' => $strong[0], 'candidates' => $weak], $byId[$strong[0]['id']], $event, $checkInDay, $phone, $email);
        }
        if ($weak !== []) {
            return [...$result, 'status' => 'review', 'candidates' => $weak, 'reasons' => array_map(fn ($c) => $this->whyUncertain($c, $input), $weak)];
        }

        return [...$result, 'reasons' => ['No registration for this event matches this name, phone number or email.']];
    }

    /** A confident match: clean, or a registration that has a problem checking in. */
    private function describeMatch(array $result, Registration $registration, Event $event, ?string $checkInDay, ?string $phone, ?string $email): array
    {
        $blockers = [];
        $issues = [];
        if ($event->status === 'cancelled') $blockers[] = 'The event was cancelled, so check-in is closed.';
        elseif (! $checkInDay) $blockers[] = $event->starts_at ? 'The event has ended, so check-in is closed.' : 'The event has no dates, so there is no day to check in for.';
        if (in_array(Str::lower((string) $registration->status), self::CLOSED_STATUSES, true)) $blockers[] = "The registration is {$registration->status}, so it can’t be checked in.";
        if (! $registration->registration_code) $issues[] = 'The registration has no registration code, so the desk can’t look it up by code. Applying gives it one.';
        if (! $registration->qr_token) $issues[] = 'The registration has no QR token, so its pass can’t be scanned. Applying gives it one.';

        // The root cause of most failed self check-ins: the registration belongs to an account the
        // person no longer signs in with (often the same phone number written another way).
        $account = $registration->user;
        if ($account && $this->isSomeoneElsesAccount($account, $registration, $phone, $email)) {
            $issues[] = 'It was registered from someone else’s account (“'.($account->email ?: $account->phone).'”, '.$account->name.'). Self check-in only finds it when that account is signed in, so check this person in at the desk.';
        }

        $registrationPhone = $registration->phone_normalized ?? Identity::phone($registration->telephone);
        if ($phone && $registrationPhone && $registrationPhone !== $phone && $account?->phone_normalized !== $phone) $result['warnings'][] = "The registration has a different phone number ({$registration->phone}).";
        if ($email && $registration->email && Identity::email($registration->email) !== $email && Identity::email($account?->email) !== $email) $result['warnings'][] = "The registration has a different email ({$registration->email}).";

        return [...$result,
            'status' => $blockers !== [] || $issues !== [] ? 'issue' : 'matched',
            'reasons' => [...$blockers, ...$issues],
            'can_apply' => $blockers === [],
        ];
    }

    /**
     * Whether the registration was made from an account that isn't this person's (a parent, a
     * colleague, an old account). Phone and email are compared where both the list and the account
     * have one; when they share neither (the list has a phone, the account only an email) the
     * account's name decides, so a person's own email account is not reported.
     */
    private function isSomeoneElsesAccount(User $account, Registration $registration, ?string $phone, ?string $email): bool
    {
        $accountEmail = Identity::email($account->email);
        $compared = array_filter([
            'phone' => $phone && $account->phone_normalized ? $account->phone_normalized === $phone : null,
            'email' => $email && $accountEmail ? $accountEmail === $email : null,
        ], fn ($same) => $same !== null);
        if ($compared !== []) return ! in_array(true, $compared, true);

        // An account named "Dara" for the registration "Sok Dara" is the same person's.
        $accountName = Identity::nameTokens($account->name);
        $registeredName = Identity::nameTokens($registration->full_name);
        if ($accountName === [] || $registeredName === [] || array_diff($accountName, $registeredName) === []) return false;

        return Identity::tokenSimilarity($accountName, $registeredName) < Identity::SIMILAR_NAME;
    }

    private function whyUncertain(array $candidate, array $input): string
    {
        $who = ($candidate['full_name'] ?: 'Unnamed').' ('.($candidate['registration_code'] ?: "#{$candidate['id']}").')';
        $on = array_diff($candidate['matched_on'], ['name']);

        return match (true) {
            in_array('registration_code', $on, true) => "The registration code belongs to {$who}, but the name is different.",
            $on !== [] => 'The '.implode(' and ', str_replace('_', ' ', $on))." matches {$who}, but the name is different. It may be a family member sharing a phone or email.",
            default => "The name is similar to {$who}, but the phone number and email don’t match".($input['phone'] || $input['email'] ? '.' : ' (the list has no phone or email to confirm it).'),
        };
    }

    /**
     * Rows that are the same person as an earlier row: matched to the same registration, or (when
     * unmatched) sharing a phone number or email with it.
     */
    private function flagRepeatedRows(array &$results): void
    {
        $seen = [];
        foreach ($results as &$result) {
            if ($result['status'] === 'invalid') continue;
            $keys = array_filter([
                $result['registration'] ? 'registration:'.$result['registration']['id'] : null,
                ! $result['registration'] && $result['keys']['phone'] ? 'phone:'.$result['keys']['phone'].'|'.$result['keys']['name'] : null,
                ! $result['registration'] && $result['keys']['email'] ? 'email:'.$result['keys']['email'] : null,
            ]);
            $earlier = collect($keys)->map(fn ($key) => $seen[$key] ?? null)->filter()->first();
            if ($earlier) {
                $result['status'] = 'duplicate';
                $result['duplicate_of_row'] = $earlier;
                $result['can_apply'] = false;
                $result['reasons'] = ["Same person as row {$earlier} in this file."];
                continue;
            }
            foreach ($keys as $key) $seen[$key] = $result['row'];
        }
        unset($result);
        foreach ($results as &$result) unset($result['keys']);
    }

    /** For people not registered: do they have an account, or a registration for another event? */
    private function explainUnmatched(Event $event, array &$results): void
    {
        $unmatched = array_keys(array_filter($results, fn ($result) => $result['status'] === 'not_found'));
        if ($unmatched === []) return;

        $phones = array_filter(array_map(fn ($i) => Identity::phone($results[$i]['input']['phone']), $unmatched));
        $emails = array_filter(array_map(fn ($i) => Identity::email($results[$i]['input']['email']), $unmatched));
        if ($phones === [] && $emails === []) return;

        $users = User::query()->where(fn ($q) => $q->whereIn('phone_normalized', $phones ?: ['-'])->orWhereIn(DB::raw('lower(email)'), $emails ?: ['-']))
            ->get(['id', 'name', 'email', 'phone', 'phone_normalized']);
        $elsewhere = Registration::query()->where('event_id', '!=', $event->id)
            ->where(fn ($q) => $q->whereIn('phone_normalized', $phones ?: ['-'])->orWhereIn(DB::raw('lower(email)'), $emails ?: ['-']))
            ->get(['id', 'event_name', 'phone_normalized', 'email']);

        foreach ($unmatched as $i) {
            $phone = Identity::phone($results[$i]['input']['phone']);
            $email = Identity::email($results[$i]['input']['email']);
            $same = fn ($item) => ($phone && $item->phone_normalized === $phone) || ($email && Identity::email($item->email) === $email);
            $accounts = $users->filter($same);
            $events = $elsewhere->filter($same)->pluck('event_name')->unique()->filter();
            if ($accounts->isNotEmpty()) $results[$i]['reasons'][] = 'They have an account ('.$accounts->map(fn ($user) => $user->email ?: $user->phone)->implode(', ').') but no registration for this event.';
            if ($events->isNotEmpty()) $results[$i]['reasons'][] = 'They are registered for: '.$events->implode(', ').'.';
        }
    }

    /** What staff need to recognise a registration and its check-in state. */
    private function summarize(Registration $registration, ?string $checkInDay): array
    {
        $days = $registration->checkIns->map(fn ($checkIn) => $checkIn->attendanceDay())->filter()->sort()->values()->all();

        return [
            'id' => $registration->id,
            'registration_code' => $registration->registration_code,
            'full_name' => $registration->full_name ?: $registration->user?->name,
            'phone' => $registration->phone ?: $registration->telephone,
            'email' => $registration->email,
            'status' => $registration->status,
            'account' => $registration->user ? ($registration->user->email ?: $registration->user->phone ?: $registration->user->name) : null,
            'checked_in_days' => $days,
            'checked_in_today' => $checkInDay !== null && in_array($checkInDay, $days, true),
        ];
    }

    /** A name's words plus the start of its letters run together (so "Sokdara" meets "Sok Dara"). */
    private function nameKeys(array $tokens): array
    {
        $sorted = $tokens;
        sort($sorted);

        return array_unique([...$tokens, '^'.mb_substr(implode('', $tokens), 0, 3), '^'.mb_substr(implode('', $sorted), 0, 3)]);
    }

    private function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : Str::limit($value, 255, '');
    }
}
