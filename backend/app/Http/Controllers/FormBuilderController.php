<?php

namespace App\Http\Controllers;

use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Dedicated endpoints for the visual Form Builder.
 *
 * The builder owns the whole registration form of an event:
 *  - GET    /admin/events/{event}/form-builder  -> full config (fields + settings + stats)
 *  - PUT    /admin/events/{event}/form-builder  -> save draft (fields + settings)
 *  - PATCH  /admin/events/{event}/form-builder/publish -> publish + registration link
 */
class FormBuilderController extends Controller
{
    /** Field types allowed by the builder, mapped to storage type strings. */
    public const TYPES = [
        'text', 'textarea', 'email', 'phone', 'number', 'date', 'time',
        'select', 'radio', 'checkbox', 'yesno', 'file', 'url', 'address', 'country', 'heading', 'autocomplete',
    ];

    public function show(Request $request, Event $event): JsonResponse
    {
        $fields = $event->formFields()->get(['id', 'label', 'description', 'placeholder', 'type', 'required', 'options', 'settings', 'sort_order'])
            ->map(fn ($field) => $this->presentField($field));

        return response()->json([
            'data' => [
                'event' => [
                    'id' => $event->id,
                    'name' => $event->name,
                    'status' => $event->status,
                    'capacity' => $event->capacity,
                    'registrations' => $event->registrations()->count(),
                ],
                'form_title' => $event->form_config['form_title'] ?? 'Event Registration Form',
                'form_description' => $event->form_config['form_description'] ?? 'Register for this event by completing the form below.',
                'config' => $event->form_config ?: $this->defaultConfig(),
                'fields' => $fields,
                'registration_link' => $event->status === 'published' ? $this->registrationLink($event) : null,
            ],
        ]);
    }

    /**
     * The attendee-facing shape of the form: everything the public registration
     * page needs to render the form exactly as configured in the builder.
     */
    public function publicPayload(Event $event): array
    {
        $config = $event->form_config ?: [];
        $defaults = $this->defaultConfig();

        $steps = $config['steps'] ?? [];
        if (! is_array($steps) || $steps === [] || array_values($steps) !== $steps) {
            $steps = [['id' => 's0', 'name' => 'Step 1']];
        }

        return [
            'form_title' => $config['form_title'] ?? $defaults['form_title'],
            'form_description' => $config['form_description'] ?? $defaults['form_description'],
            'steps' => array_values($steps),
            'settings' => array_merge($defaults['settings'], (array) ($config['settings'] ?? [])),
            'fields' => $event->formFields()->get(['id', 'label', 'description', 'placeholder', 'type', 'required', 'options', 'settings', 'sort_order'])
                ->map(fn ($field) => $this->presentField($field, true))
                ->values(),
        ];
    }

