<?php

namespace App\Actions\Assessments;

use App\Models\AssessmentRound;
use App\Models\JobPosting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Adds a round to the end of a job's assessment. The caller has checked access and that the questions are the team's own. */
final class CreateRound
{
    public const MAX_ROUNDS = 6;

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<int>  $questionIds
     */
    public function handle(JobPosting $job, array $settings, array $questionIds): AssessmentRound
    {
        self::ensureRoom($job);

        return DB::transaction(function () use ($job, $settings, $questionIds) {
            $round = new AssessmentRound($settings);
            $round->job_posting_id = $job->id;
            $round->position = (int) $job->rounds()->max('position') + 1;
            $round->save();
            self::syncQuestions($round, $questionIds);

            return $round;
        });
    }

    public static function ensureRoom(JobPosting $job): void
    {
        if ($job->rounds()->count() >= self::MAX_ROUNDS) {
            throw ValidationException::withMessages(['type' => 'A job can have up to '.self::MAX_ROUNDS.' rounds.']);
        }
    }

    /** @param list<int> $ids in the order they are asked */
    public static function syncQuestions(AssessmentRound $round, array $ids): void
    {
        $round->questions()->sync(collect($ids)->mapWithKeys(fn (int $id, int $i) => [$id => ['position' => $i]])->all());
    }
}
