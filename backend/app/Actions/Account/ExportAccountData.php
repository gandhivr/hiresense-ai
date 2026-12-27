<?php

namespace App\Actions\Account;

use App\Enums\AttemptStatus;
use App\Enums\Role;
use App\Models\AiGeneration;
use App\Models\AnalysisRun;
use App\Models\ApplicationNote;
use App\Models\AssessmentAttempt;
use App\Models\AssessmentEvent;
use App\Models\AuditLog;
use App\Models\JobPosting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * "Download my data": a zip with everything HireSense stores for an account, as JSON, plus the
 * resume files. What other people wrote about someone (a hiring team's notes and summaries)
 * stays with them; README.txt in the zip says so.
 */
final class ExportAccountData
{
    public const FORMAT = 'hiresense-export-1';

    /** @return array{path: string, filename: string} a temporary file; the caller deletes it */
    public function handle(User $user): array
    {
        $files = []; // name in the zip => storage key
        $data = [
            'format' => self::FORMAT,
            'exported_at' => now()->toIso8601String(),
            'account' => $this->account($user),
        ] + match ($user->role) {
            Role::Candidate => $this->candidate($user, $files),
            Role::Recruiter => $this->recruiter($user),
            Role::Admin => [],
        } + ['activity' => $this->activity($user)];

        $disk = Storage::disk(config('hiresense.resumes.disk'));
        $dir = storage_path('app/tmp');
        File::ensureDirectoryExists($dir);
        $path = $dir.'/export-'.Str::uuid().'.zip';

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the export file.');
        }
        $missing = [];
        foreach ($files as $name => $key) {
            // addFile reads the file when the zip is written, so large files never sit in memory.
            $disk->exists($key) ? $zip->addFile($disk->path($key), $name) : $missing[] = $name;
        }
        $zip->addFromString('hiresense-data.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $zip->addFromString('README.txt', $this->readme($user, $missing));
        if (! $zip->close()) {
            File::delete($path);
            throw new RuntimeException('Could not write the export file.');
        }

        return ['path' => $path, 'filename' => 'hiresense-data-'.now()->format('Y-m-d').'.zip'];
    }

    /** @return array<string, mixed> */
    private function account(User $user): array
    {
        $profile = $user->isCandidate() ? $user->candidateProfile : null;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'status' => $user->status,
            'email_confirmed_at' => self::date($user->email_verified_at),
            'created_at' => self::date($user->created_at),
            'profile' => $profile?->only(['headline', 'location', 'summary']),
        ];
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, mixed>
     */
    private function candidate(User $user, array &$files): array
    {
        $resumes = $user->resumes()
            ->with(['sections', 'skills']) // both relations keep the order the app shows
            ->orderBy('id')->get()
            ->map(function ($resume) use (&$files) {
                $file = 'resumes/'.$resume->id.'-'.self::fileName($resume->original_filename);
                $files[$file] = $resume->storage_key;

                return [
                    'id' => $resume->id,
                    'file' => $file,
                    'original_filename' => $resume->original_filename,
                    'uploaded_at' => self::date($resume->created_at),
                    'read_status' => self::value($resume->parse_status),
                    'pages' => $resume->page_count,
                    'education_level' => $resume->education_level,
                    'certifications' => $resume->certifications,
                    'sections' => $resume->sections->map(fn ($s) => [
                        'type' => $s->section_type,
                        'heading' => $s->heading,
                        'page' => $s->page_reference,
                        'text' => $s->extracted_text,
                    ])->all(),
                    'skills' => $resume->skills->map(fn ($s) => [
                        'name' => $s->name,
                        'category' => $s->category,
                        'source' => self::value($s->source),
                        'strength' => $s->strength,
                        'mentions' => $s->mentions,
                        'left_out_by_you_at' => self::date($s->hidden_at),
                        'evidence' => $s->evidence,
                    ])->all(),
                ];
            })->all();

        $targets = $user->jobTargets()->with('requirements')->orderBy('id')->get()
            ->map(fn (JobPosting $job) => $this->job($job))->all();

        $analyses = AnalysisRun::where('user_id', $user->id)
            ->with(['findings' => fn ($q) => $q->orderBy('position')])
            ->orderBy('id')->get()
            ->map(fn (AnalysisRun $run) => [
                'id' => $run->id,
                'for_application' => $run->application_id,
                'job_title' => $run->job_title,
                'resume_filename' => $run->resume_filename,
                'status' => self::value($run->status),
                'estimated_match' => $run->score,
                'breakdown' => $run->breakdown,
                'notes' => $run->notes,
                'findings' => $run->findings->map(fn ($f) => [
                    'skill' => $f->skill_name,
                    'requirement' => $f->requirement_type,
                    'status' => $f->status,
                    'via' => $f->via,
                    'alternatives' => $f->alternatives,
                    'evidence' => $f->evidence,
                    'note' => $f->note,
                ])->all(),
                'created_at' => self::date($run->created_at),
            ])->all();

        $applications = $user->applications()
            ->with(['jobPosting.organization', 'events' => fn ($q) => $q->orderBy('id'), 'attempts.answers', 'attempts.events'])
            ->orderBy('id')->get()
            ->map(function ($application) use (&$files) {
                $file = 'applications/'.$application->id.'-'.self::fileName($application->resume_filename);
                $files[$file] = $application->resume_storage_key;

                return [
                    'id' => $application->id,
                    'job_title' => $application->jobPosting?->title,
                    'organization' => $application->jobPosting?->organization?->name,
                    'stage' => self::value($application->stage),
                    'applied_at' => self::date($application->applied_at),
                    'resume_sent' => $file,
                    'stage_history' => $application->events->map(fn ($e) => [
                        'from' => $e->from_stage,
                        'to' => $e->to_stage,
                        'at' => self::date($e->created_at),
                    ])->all(),
                    'assessments' => $application->attempts->map(fn (AssessmentAttempt $a) => $this->attempt($a))->all(),
                ];
            })->all();

        $writing = AiGeneration::where('user_id', $user->id)
            ->with(['questions' => fn ($q) => $q->orderBy('position')])
            ->orderBy('id')->get()
            ->map(fn (AiGeneration $g) => [
                'id' => $g->id,
                'kind' => self::value($g->kind),
                'job_title' => $g->job_title,
                'status' => self::value($g->status),
                'written_by' => trim(($g->provider ?? '').' '.($g->model ?? '')) ?: null,
                'content' => $g->content,
                'dismissed_suggestions' => $g->dismissed,
                'questions' => $g->questions->map(fn ($q) => [
                    'category' => $q->category,
                    'question' => $q->question,
                    'why' => $q->why,
                    'a_strong_answer_covers' => $q->strong_answer,
                    'practised_at' => self::date($q->practiced_at),
                ])->all(),
                'created_at' => self::date($g->created_at),
            ])->all();

        return [
            'resumes' => $resumes,
            'job_targets' => $targets,
            'analyses' => $analyses,
            'applications' => $applications,
            'ai_writing' => $writing,
        ];
    }

    /**
     * An assessment the candidate was invited to: the questions they were given and their own
     * answers. Not the answer key or the marks, which are the hiring team's records.
     *
     * @return array<string, mixed>
     */
    private function attempt(AssessmentAttempt $attempt): array
    {
        $answers = $attempt->answers->keyBy('position');
        // In a one-at-a-time round under way, the questions to come stay hidden here too.
        $questions = $attempt->isOneAtATime() && $attempt->status === AttemptStatus::InProgress
            ? array_slice($attempt->questions(), 0, $attempt->current_position + 1)
            : $attempt->questions();

        return [
            'round' => $attempt->round_title,
            'try' => $attempt->try_number,
            'type' => self::value($attempt->round_type),
            'status' => $attempt->displayStatus(),
            'minutes' => $attempt->minutesAllowed(),
            'invited_until' => self::date($attempt->available_until),
            'started_at' => self::date($attempt->started_at),
            'submitted_at' => self::date($attempt->submitted_at),
            'questions' => array_map(function (array $q, int $i) use ($answers) {
                $answer = $answers->get($i);
                $options = collect($q['options'] ?? [])->pluck('text', 'id');

                return [
                    'question' => $q['body'],
                    'options' => $q['options'] === null ? null : $options->values()->all(),
                    'your_choice' => $q['options'] === null ? null
                        : collect($answer?->selected_options ?? [])->map(fn ($id) => $options->get($id))->filter()->values()->all(),
                    'your_answer' => $q['options'] === null ? ($answer?->text ?? '') : null,
                ];
            }, $questions, array_keys($questions)),
            'monitored' => $attempt->monitored,
            'camera' => $attempt->camera,
            'recorded_by_the_test_page' => $attempt->events->map(fn (AssessmentEvent $e) => [
                'what' => $e->type->label(),
                'when' => self::date($e->occurred_at),
                'question' => $e->position === null ? null : $e->position + 1,
                'seconds_away' => $e->seconds,
                'characters' => $e->characters,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function recruiter(User $user): array
    {
        return [
            'organizations' => $user->organizations()->orderBy('organizations.id')->get()->map(fn ($org) => [
                'name' => $org->name,
                'website' => $org->website,
                'your_role' => $org->pivot->member_role,
            ])->all(),
            'jobs' => JobPosting::where('created_by', $user->id)->with('requirements')->withCount('applications')
                ->orderBy('id')->get()->map(fn (JobPosting $job) => $this->job($job) + ['applications' => $job->applications_count])->all(),
            // Notes this person wrote. They are about applicants, so only the text and the job.
            'notes_written' => ApplicationNote::where('author_id', $user->id)->with('application.jobPosting')
                ->orderBy('id')->get()->map(fn (ApplicationNote $note) => [
                    'application_id' => $note->application_id,
                    'job_title' => $note->application?->jobPosting?->title,
                    'text' => $note->body,
                    'written_at' => self::date($note->created_at),
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function job(JobPosting $job): array
    {
        return [
            'id' => $job->id,
            'title' => $job->title,
            'status' => self::value($job->status),
            'description' => $job->description,
            'location_type' => self::value($job->location_type),
            'location' => $job->location,
            'experience_min_years' => $job->experience_min_years,
            'skills' => $job->requirements->map(fn ($r) => [
                'skill' => $r->raw_text,
                'type' => self::value($r->requirement_type),
            ])->all(),
            'published_at' => self::date($job->published_at),
            'closed_at' => self::date($job->closed_at),
            'created_at' => self::date($job->created_at),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function activity(User $user): array
    {
        return AuditLog::where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (AuditLog $log) => [
                'what' => $log->action->label(),
                'action' => $log->action->value,
                'at' => self::date($log->created_at),
                'ip_address' => $log->ip_address,
                'device' => $log->user_agent,
            ])->all();
    }

    /** @param  list<string>  $missing */
    private function readme(User $user, array $missing): string
    {
        $lines = [
            'Your HireSense data',
            '===================',
            '',
            'Downloaded '.now()->format('j F Y, H:i T').' for '.$user->email.'.',
            '',
            'hiresense-data.json   Everything HireSense stores for your account, in JSON ('.self::FORMAT.').',
        ];

        if ($user->isCandidate()) {
            $lines[] = 'resumes/              The resume files you uploaded, as stored.';
            $lines[] = 'applications/         The copy of your resume that each application sent.';
            $lines[] = '';
            $lines[] = 'Not included: notes the hiring team wrote about your applications, summaries they';
            $lines[] = 'asked AI to write, and the answer keys and marks for your assessments. Those are the';
            $lines[] = 'hiring team\'s records; ask them directly.';
        } elseif ($user->isRecruiter()) {
            $lines[] = '';
            $lines[] = 'Not included: applicants\' resumes and analyses. They belong to the candidates';
            $lines[] = 'who sent them, and each candidate can download their own.';
        }

        $lines[] = '';
        $lines[] = 'The "activity" list is the activity log: what you did and when, the IP address and';
        $lines[] = 'the browser. Entries are deleted after '.config('hiresense.audit.retention_days').' days.';

        if ($missing !== []) {
            $lines[] = '';
            $lines[] = 'These files could not be found on the server, so they are missing here:';
            foreach ($missing as $name) {
                $lines[] = '  '.$name;
            }
        }

        return implode("\n", $lines)."\n";
    }

    private static function fileName(?string $original): string
    {
        $base = Str::slug(pathinfo((string) $original, PATHINFO_FILENAME));

        return ($base === '' ? 'resume' : Str::limit($base, 80, '')).'.pdf';
    }

    private static function value(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }

    private static function date(mixed $value): ?string
    {
        return $value instanceof Carbon || $value instanceof \DateTimeInterface
            ? Carbon::instance($value)->toIso8601String()
            : ($value === null ? null : (string) $value);
    }
}
