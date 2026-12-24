<?php

namespace App\Actions\Applications;

use App\Enums\AnalysisStatus;
use App\Enums\ApplicationStage;
use App\Enums\AuditAction;
use App\Enums\JobStatus;
use App\Enums\ParseStatus;
use App\Jobs\RunAnalysis;
use App\Models\AnalysisRun;
use App\Models\Application;
use App\Models\JobPosting;
use App\Models\Resume;
use App\Models\User;
use App\Services\Ai\MatchPayload;
use App\Services\Audit\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A candidate applies to a published job with one of their read resumes. The application keeps
 * its own copy of the PDF and the frozen match request, so the hiring team reads exactly what
 * was sent. The estimate is calculated in the background; applying never waits for the AI service.
 * The caller has already checked that the user may see the job and the resume.
 */
final class SubmitApplication
{
    public function handle(User $user, JobPosting $job, Resume $resume): Application
    {
        if ($job->status !== JobStatus::Published) {
            throw ValidationException::withMessages(['job' => 'This job isn’t accepting applications.']);
        }
        if ($resume->parse_status !== ParseStatus::Parsed) {
            throw ValidationException::withMessages([
                'resume_id' => 'This resume hasn’t been read yet. Choose a resume that shows “Ready”.',
            ]);
        }
        if ($user->applications()->where('job_posting_id', $job->id)->exists()) {
            throw ValidationException::withMessages(['job' => 'You’ve already applied to this job.']);
        }

        $payload = MatchPayload::build($resume->loadMissing(['sections', 'skills']), $job->load('requirements'));

        $disk = Storage::disk(config('hiresense.resumes.disk'));
        if (! $disk->exists($resume->storage_key)) {
            throw ValidationException::withMessages(['resume_id' => 'This resume’s file is no longer available. Upload it again.']);
        }
        $copyKey = "applications/{$user->id}/".Str::uuid()->toString().'.pdf';
        if (! $disk->copy($resume->storage_key, $copyKey)) {
            throw new RuntimeException('Could not copy the resume for the application.');
        }

        try {
            [$application, $run] = DB::transaction(function () use ($job, $resume, $user, $copyKey, $payload) {
                $application = new Application;
                $application->forceFill([
                    'job_posting_id' => $job->id,
                    'user_id' => $user->id,
                    'resume_id' => $resume->id,
                    'stage' => ApplicationStage::Applied,
                    'resume_filename' => $resume->original_filename,
                    'resume_storage_key' => $copyKey,
                    'resume_file_size' => $resume->file_size,
                    'applied_at' => now(),
                    'stage_changed_at' => now(),
                ])->save();
                $application->recordStage(null, ApplicationStage::Applied, $user);

                $run = new AnalysisRun;
                $run->forceFill([
                    'user_id' => $user->id,
                    'resume_id' => null, // the input below is the frozen copy; the resume may change or go
                    'job_posting_id' => $job->id,
                    'application_id' => $application->id,
                    'status' => AnalysisStatus::Queued,
                    'input' => $payload,
                    'resume_filename' => $resume->original_filename,
                    'job_title' => Str::limit($job->title, 160, ''),
                    'parser_version' => $resume->parser_version,
                    'correlation_id' => (string) Str::uuid(),
                ])->save();

                return [$application, $run];
            });
        } catch (UniqueConstraintViolationException) {
            $disk->delete($copyKey); // a second, simultaneous click
            throw ValidationException::withMessages(['job' => 'You’ve already applied to this job.']);
        } catch (\Throwable $e) {
            $disk->delete($copyKey);
            throw $e;
        }

        RunAnalysis::dispatch($run->id);
        Audit::record(AuditAction::ApplicationSubmitted, $application, ['job_id' => $job->id], $user);

        return $application;
    }
}
