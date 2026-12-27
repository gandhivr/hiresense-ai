<?php

namespace App\Services\Assessments;

use App\Enums\QuestionType;
use App\Enums\RequirementType;
use App\Models\AssessmentQuestion;
use App\Models\JobPosting;
use App\Models\JobRequirement;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a drafted technical round is made of, decided by code: which of the job's skills it covers,
 * how many questions of each kind, which ones the team's question bank already has, and what is
 * left for a model to write. Needs the job's requirements with their skills.
 */
final class RoundPlan
{
    public const MIN_QUESTIONS = 4;

    public const MAX_QUESTIONS = 12;

    private const MAX_TOPICS = 5;

    /** Questions asked of the model at once: few enough for a small local model to finish in time. */
    private const STEP_SIZE = 3;

    /** In the taxonomy these are languages, but nobody is given a task to write in them first. */
    private const MARKUP = ['HTML', 'CSS'];

    /**
     * The skills to ask about: what the job requires, in its order, technical skills before
     * practices such as Agile and skills the taxonomy doesn't know.
     *
     * @return Collection<int, array{name: string, category: string|null}>
     */
    public static function topics(JobPosting $job): Collection
    {
        $of = fn (RequirementType $type) => $job->requirements
            ->where('requirement_type', $type)
            ->map(fn (JobRequirement $r) => [
                'name' => Str::limit($r->skill?->canonical_name ?? $r->raw_text, 80, ''),
                'category' => $r->skill?->category,
            ]);
        $required = $of(RequirementType::Required);

        return ($required->count() >= 3 ? $required : $required->concat($of(RequirementType::Preferred)))
            ->unique(fn (array $t) => mb_strtolower($t['name']))
            ->sortBy(fn (array $t) => match ($t['category']) {
                null => 2,
                'practice' => 1,
                default => 0,
            })
            ->take(self::MAX_TOPICS)
            ->values();
    }

    /**
     * @return array{questions: list<array<string, mixed>>, steps: list<array<string, mixed>>}
     */
    public static function technical(JobPosting $job, int $count): array
    {
        $topics = self::topics($job);
        if ($topics->isEmpty()) {
            return ['questions' => [], 'steps' => []];
        }

        $questions = $steps = $taken = [];
        foreach (self::spread($topics, $count) as [$type, $topic, $wanted]) {
            $own = self::fromBank($job, $topic['name'], $type, $wanted, $taken);
            foreach ($own as $question) {
                $taken[] = $question->id;
                $questions[] = self::asDraft($question);
            }
            for ($left = $wanted - $own->count(); $left > 0; $left -= self::STEP_SIZE) {
                $steps[] = [
                    'type' => $type->value,
                    'topic' => $topic['name'],
                    'count' => min($left, self::STEP_SIZE),
                    'code_language' => $type === QuestionType::Code ? Str::limit($topic['name'], 30, '') : null,
                ];
            }
        }

        return ['questions' => $questions, 'steps' => $steps];
    }

    /**
     * Mostly choice questions, which mark themselves; a quarter short answers; one code task if the
     * job asks for a programming language. Each kind goes on with the skill the last one stopped at.
     *
     * @param  Collection<int, array{name: string, category: string|null}>  $topics
     * @return list<array{0: QuestionType, 1: array{name: string, category: string|null}, 2: int}>
     */
    private static function spread(Collection $topics, int $count): array
    {
        $language = $topics->first(fn (array $t) => $t['category'] === 'language' && ! in_array($t['name'], self::MARKUP, true));
        $code = $language && $count >= self::MIN_QUESTIONS ? 1 : 0;
        $short = intdiv($count, 4);

        $wanted = [];
        $next = 0;
        foreach ([[QuestionType::SingleChoice, $count - $code - $short], [QuestionType::ShortText, $short]] as [$type, $n]) {
            for ($i = 0; $i < $n; $i++, $next++) {
                $key = $type->value.'|'.($next % $topics->count());
                $wanted[$key] ??= [$type, $topics[$next % $topics->count()], 0];
                $wanted[$key][2]++;
            }
        }
        if ($code) {
            $wanted['code'] = [QuestionType::Code, $language, 1];
        }

        return array_values($wanted);
    }

    /**
     * Questions the team already has on this topic, the least used first, and none this job asks already.
     *
     * @param  list<int>  $taken
     * @return Collection<int, AssessmentQuestion>
     */
    private static function fromBank(JobPosting $job, string $topic, QuestionType $type, int $wanted, array $taken): Collection
    {
        return AssessmentQuestion::where('organization_id', $job->organization_id)
            ->where('topic', $topic)
            ->whereIn('type', $type->isChoice() ? [QuestionType::SingleChoice, QuestionType::MultipleChoice] : [$type])
            ->whereNotIn('id', $taken)
            ->whereDoesntHave('rounds', fn ($q) => $q->where('job_posting_id', $job->id))
            ->withCount('rounds')
            ->orderBy('rounds_count')
            ->orderBy('id')
            ->limit($wanted)
            ->get();
    }

    /** @return array<string, mixed> a bank question in the shape drafts have, with the id it is known by */
    private static function asDraft(AssessmentQuestion $q): array
    {
        $options = $q->options ?? [];

        return [
            'question_id' => $q->id,
            'type' => $q->type->value,
            'topic' => $q->topic,
            'body' => $q->body,
            'marks' => $q->marks,
            'options' => $q->type->isChoice() ? array_column($options, 'text') : null,
            'correct' => $q->type->isChoice() ? array_values(array_keys(array_intersect(array_column($options, 'id'), $q->correct_options ?? []))) : null,
            'key_points' => $q->type->isChoice() ? null : ($q->key_points ?? []),
            'code_language' => $q->code_language,
            'about' => null,
            'reason' => null,
            'checked' => null,
            'source' => $q->source,
        ];
    }
}
