<?php

namespace App\Http\Requests;

use App\Services\AttendeeImportService;
use Illuminate\Foundation\Http\FormRequest;

/** Rows read from an uploaded Excel/CSV file: one person per row, every value optional. */
class AttendeeImportRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.AttendeeImportService::MAX_ROWS],
            'rows.*' => ['array'],
            'rows.*.row' => ['nullable', 'integer', 'min:1'],
            'rows.*.full_name' => ['nullable', 'string', 'max:255'],
            'rows.*.phone' => ['nullable', 'string', 'max:64'],
            'rows.*.email' => ['nullable', 'string', 'max:255'],
            'rows.*.registration_code' => ['nullable', 'string', 'max:100'],
            'check_in_date' => ['nullable', 'date_format:Y-m-d'],
            'fill_missing_contact' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['rows.max' => 'A file can have at most '.AttendeeImportService::MAX_ROWS.' people. Split it into smaller files.'];
    }
}
