<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The Activity page for Master Admins: who changed what, newest first, with filters and CSV export. */
class ActivityLogController extends Controller
{
    private const EXPORT_LIMIT = 20000;

    public function index(Request $request): JsonResponse
    {
        $page = $this->filtered($request)->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn (ActivityLog $log) => $this->present($log)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $query = $this->filtered($request)->limit(self::EXPORT_LIMIT);
        ActivityLog::record('activity.exported', null, array_filter($request->only(['person', 'action', 'from', 'to', 'q'])), 'Activity log');

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            // The byte-order mark lets Excel read Khmer names correctly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Time', 'Person', 'Action', 'About', 'Details', 'IP address']);
            foreach ($query->cursor() as $log) {
                fputcsv($out, [
                    $log->created_at->copy()->setTimezone(config('app.business_timezone'))->format('Y-m-d H:i:s'),
                    $log->actor_name ?? 'System',
                    $log->action,
                    $log->subject_label,
                    $this->detailsLine($log->details ?? []),
                    $log->ip,
                ]);
            }
            fclose($out);
        }, 'activity-log-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filtered(Request $request): Builder
    {
        $data = $request->validate([
            'person' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:64', 'regex:/^[a-z_.]+$/'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $zone = config('app.business_timezone');

        return ActivityLog::query()
            // A person's history: what they did, and what was done to their account.
            ->when($data['person'] ?? null, fn (Builder $query, int $id) => $query->where(fn (Builder $q) => $q->where('actor_id', $id)->orWhere(fn (Builder $q) => $q->where('subject_type', 'user')->where('subject_id', $id))))
            // "account." matches every account action; a full name matches one.
            ->when($data['action'] ?? null, fn (Builder $query, string $action) => str_ends_with($action, '.') ? $query->where('action', 'like', $action.'%') : $query->where('action', $action))
            ->when($data['from'] ?? null, fn (Builder $query, string $from) => $query->where('created_at', '>=', Carbon::parse($from, $zone)->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn (Builder $query, string $to) => $query->where('created_at', '<=', Carbon::parse($to, $zone)->endOfDay()->utc()))
            ->when(trim((string) ($data['q'] ?? '')), fn (Builder $query, string $term) => $query->where(fn (Builder $q) => $q->where('subject_label', 'like', "%{$term}%")->orWhere('actor_name', 'like', "%{$term}%")))
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    private function present(ActivityLog $log): array
    {
        return [
            'id' => $log->id,
            'at' => $log->created_at->toIso8601String(),
            'actor' => ['id' => $log->actor_id, 'name' => $log->actor_name],
            'action' => $log->action,
            'subject' => ['type' => $log->subject_type, 'id' => $log->subject_id, 'label' => $log->subject_label],
            'details' => $log->details ?? (object) [],
            'ip' => $log->ip,
        ];
    }

    /** "role: manager → event_admin; event: Green Day" for the CSV. */
    private function detailsLine(array $details): string
    {
        $word = fn ($value) => match (true) {
            $value === null, $value === '' => '—',
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_UNESCAPED_UNICODE),
        };

        return collect($details)->map(fn ($value, string $key) => is_array($value) && array_key_exists('to', $value)
            ? "{$key}: {$word($value['from'] ?? null)} → {$word($value['to'])}"
            : "{$key}: {$word($value)}")->implode('; ');
    }
}
