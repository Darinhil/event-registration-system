<?php

use App\Models\Event;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * People register once per event and check in once per day of it: a check-in records the day it
 * counts for (attendance_date), so the same registration can have a Day 1 and a Day 2 check-in.
 * Existing check-ins are filed under the day they happened (an early one under Day 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('check_ins', 'attendance_date')) {
            Schema::table('check_ins', function (Blueprint $table): void {
                $table->date('attendance_date')->nullable()->after('registration_id');
            });
        }

        $timezone = config('app.business_timezone');
        $events = [];
        DB::table('check_ins')
            ->join('registrations', 'registrations.id', '=', 'check_ins.registration_id')
            ->select(['check_ins.id', 'check_ins.checked_in_at', 'registrations.event_id'])
            ->whereNull('check_ins.attendance_date')
            ->orderBy('check_ins.id')
            ->chunk(500, function ($rows) use ($timezone, &$events): void {
                foreach ($rows as $row) {
                    $day = Carbon::parse($row->checked_in_at, config('app.timezone'))->setTimezone($timezone)->toDateString();
                    $days = $events[$row->event_id] ??= (Event::find($row->event_id)?->days() ?? []);
                    if ($days !== [] && ! in_array($day, $days, true)) $day = $day < $days[0] ? $days[0] : end($days);
                    DB::table('check_ins')->where('id', $row->id)->update(['attendance_date' => $day]);
                }
            });

        $this->mergeDailyRegistrations();

        // One check-in per registration per day. The new index is added first: MySQL needs an
        // index on registration_id for its foreign key while the old one is dropped.
        if (! Schema::hasIndex('check_ins', ['registration_id', 'attendance_date'], 'unique')) {
            Schema::table('check_ins', fn (Blueprint $table) => $table->unique(['registration_id', 'attendance_date']));
        }
        if (! Schema::hasIndex('check_ins', 'check_ins_attendance_date_index')) {
            Schema::table('check_ins', fn (Blueprint $table) => $table->index('attendance_date'));
        }
        // Index names can differ between databases that were created from equivalent schemas.
        foreach (Schema::getIndexes('check_ins') as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === ['registration_id']) {
                Schema::table('check_ins', fn (Blueprint $table) => $table->dropUnique($index['name']));
            }
        }

        // An earlier, uncommitted version of this feature put a day on registrations. Registration
        // is once per event, so that column goes if a database has it.
        if (Schema::hasColumn('registrations', 'attendance_date')) {
            foreach (['registrations_event_id_attendance_date_index', 'registrations_user_id_event_id_attendance_date_index'] as $index) {
                if (Schema::hasIndex('registrations', $index)) {
                    Schema::table('registrations', fn (Blueprint $table) => $table->dropIndex($index));
                }
            }
            Schema::table('registrations', fn (Blueprint $table) => $table->dropColumn('attendance_date'));
        }
    }

    /**
     * The earlier version registered people once per day. Where the same account and email has
     * several registrations for one event, keep the first (and its QR code), move the others'
     * check-ins onto it, one per day, and remove the extra registrations.
     */
    private function mergeDailyRegistrations(): void
    {
        if (! Schema::hasColumn('registrations', 'attendance_date')) return;

        $person = "lower(coalesce(email, ''))";
        $duplicates = DB::table('registrations')->whereNotNull('event_id')
            ->select(['event_id', 'user_id', DB::raw("{$person} as person")])
            ->groupBy('event_id', 'user_id', DB::raw($person))
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($duplicates as $group) {
            $ids = DB::table('registrations')->where('event_id', $group->event_id)->where('user_id', $group->user_id)
                ->whereRaw("{$person} = ?", [$group->person])
                ->orderBy('attendance_date')->orderBy('id')->pluck('id');
            $keep = $ids->shift();
            foreach (DB::table('check_ins')->whereIn('registration_id', $ids)->orderBy('checked_in_at')->get() as $checkIn) {
                $taken = DB::table('check_ins')->where('registration_id', $keep)->where('attendance_date', $checkIn->attendance_date)->exists();
                $taken
                    ? DB::table('check_ins')->where('id', $checkIn->id)->delete()
                    : DB::table('check_ins')->where('id', $checkIn->id)->update(['registration_id' => $keep]);
            }
            DB::table('registrations')->whereIn('id', $ids)->delete();
        }
    }

    public function down(): void
    {
        // Back to one check-in per registration: keep each registration's first one.
        // Fetched first: MySQL can't delete from a table it is also selecting from.
        $keep = DB::table('check_ins')->selectRaw('min(id) as id')->groupBy('registration_id')->pluck('id');
        DB::table('check_ins')->whereNotIn('id', $keep)->delete();

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->unique('registration_id');
        });
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropUnique(['registration_id', 'attendance_date']);
            $table->dropIndex(['attendance_date']);
            $table->dropColumn('attendance_date');
        });
    }
};