    public function update(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'form_title' => ['nullable', 'string', 'max:150'],
            'form_description' => ['nullable', 'string', 'max:1000'],
            'config' => ['nullable', 'array'],
            'config.steps' => ['nullable', 'array'],
            // Every setting has a rule: Laravel keeps only the parts of `config` it validated, so a setting
            // without one would be dropped silently (the Settings tab lost all its changes before this list).
            'config.settings' => ['sometimes', 'array'],
            'config.settings.registration_start' => ['nullable', 'date_format:Y-m-d'],
            'config.settings.registration_end' => ['nullable', 'date_format:Y-m-d'],
            'config.settings.allow_user_edit' => ['sometimes', 'boolean'],
            'config.settings.max_participants' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'config.settings.one_per_account' => ['sometimes', 'boolean'],
            'config.settings.success_message' => ['nullable', 'string', 'max:500'],
            'config.settings.show_privacy_policy' => ['sometimes', 'boolean'],
            'config.settings.require_agreement' => ['sometimes', 'boolean'],
            'config.settings.terms_url' => ['nullable', 'url', 'max:500'],
            'config.settings.ask_after_check_in' => ['sometimes', 'boolean'],
            'config.settings.gift_enabled' => ['sometimes', 'boolean'],
            'config.settings.after_check_in_questions' => ['nullable', 'array', 'max:10'],
            'config.settings.after_check_in_questions.*.id' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/', 'distinct'],
            'config.settings.after_check_in_questions.*.type' => ['required', Rule::in(Event::AFTER_CHECK_IN_TYPES)],
            'config.settings.after_check_in_questions.*.label' => ['required', 'string', 'max:200'],
            'config.settings.after_check_in_questions.*.label_km' => ['nullable', 'string', 'max:200'],
            'config.settings.after_check_in_questions.*.options' => ['nullable', 'array', 'max:12'],
            'config.settings.after_check_in_questions.*.options.*' => ['string', 'max:80'],
            'config.settings.after_check_in_questions.*.required' => ['boolean'],
            'config.settings.after_check_in_questions.*.maps_to' => ['nullable', Rule::in(['photo_consent', 'gift_received'])],
            'config.settings.gift_name' => ['nullable', 'string', 'max:80'],
            'config.settings.gift_stock' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'config.steps.*.id' => ['required', 'string', 'max:50'],
            'config.steps.*.name' => ['required', 'string', 'max:80'],
            'fields' => ['present', 'array'],
            'fields.*.id' => ['nullable'],
            'fields.*.label' => ['required', 'string', 'max:150'],
            'fields.*.description' => ['nullable', 'string', 'max:300'],
            'fields.*.placeholder' => ['nullable', 'string', 'max:150'],
            'fields.*.type' => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            'fields.*.required' => ['boolean'],
            'fields.*.options' => ['nullable', 'array', 'max:100'],
            'fields.*.options.*' => ['string', 'max:150'],
            'fields.*.settings' => ['nullable', 'array'],
        ]);

        DB::transaction(function () use ($event, $data): void {
            $config = $event->form_config ?: $this->defaultConfig();
            $config['form_title'] = $data['form_title'] ?? $config['form_title'] ?? 'Event Registration Form';
            $config['form_description'] = $data['form_description'] ?? $config['form_description'] ?? '';
            $config['settings'] = array_merge($config['settings'] ?? [], $data['config']['settings'] ?? []);
            if (array_key_exists('steps', $data['config'] ?? [])) $config['steps'] = $data['config']['steps'];
            $config['updated_at'] = now()->toIso8601String();
            $event->update(['form_config' => $config]);

            // Update fields in place so existing registrations keep their answers.
            app(\App\Services\FormFieldSync::class)->sync($event, $data['fields']);
        });

        return $this->show($request, $event);
    }

    public function publish(Request $request, Event $event): JsonResponse
    {
        // Closing and cancelling are final; drafts need the details the event page depends on.
        abort_if(in_array($event->status, ['closed', 'cancelled'], true), 422, "This event is {$event->status}, so it can’t be published again.");
        abort_unless($event->starts_at && $event->ends_at && $event->location && $event->capacity, 422, 'Add the event’s dates, location and capacity before publishing.');
        if (! $event->formFields()->exists()) {
            abort(422, 'Add at least one field before publishing.');
        }

        $event->update(['status' => 'published']);

        return response()->json([
            'data' => [
                'status' => 'published',
                'registration_link' => $this->registrationLink($event),
            ],
        ]);
    }

    private function registrationLink(Event $event): string
    {
        // Prefer an explicitly configured frontend origin, then the request's
        // Origin header (set by the SPA), and finally the backend URL.
        $origin = config('app.frontend_url')
            ?: request()->header('origin')
            ?: rtrim(config('app.url'), '/');

        return rtrim($origin, '/')."/events/{$event->id}";
    }

    private function defaultConfig(): array
    {
        return [
            'form_title' => 'Event Registration Form',
            'form_description' => 'Register for this event by completing the form below.',
            'settings' => [
                'registration_start' => null,
                'registration_end' => null,
                'allow_user_edit' => true,
                'max_participants' => null,
                'one_per_account' => true,
                'success_message' => 'Thank you! Your registration has been received.',
                'show_privacy_policy' => false,
                'require_agreement' => false,
                'terms_url' => null,
                'ask_after_check_in' => false,
                'gift_enabled' => false,
                'gift_name' => null,
                'gift_stock' => null,
            ],
        ];
    }

    private function presentField($field, bool $bilingual = false): array
    {
        $label = $field->label;
        $placeholder = $field->placeholder;
        $type = $field->type;
        $options = $field->options ?? [];
        if ($bilingual && in_array($type, ['radio', 'select'], true) && preg_match('/(?:gender|age|ភេទ|អាយុ)/iu', $field->label)) {
            $type = 'select';
        }
        // Ethnicity choice questions without options get the standard ones; a free-text Ethnicity question stays text,
        // so attendees see exactly what the organiser built.
        if ($bilingual && in_array($type, ['radio', 'select'], true) && preg_match('/(?:ethnicity|ជនជាតិ)/iu', $field->label)) {
            $type = 'select';
            if ($options === []) {
                $options = [
                    'ខ្មែរ/Khmer people',
                    'ជនជាតិភាគតិច/Ethnic minorities',
                    'ជនជាតិដើមភាគតិច/Indigenous peoples',
                ];
            }
        }
        if ($bilingual) {
            $label = [
                'Name' => 'ឈ្មោះពេញ/Full Name',
                'ឈ្មោះ/Name' => 'ឈ្មោះពេញ/Full Name',
                'Full Name' => 'ឈ្មោះពេញ/Full Name',
                'Email' => 'អ៊ីមែល/Email',
                'Email Address' => 'អាសយដ្ឋានអ៊ីមែល/Email Address',
                'Gender' => 'ភេទ/Gender',
                'Age' => 'អាយុ/Age',
                'Disability' => 'ពិការភាព/Disability',
                'Ethnicity' => 'ជនជាតិ/Ethnicity',
                'Institution' => 'ស្ថាប័ន/Institution',
                'Business Entity' => 'អង្គភាពអាជីវកម្ម/Business Entity',
                'Position' => 'មុខតំណែង/Position',
                'TEL' => 'លេខទូរស័ព្ទ/Phone',
                'Phone Number' => 'លេខទូរស័ព្ទ/Phone Number',
                'Photo request and use' => 'ការអនុញ្ញាតប្រើប្រាស់រូបថត/Photo consent',
            ][$field->label] ?? $field->label;
            if (in_array($field->label, ['Name', 'ឈ្មោះ/Name', 'Full Name', 'ឈ្មោះពេញ/Full Name'], true)) {
                $placeholder = 'បញ្ចូលឈ្មោះពេញ/Enter full name';
            }
        }
        return [
            'id' => $field->id,
            'label' => $label,
            'description' => $field->description,
            'placeholder' => $placeholder,
            'type' => $type,
            'required' => (bool) $field->required,
            'options' => $options,
            'settings' => $field->settings ?? [],
            'sort_order' => $field->sort_order,
        ];
    }
}
