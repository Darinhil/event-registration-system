<?php

namespace App\Http\Controllers;

use App\Http\Requests\AttendeeImportRequest;
use App\Models\Event;
use App\Services\AttendeeImportService;
use Illuminate\Http\JsonResponse;

/** Check an Excel/CSV list of people against an event's registrations (see AttendeeImportService). */
class AttendeeImportController extends Controller
{
    public function __construct(private AttendeeImportService $imports) {}

    /** The import report. Read only: nothing is changed. */
    public function preview(AttendeeImportRequest $request, Event $event): JsonResponse
    {
        return response()->json(['data' => $this->imports->analyze($event, $request->validated('rows'))]);
    }

    /** Check in and/or complete the rows matched with confidence; every other row is left for staff. */
    public function apply(AttendeeImportRequest $request, Event $event): JsonResponse
    {
        $result = $this->imports->apply($event, $request->validated('rows'), $request->user(), $request->validated('check_in_date'), $request->boolean('fill_missing_contact'));

        return response()->json(['data' => $result]);
    }
}
