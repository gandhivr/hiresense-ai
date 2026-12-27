<?php

namespace App\Actions\Assessments;

use App\Actions\Ai\StartAiGeneration;
use App\Enums\AiGenerationKind;
use App\Enums\RoundType;
use App\Models\AiGeneration;
use App\Models\JobPosting;
use App\Models\User;
use App\Services\Assessments\RoundPlan;
use Illuminate\Validation\ValidationException;

/**
 * Starts drafting a whole round for a job (Phase 11): a technical round on the skills it requires,
 * or a written interview on its duties. Nothing about any applicant is used. The draft reaches
 * nobody until a person approves it (ApproveRoundDraft).
 */
final class StartRoundDraft
{
    public const DEFAULT_COUNT = ['technical' => 8, 'interview' => 5];

    public function __construct(private StartAiGeneration $start) {}

    public function handle(User $user, JobPosting $job, RoundType $type, ?int $count = null, ?string $level = null): AiGeneration
    {
        CreateRound::ensureRoom($job);
        $job->loadMissing('requirements.skill');
        $count ??= self::DEFAULT_COUNT[$type->value];
        $plan = $type === RoundType::Interview
            ? ['questions' => [], 'steps' => [['type' => 'interview', 'count' => $count]]]
            : RoundPlan::technical($job, $count);
        if ($plan['steps'] === [] && $plan['questions'] === []) {
            throw ValidationException::withMessages(['job' => 'Add a required skill to this job first, so there is something to ask about.']);
        }

        $earlier = AiGeneration::openRoundDrafts($job->id)->get()->filter(fn (AiGeneration $g) => ($g->content['request']['type'] ?? null) === $type->value);
        $written = $earlier->flatMap(fn (AiGeneration $g) => collect($g->content['questions'] ?? [])->whereNull('question_id'));

        $generation = $this->start->handle(
            $user,
            AiGenerationKind::RoundDraft,
            ['job_posting_id' => $job->id, 'organization_id' => $job->organization_id],
            $job->title,
            [
                'request' => ['type' => $type->value, 'count' => $count, 'level' => $level ?? self::level($job)],
                ...$plan,
                'done' => 0,
                'dropped' => 0,
                // A new draft replaces the one before it, and asks about something else.
                'avoid' => $written->pluck('body')->take(30)->values()->all(),
                'used' => $written->pluck('about.text')->filter()->unique()->take(30)->values()->all(),
            ],
            ['content->request->type' => $type->value],
        );
        if ($generation->wasRecentlyCreated) {
            AiGeneration::whereKey($earlier->pluck('id'))->delete();
        }

        return $generation;
    }

    /** How hard to ask, from the experience the job wants. A person can choose another level. */
    private static function level(JobPosting $job): string
    {
        return match (true) {
            ($job->experience_min_years ?? 0) >= 5 => 'advanced',
            ($job->experience_min_years ?? 0) >= 2 => 'intermediate',
            default => 'basic',
        };
    }
}
