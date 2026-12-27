<?php

namespace App\Http\Requests\Assessments;

use App\Enums\QuestionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * A question for the bank. Choice questions send their options as text and the indexes of the
 * correct ones; written and code questions may send key points (a marking guide), whose marks
 * must add up to the question's marks. Authorization happens in the controller.
 */
class QuestionRequest extends FormRequest
{
    private const OPTION_IDS = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return self::fieldRules() + [
            // Set when the question started as an AI draft, so that draft is marked as added.
            'draft_id' => ['nullable', 'integer', 'required_with:draft_index'],
            'draft_index' => ['nullable', 'integer', 'min:0', 'max:20', 'required_with:draft_id'],
        ];
    }

    /** @return array{generationId: int, index: int}|null the AI draft this question came from */
    public function draftReference(): ?array
    {
        $data = $this->validated();

        return isset($data['draft_id'], $data['draft_index'])
            ? ['generationId' => (int) $data['draft_id'], 'index' => (int) $data['draft_index']]
            : null;
    }

    public function after(): array
    {
        return [fn (Validator $v) => self::check($v)];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::fieldMessages();
    }

    /**
     * Plain words for the rows of options and key points. Laravel's defaults name the
     * field by its path ("key_points.0.text"), which means nothing to a person.
     *
     * @return array<string, string>
     */
    public static function fieldMessages(): array
    {
        return [
            'options.*.required' => 'Fill in every option, or remove the empty ones.',
            'options.*.max' => 'Keep each option under 500 characters.',
            'options.*.distinct' => 'Two options are the same. Make each one different.',
            'key_points.*.text.required' => 'Write what each key point is about, or remove the empty ones.',
            'key_points.*.text.max' => 'Keep each key point under 300 characters.',
            'key_points.*.marks.required' => 'Give each key point its marks.',
            'key_points.*.marks.numeric' => 'A key point’s marks must be a number.',
            'key_points.*.marks.min' => 'Each key point is worth at least 0.5 marks.',
            'key_points.*.marks.max' => 'A key point can be worth at most 100 marks.',
            'key_points.max' => 'Use at most 10 key points.',
        ];
    }

    /** @return array<string, mixed> */
    public static function fieldRules(): array
    {
        return [
            'type' => ['required', Rule::enum(QuestionType::class)],
            'topic' => ['nullable', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:5000'],
            'marks' => ['required', 'integer', 'min:1', 'max:100'],
            'options' => ['nullable', 'array', 'max:'.count(self::OPTION_IDS)],
            'options.*' => ['required', 'string', 'max:500', 'distinct'],
            'correct' => ['nullable', 'array'],
            'correct.*' => ['integer', 'min:0', 'distinct'],
            'key_points' => ['nullable', 'array', 'max:10'],
            'key_points.*.text' => ['required', 'string', 'max:300'],
            'key_points.*.marks' => ['required', 'numeric', 'min:0.5', 'max:100'],
            'code_language' => ['nullable', 'string', 'max:30'],
        ];
    }

    public static function check(Validator $v): void
    {
        if ($v->errors()->isNotEmpty()) {
            return;
        }
        $data = $v->getData();
        $type = QuestionType::from($data['type']);
        $options = $data['options'] ?? [];
        $correct = $data['correct'] ?? [];

        if ($type->isChoice()) {
            if (count($options) < 2) {
                $v->errors()->add('options', 'Give at least two options.');
            } elseif ($correct === [] || max($correct) >= count($options)) {
                $v->errors()->add('correct', 'Mark the correct option.');
            } elseif ($type === QuestionType::SingleChoice && count($correct) !== 1) {
                $v->errors()->add('correct', 'A single-choice question has exactly one correct option.');
            }

            return;
        }

        $points = $data['key_points'] ?? [];
        if ($points !== []) {
            $sum = array_sum(array_map(fn ($p) => (float) $p['marks'], $points));
            if (abs($sum - (float) $data['marks']) > 0.001) {
                $v->errors()->add('key_points', 'The key points’ marks add up to '.$sum.', but the question is worth '.$data['marks'].'. Make them equal.');
            }
        }
    }

    /**
     * Validates input the way the API does, for questions that come from code (the samples).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> model attributes
     */
    public static function validateInput(array $input): array
    {
        $validator = ValidatorFactory::make($input, self::fieldRules(), self::fieldMessages());
        $validator->after(fn (Validator $v) => self::check($v));
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return self::toAttributes($validator->validated());
    }

    /**
     * The model attributes. (Not attributes(): FormRequest uses that name for field labels.)
     *
     * @return array<string, mixed>
     */
    public function questionAttributes(): array
    {
        return self::toAttributes($this->validated());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toAttributes(array $data): array
    {
        $type = QuestionType::from($data['type']);
        $topic = trim((string) ($data['topic'] ?? ''));
        $attributes = [
            'type' => $type,
            'topic' => $topic === '' ? null : $topic,
            'body' => trim($data['body']),
            'marks' => (int) $data['marks'],
            'options' => null,
            'correct_options' => null,
            'key_points' => null,
            'code_language' => null,
        ];

        if ($type->isChoice()) {
            $options = array_values($data['options']);
            $attributes['options'] = array_map(fn ($text, $i) => ['id' => self::OPTION_IDS[$i], 'text' => trim($text)], $options, array_keys($options));
            $attributes['correct_options'] = array_values(array_map(fn ($i) => self::OPTION_IDS[(int) $i], $data['correct']));

            return $attributes;
        }

        $attributes['key_points'] = array_values(array_map(fn ($p) => [
            'text' => trim($p['text']),
            'marks' => (float) $p['marks'],
        ], $data['key_points'] ?? []));
        if ($type === QuestionType::Code) {
            $language = trim((string) ($data['code_language'] ?? ''));
            $attributes['code_language'] = $language === '' ? null : $language;
        }

        return $attributes;
    }
}
