<?php

namespace App\Actions\Analyses;

use App\Enums\AnalysisStatus;
use App\Enums\AuditAction;
use App\Enums\ParseStatus;
use App\Jobs\RunAnalysis;
use App\Models\AnalysisRun;
use App\Models\JobPosting;
use App\Models\Resume;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Queues a candidate's own analysis of a resume against a job. The caller has already checked
 * that the user may see both. Asking again while one is queued or running returns that one
 * (its `wasRecentlyCreated` is false).
 */
final class RequestAnalysis
{
    public function handle(User $user, Resume $resume, JobPosting $job): AnalysisRun
    {
        if ($resume->parse_status !== ParseStatus::Parsed) {
            throw ValidationException::withMessages([
                'resume_id' => $resume->parse_status === ParseStatus::Failed
                    ? 'This resume couldn’t be read. Try reading it again, or upload a different file.'
                    : 'This resume is still being read. Try again in a moment.',
            ]);
        }

        // Pressing the button twice doesn't queue two identical analyses.
        $inProgress = $user->analysisRuns()
            ->where('resume_id', $resume->id)
            ->where('job_posting_id', $job->id)
            ->whereIn('status', [AnalysisStatus::Queued->value, AnalysisStatus::Running->value])
            ->latest('id')
            ->first();
        if ($inProgress) {
            return $inProgress;
        }

        $run = new AnalysisRun;
        $run->forceFill([
            'user_id' => $user->id,
            'resume_id' => $resume->id,
            'job_posting_id' => $job->id,
            'status' => AnalysisStatus::Queued,
            'resume_filename' => $resume->original_filename,
            'job_title' => Str::limit($job->title, 160, ''),
            'parser_version' => $resume->parser_version,
            'correlation_id' => (string) Str::uuid(),
        ])->save();

        RunAnalysis::dispatch($run->id);
        Audit::record(AuditAction::AnalysisRequested, $run, ['job_id' => $job->id, 'resume_id' => $resume->id], $user);

        return $run;
    }
}
