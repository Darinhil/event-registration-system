<?php

namespace App\Support;

use App\Models\Registration;
use Illuminate\Support\Str;

/**
 * A registration's gender for reports: 'male', 'female', 'other', or null when none was recorded.
 * Registrations store it in the gender column; older ones may only have the form's answer, which
 * looks like "F: ស្រី/Female", "ស្រី/Female" or "Female". A missing gender is never counted as
 * male or female.
 */
class Gender
{
    /** Form questions that ask for gender. Exact words: "ប្រភេទ" ("type") merely contains "ភេទ". */
    private const QUESTIONS = ['gender', 'sex', 'ភេទ'];

    /** The registration's gender column, else its form answer (needs append_form_values() for that). */
    public static function of(Registration $registration): ?string
    {
        $gender = self::normalize($registration->gender);
        if ($gender !== null) return $gender;

        foreach ((array) ($registration->form_values ?? []) as $label => $answer) {
            $words = array_map('trim', explode('/', mb_strtolower(trim((string) $label))));
            if (array_intersect($words, self::QUESTIONS) !== []) return self::normalize($answer);
        }

        return null;
    }

    public static function normalize(mixed $value): ?string
    {
        $value = mb_strtolower(trim((string) (is_array($value) ? ($value[0] ?? '') : $value)));
        if ($value === '') return null;
        // "F: ស្រី/Female" is read by its code, "ស្រី/Female" by its English word.
        $key = str_contains($value, ':') ? trim(explode(':', $value)[0]) : trim(Str::afterLast($value, '/'));

        return match (true) {
            in_array($key, ['m', 'male', 'ប្រុស'], true) => 'male',
            in_array($key, ['f', 'female', 'ស្រី'], true) => 'female',
            default => 'other',
        };
    }
}
