<?php

namespace App\Http\Requests\Assessments;

use App\Enums\RoundType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An assessment round: its settings and the questions it draws from (full replacement: the
 * list sent is the pool). Authorization and the check that the questions are in the team's own
 * bank happen in the controller.
 */
class RoundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(RoundType::class)],
            'title' => ['required', 'string', 'max:120'],
            'instructions' => ['nullable', 'string', 'max:3000'],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:240'],
            'question_count' => ['nullable', 'integer', 'min:1', 'max:200'],
            'shuffle' => ['sometimes', 'boolean'],
            'pass_mark' => ['nullable', 'integer', 'min:1', 'max:100'],
            'monitored' => ['sometimes', 'boolean'],
            'camera' => ['sometimes', 'boolean'], // only with monitoring
            'question_ids' => ['present', 'array', 'max:200'],
            'question_ids.*' => ['integer', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            'duration_minutes.min' => 'Give at least 5 minutes.',
            'duration_minutes.max' => 'A round can last up to 4 hours (240 minutes).',
        ];
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $data = $this->validated();

        return [
            'type' => $data['type'],
            'title' => trim($data['title']),
            'instructions' => ($i = trim((string) ($data['instructions'] ?? ''))) === '' ? null : $i,
            'duration_minutes' => (int) $data['duration_minutes'],
            'question_count' => $data['question_count'] ?? null,
            'shuffle' => (bool) ($data['shuffle'] ?? true),
            'pass_mark' => $data['pass_mark'] ?? null,
            'monitored' => (bool) ($data['monitored'] ?? false),
            'camera' => ($data['monitored'] ?? false) && ($data['camera'] ?? false),
        ];
    }

    /** @return list<int> */
    public function questionIds(): array
    {
        return array_values(array_map('intval', $this->validated('question_ids', [])));
    }
}
