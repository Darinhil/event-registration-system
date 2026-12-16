<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class Event extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'category', 'description', 'starts_at', 'ends_at', 'location', 'location_url', 'capacity', 'branding', 'enabled_fields', 'form_config', 'status', 'check_in_qr_token', 'created_by'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'branding' => 'array', 'enabled_fields' => 'array', 'form_config' => 'array'];
    }

    public function registrations(): HasMany { return $this->hasMany(Registration::class); }
    public function giftHandouts(): HasMany { return $this->hasMany(GiftHandout::class); }

    /** Gift handout settings from the registration form's settings: on or off, the gift's name, and an optional stock (null = no limit). */
    public function gift(): array
    {
        $settings = $this->form_config['settings'] ?? [];
        $stock = $settings['gift_stock'] ?? null;

        return ['enabled' => (bool) ($settings['gift_enabled'] ?? false), 'name' => trim((string) ($settings['gift_name'] ?? '')) ?: 'Gift', 'stock' => is_numeric($stock) && (int) $stock > 0 ? (int) $stock : null];
    }
    public const AFTER_CHECK_IN_TYPES = ['yes_no', 'choice', 'rating', 'text'];

    /**
     * What attendees are asked on their pass after checking in: the organiser's own questions, or the
     * standard photo and gift pair. The gift question is left out while a gift desk records gifts.
     */
    public function afterCheckInQuestions(): array
    {
        $settings = $this->form_config['settings'] ?? [];
        if (! ($settings['ask_after_check_in'] ?? false)) return [];
        $own = $settings['after_check_in_questions'] ?? null;
        $questions = is_array($own) && $own !== [] ? $own : self::standardAfterCheckInQuestions();
        $giftDesk = $this->gift()['enabled'];

        return array_values(array_map(fn (array $question) => [
            'id' => (string) $question['id'],
            'type' => in_array($question['type'] ?? null, self::AFTER_CHECK_IN_TYPES, true) ? $question['type'] : 'yes_no',
            'label' => (string) ($question['label'] ?? ''),
            'label_km' => ($question['label_km'] ?? null) ?: null,
            'options' => ($question['type'] ?? null) === 'choice' ? array_values(array_filter((array) ($question['options'] ?? []), 'strlen')) : [],
            'required' => (bool) ($question['required'] ?? true),
            'maps_to' => in_array($question['maps_to'] ?? null, ['photo_consent', 'gift_received'], true) ? $question['maps_to'] : null,
        ], array_filter($questions, fn ($question) => is_array($question) && ! ($giftDesk && ($question['maps_to'] ?? null) === 'gift_received'))));
    }

    /** The ready-made pair: photos on social media (kept in photo_consent) and the gift (gift_received). */
    public static function standardAfterCheckInQuestions(): array
    {
        return [
            ['id' => 'photo', 'type' => 'yes_no', 'label' => 'Can photos of you at this event be posted on our social media?', 'label_km' => 'តើយើងអាចបង្ហោះរូបថតរបស់អ្នកពីព្រឹត្តិការណ៍នេះ នៅលើបណ្ដាញសង្គមរបស់យើងបានទេ?', 'required' => true, 'maps_to' => 'photo_consent'],
            ['id' => 'gift', 'type' => 'yes_no', 'label' => 'Did you receive your gift?', 'label_km' => 'តើអ្នកបានទទួលអំណោយរបស់អ្នកហើយឬនៅ?', 'required' => true, 'maps_to' => 'gift_received'],
        ];
    }

    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->role === 'admin' ? $query : $query->where('created_by', $user->id);
    }
    public function formFields(): HasMany { return $this->hasMany(FormField::class)->orderBy('sort_order'); }

    /** Registration dates are calendar days at the organisation, whatever time zone the server runs in. */
    public function registrationOpensAt(): ?Carbon
    {
        $start = $this->form_config['settings']['registration_start'] ?? null;

        return $start ? Carbon::parse($start, config('app.business_timezone')) : null;
    }

    public function registrationClosesAt(): ?Carbon
    {
        $end = $this->form_config['settings']['registration_end'] ?? null;

        return $end ? Carbon::parse($end, config('app.business_timezone'))->endOfDay() : null;
    }

    /** Today's date at the organisation, the key daily registrations and check-ins are filed under. */
    public static function today(): string
    {
        return now(config('app.business_timezone'))->toDateString();
    }

    /**
     * The calendar days (Y-m-d, at the organisation) the event runs on. People register for and
     * check in to each day separately. Anything shorter than 24 hours is one day, so an evening
     * that runs past midnight is not a two-day event, and an end at exactly midnight adds no day.
     */
    public function days(): array
    {
        if (! $this->starts_at) return [];
        $timezone = config('app.business_timezone');
        $first = $this->starts_at->copy()->setTimezone($timezone)->startOfDay();
        $last = $this->ends_at && $this->starts_at->diffInHours($this->ends_at) >= 24
            ? $this->ends_at->copy()->setTimezone($timezone)->subSecond()->startOfDay()
            : $first;
        $days = [];
        // Capped so a mistyped end date can't produce thousands of days.
        for ($day = $first->copy(); $day->lte($last) && count($days) < 366; $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }

    public function isMultiDay(): bool
    {
        return count($this->days()) > 1;
    }

    /** "Day 2 (Tue, Dec 2, 2026)" for multi-day events, the plain date otherwise. */
    public function dayLabel(string $date): string
    {
        $formatted = Carbon::parse($date)->format('D, M j, Y');
        $index = array_search($date, $this->days(), true);

        return $this->isMultiDay() && $index !== false ? 'Day '.($index + 1)." ({$formatted})" : $formatted;
    }

    /** 1 for the event's first day, 2 for the second..., or null for a date outside the event. */
    public function dayNumber(string $date): ?int
    {
        $index = array_search($date, $this->days(), true);

        return $index === false ? null : $index + 1;
    }

    /**
     * The day a check-in made now (or at $at, for a scan saved offline) counts for. People register
     * once and check in once per day: that day while the event is on. Before it starts, an early
     * check-in counts for Day 1, as check-in always allowed; once the event is over there is no day
     * left to check in for.
     */
    public function checkInDay(?Carbon $at = null): ?string
    {
        $days = $this->days();
        if ($days === []) return null;
        $today = $at ? $at->copy()->setTimezone(config('app.business_timezone'))->toDateString() : static::today();
        if (in_array($today, $days, true)) return $today;
        if ($today < $days[0]) return $days[0];
        // An event shorter than a day that runs on past midnight is still on its (only) day.
        return $this->ends_at && $this->ends_at->gt($at ?? now()) ? end($days) : null;
    }

    /** The form builder can set a limit below the event's capacity. */
    public function registrationLimit(): int
    {
        return (int) ($this->form_config['settings']['max_participants'] ?? $this->capacity);
    }

    /**
     * Event lists must never read embedded banners: one base64 image can be ~2 MB, and sorting rows that carry
     * them makes MySQL fail with "Out of sort memory" (error 1038) while holding them all exhausts PHP memory.
     * So lists are loaded without `branding`, then this runs one unsorted query that returns linked banners as
     * they are and only a flag for embedded ones, which become a signed link to the banner route (signed because
     * an <img> can't send a token).
     */
    public static function attachBannerLinks(EloquentCollection $events): EloquentCollection
    {
        if ($events->isEmpty()) return $events;
        $inline = "branding like '%\"data:%'";
        $banners = static::query()->whereKey($events->modelKeys())
            ->select(['id', DB::raw("case when {$inline} then 1 else 0 end as has_inline_banner"), DB::raw("case when {$inline} then null else branding end as branding")])
            ->get()
            ->keyBy('id');

        return $events->each(function (Event $event) use ($banners): void {
            $banner = $banners->get($event->getKey());
            $branding = $banner?->branding;
            if ($banner && (int) $banner->has_inline_banner) {
                $branding = [...($branding ?? []), 'image' => URL::signedRoute('events.banner', ['event' => $event->id, 'v' => $event->updated_at?->timestamp])];
            }
            $event->branding = $branding;
        });
    }

    public function checkInQrToken(): string
    {
        if (! $this->check_in_qr_token) {
            $this->forceFill(['check_in_qr_token' => (string) \Illuminate\Support\Str::uuid()])->save();
        }

        return $this->check_in_qr_token;
    }
}
