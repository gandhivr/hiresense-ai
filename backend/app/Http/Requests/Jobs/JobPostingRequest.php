<?php

namespace App\Http\Requests\Jobs;

use App\Enums\LocationType;
use App\Services\Skills\SkillResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Used for recruiter postings and candidate job targets (location fields are optional).
 * Authorization happens in the controllers via JobPostingPolicy.
 */
class JobPostingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $max = config('hiresense.jobs.max_skills_per_type');

        return [
            'title' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'min:50', 'max:20000'],
            'location_type' => ['nullable', Rule::enum(LocationType::class)],
            'location' => ['nullable', 'string', 'max:120'],
            'experience_min_years' => ['nullable', 'integer', 'min:0', 'max:40'],
            // Full replacement semantics: a missing list means "no skills of this type".
            'required_skills' => ['sometimes', 'array', "max:{$max}"],
            'required_skills.*' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'preferred_skills' => ['sometimes', 'array', "max:{$max}"],
            'preferred_skills.*' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
        ];
    }

    public function messages(): array
    {
        return [
            'description.min' => 'Please paste the full job description (at least 50 characters).',
            'required_skills.*.distinct' => 'This skill is listed twice.',
            'preferred_skills.*.distinct' => 'This skill is listed twice.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $keys = fn (string $field) => collect($this->input($field, []))
                ->filter(fn ($s) => is_string($s))
                ->mapWithKeys(fn ($s) => [SkillResolver::key($s) => $s]);

            $overlap = $keys('preferred_skills')->intersectByKeys($keys('required_skills'));
            if ($overlap->isNotEmpty()) {
                $validator->errors()->add(
                    'preferred_skills',
                    'A skill cannot be both required and preferred: '.$overlap->values()->implode(', ').'.'
                );
            }
        }];
    }

    /** @return list<string> */
    public function skills(string $field): array
    {
        return array_values(array_filter($this->validated($field, []), 'is_string'));
    }
}
