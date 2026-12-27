<?php

namespace App\Actions\Assessments;

use App\Enums\AnalysisStatus;
use App\Enums\AuditAction;
use App\Enums\RoundType;
use App\Http\Requests\Assessments\QuestionRequest;
use App\Models\AiGeneration;
use App\Models\AssessmentQuestion;
use App\Models\AssessmentRound;
use App\Models\JobPosting;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A person approves a drafted round: the questions they kept go into the question bank, and the
 * round is added to the job. Either all of it happens or none of it, and only once. Applicants are
 * still invited one by one. The caller has checked access to the job.
 */
final class ApproveRoundDraft
{
    public function __construct(private CreateRound $rounds) {}

    /** @param array{title: string, duration_minutes: int, monitored: bool, camera: bool} $settings */
    public function handle(User $user, JobPosting $job, AiGeneration $generation, array $settings): AssessmentRound
    {
        return DB::transaction(function () use ($user, $job, $generation, $settings) {
            $draft = self::lockOpen($generation);
            $kept = collect($draft->content['questions'])->except($draft->dismissed ?? []);
            if ($kept->isEmpty()) {
                throw ValidationException::withMessages(['draft' => 'Keep at least one question.']);
            }

            $own = AssessmentQuestion::where('organization_id', $job->organization_id)->whereIn('id', $kept->pluck('question_id')->filter())->pluck('id');
            $added = 0;
            $ids = $kept->map(function (array $q) use ($own, $job, $user, &$added) {
                // From the bank. If it was deleted since, what this person read is added again.
                if (isset($q['question_id']) && $own->contains($q['question_id'])) {
                    return $q['question_id'];
                }
                $added++;

                return AssessmentQuestion::addTo($job->organization_id, QuestionRequest::validateInput($q), $user->id, ! isset($q['question_id']), $q['source'] ?? null)->id;
            });

            $type = RoundType::from($draft->content['request']['type']);
            $round = $this->rounds->handle($job, [
                ...$settings,
                'type' => $type,
                'shuffle' => $type !== RoundType::Interview, // an interview has an order
            ], $ids->unique()->values()->all());
            $draft->forceFill(['content' => ['approved_round_id' => $round->id] + $draft->content])->save();
            Audit::record(AuditAction::RoundSaved, $round, ['job_id' => $job->id, 'questions' => $ids->count(), 'new' => true, 'ai_drafted' => $added], $user);

            return $round;
        });
    }

    /** The draft, locked, if it is finished and not used yet. */
    public static function lockOpen(AiGeneration $generation): AiGeneration
    {
        $draft = AiGeneration::whereKey($generation->id)->lockForUpdate()->firstOrFail();
        if (isset($draft->content['approved_round_id'])) {
            throw ValidationException::withMessages(['draft' => 'This round has already been added.']);
        }
        if ($draft->status !== AnalysisStatus::Completed) {
            throw ValidationException::withMessages(['draft' => 'The questions are still being written. Wait until they are all here.']);
        }

        return $draft;
    }
}
