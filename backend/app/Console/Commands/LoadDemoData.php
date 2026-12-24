<?php

namespace App\Console\Commands;

use App\Actions\Ai\StartAiGeneration;
use App\Actions\Analyses\RequestAnalysis;
use App\Actions\Applications\ReviewApplication;
use App\Actions\Applications\SubmitApplication;
use App\Actions\Resumes\StoreResume;
use App\Enums\AiGenerationKind;
use App\Enums\AnalysisStatus;
use App\Enums\ApplicationStage;
use App\Enums\AuditAction;
use App\Enums\JobStatus;
use App\Enums\ParseStatus;
use App\Enums\Role;
use App\Models\AiGeneration;
use App\Models\AnalysisRun;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\JobPosting;
use App\Models\Organization;
use App\Models\Resume;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiFeatures;
use App\Services\Ai\AiServiceUnavailable;
use App\Services\Audit\Audit;
use App\Services\Jobs\JobRequirementWriter;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The demo story, for trying the app, screenshots or a walkthrough: a hiring team with four jobs,
 * and eight fictional candidates whose PDF resumes (database/demo/resumes) are read by the AI
 * service, analysed, and moved through every stage over the past three weeks.
 *
 * It goes through the same actions as the API, so every skill, quote and estimate comes from the
 * real AI service; nothing is made up. Queue jobs run inline, so no worker is needed, but the AI
 * service must be running. Everything is fictional; it is for your own computer only.
 */
class LoadDemoData extends Command
{
    use ConfirmableTrait;

    protected $signature = 'hiresense:demo-data
        {--with-ai : Also write a practice set, resume suggestions and an evidence summary (AI writing must be on; a local model takes minutes)}
        {--force : Run without asking when the app is in production mode}';

    protected $description = 'Load the fictional demo story: candidates, resumes, estimates and applications at every stage';

    /** An account only this command creates: if it exists, the story is already loaded. */
    private const MARKER = 'kiran@hiresense.test';

    /** The names the hiring team sees in the app. */
    private const STAGE_LABELS = [
        'applied' => 'Applied', 'reviewing' => 'In review', 'interview' => 'Interview',
        'offer' => 'Offer', 'rejected' => 'Not selected', 'withdrawn' => 'Withdrawn',
    ];

    private const AI_LABELS = [
        'interview_questions' => 'practice questions', 'resume_suggestions' => 'resume suggestions',
        'recruiter_summary' => 'evidence summary',
    ];

    private Carbon $start;

    public function handle(AiClient $ai, AiFeatures $features): int
    {
        if (! config('hiresense.demo.allowed')) {
            $this->error('Demo data is off here. It is only for your own computer; to allow it on a production build, set HIRESENSE_DEMO_DATA=true.');

            return self::FAILURE;
        }
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }
        $loaded = User::where('email', self::MARKER)->exists();
        if ($loaded && ! $this->option('with-ai')) {
            $this->info('The demo story is already loaded. To start again: php artisan migrate:fresh --seed, then this command.');

            return self::SUCCESS;
        }

        try {
            $ai->ping((string) Str::uuid());
        } catch (AiServiceUnavailable) {
            $this->error('The AI service isn’t answering at '.config('hiresense.ai_service.url').'. Start it first: it reads the resumes and calculates every estimate.');

            return self::FAILURE;
        }
        if ($this->option('with-ai')) {
            $status = $features->status(fresh: true);
            if (! $status['enabled'] || ! $status['ready']) {
                $this->error('AI writing isn’t ready: '.($status['message'] ?: 'switch it on with AI_LLM_PROVIDER in ai-service/.env').'. Run without --with-ai to skip it.');

                return self::FAILURE;
            }
        }

        if (! User::where('email', 'recruiter@hiresense.test')->exists()) {
            $this->call('db:seed', ['--force' => true]);
        }

        // Queue jobs run here, one after another, instead of waiting for a worker.
        config(['queue.default' => 'sync']);
        Audit::fromCommand('hiresense:demo-data');

        // The story's last step happened yesterday. A second run with --with-ai keeps the same
        // dates by counting from that step, and only writes the AI text that is still missing.
        $this->start = $loaded
            ? Carbon::parse(AuditLog::where('action', AuditAction::JobClosed)->latest('id')->value('created_at'))->addDay()
            : Carbon::now();
        try {
            if ($loaded) {
                $this->info('The demo story is already loaded; writing the AI text that is still missing.');
            } else {
                $this->story();
            }
            $missing = $this->option('with-ai') ? $this->aiWriting() : 0;
        } finally {
            Carbon::setTestNow(); // back to the real clock
        }

        if ($missing > 0) {
            $this->newLine();
            $this->warn("{$missing} AI text(s) didn’t finish: the local model sometimes returns an answer the app can’t use. Run the same command again to retry only those.");
        }

        $this->newLine();
        $this->info('Demo story loaded. Every account uses the password "password":');
        $this->table(['Who', 'Email', 'Sees'], [
            ['Candidate', 'candidate@hiresense.test', 'Resume, 3 estimates, an application at Interview'.($this->option('with-ai') ? ', AI practice' : '')],
            ['Recruiter', 'recruiter@hiresense.test', '4 jobs, 8 applications at every stage, notes'],
            ['Recruiter', 'priya@hiresense.test', 'The same hiring team'],
            ['Admin', 'admin@hiresense.test', 'Health, accounts, activity log'],
        ]);

        return self::SUCCESS;
    }

    private function story(): void
    {
        $ravi = User::where('email', 'recruiter@hiresense.test')->firstOrFail();
        $asha = User::where('email', 'candidate@hiresense.test')->firstOrFail();
        $org = $ravi->organization() ?? throw new RuntimeException('The demo recruiter has no organization. Start again with migrate:fresh --seed.');

        $this->section('The hiring team and its jobs');
        $this->at(21, '09:10');
        $priya = DatabaseSeeder::account(Role::Recruiter, 'Priya Demo', 'priya@hiresense.test');
        $org->members()->attach($priya->id, ['member_role' => 'member']);
        $this->done('Priya Demo joined '.$org->name);

        $this->at(20, '10:00');
        $devops = $this->postJob($priya, $org, [
            'title' => 'DevOps Engineer',
            'location_type' => 'hybrid',
            'location' => 'Pune',
            'experience_min_years' => 4,
            'description' => (string) file_get_contents(database_path('demo/jobs/devops-engineer.txt')),
            'required' => ['AWS', 'Terraform', 'Kubernetes', 'Helm', 'CI/CD', 'Bash', 'Prometheus', 'Grafana'],
            'preferred' => ['Argo CD', 'Ansible', 'Microsoft Azure', 'Datadog'],
        ]);

        $python = $this->seededJob($org, 'Python Developer', 18);
        $laravel = $this->seededJob($org, 'Laravel Developer', 18);
        $this->seededJob($org, 'Junior Data Analyst', 16);

        $this->at(14, '11:00');
        $frontend = $this->postJob($ravi, $org, [
            'title' => 'Frontend Developer (React)',
            'location_type' => 'remote',
            'location' => null,
            'experience_min_years' => 2,
            'description' => (string) file_get_contents(database_path('demo/jobs/frontend-developer.txt')),
            'required' => ['React', 'JavaScript', 'HTML', 'CSS', 'Redux', 'Zustand', 'Git'],
            'preferred' => ['TypeScript', 'Next.js', 'Tailwind CSS', 'Jest', 'React Testing Library', 'Cypress', 'Node.js'],
        ]);

        $this->section('Candidates apply');
        $this->at(15, '14:20');
        [$sana, $sanaResume] = $this->candidate('Sana Fictional', 'sana@hiresense.test', 'sana-fictional', 'DevOps Engineer');
        $sanaApp = $this->apply($sana, $devops, $sanaResume);

        $this->at(13, '10:05');
        $ashaResume = $this->upload($asha, 'asha-demo', 'Asha_Demo_Resume.pdf');
        $this->at(13, '10:12');
        $this->analyse($asha, $ashaResume, $python);
        $this->at(13, '10:20');
        $this->analyse($asha, $ashaResume, $laravel);

        $this->at(12, '16:40');
        [$kiran, $kiranResume] = $this->candidate('Kiran Demo', self::MARKER, 'kiran-demo', 'Backend Developer');
        $kiranApp = $this->apply($kiran, $python, $kiranResume);

        $this->at(11, '09:45');
        $target = $this->jobTarget($asha);
        $this->analyse($asha, $ashaResume, $target);

        $this->at(10, '11:30');
        [$rohan, $rohanResume] = $this->candidate('Rohan Testcase', 'rohan@hiresense.test', 'rohan-testcase', 'Computer Engineering student');
        $rohanApp = $this->apply($rohan, $python, $rohanResume);

        $this->at(9, '10:15');
        $ashaApp = $this->apply($asha, $python, $ashaResume);

        $this->at(8, '12:00');
        [$arjun, $arjunResume] = $this->candidate('Arjun Placeholder', 'arjun@hiresense.test', 'arjun-placeholder', 'Frontend Engineer');
        $arjunApp = $this->apply($arjun, $frontend, $arjunResume);

        $this->at(6, '10:00');
        [$dev, $devResume] = $this->candidate('Dev Imaginary', 'dev@hiresense.test', 'dev-imaginary', 'Machine Learning Engineer');
        $devApp = $this->apply($dev, $python, $devResume);

        $this->at(5, '09:30');
        [$farah, $farahResume] = $this->candidate('Farah Example', 'farah@hiresense.test', 'farah-example', '.NET Developer');
        $this->apply($farah, $laravel, $farahResume);

        $this->at(2, '10:20');
        [$meera, $meeraResume] = $this->candidate('Meera Sample', 'meera@hiresense.test', 'meera-sample', 'Data Analyst');
        $this->apply($meera, $python, $meeraResume);

        $this->section('The hiring team reviews');
        $this->move(12, '18:00', $sanaApp, ApplicationStage::Reviewing, $priya);
        $this->move(10, '15:00', $kiranApp, ApplicationStage::Reviewing, $ravi);
        $this->move(8, '16:30', $sanaApp, ApplicationStage::Interview, $priya, 'Technical interview booked with the platform team for Monday.');
        $this->move(7, '11:00', $kiranApp, ApplicationStage::Interview, $ravi, 'First interview booked for Tuesday. Ask about the retry and dead-letter design for the Celery jobs.');
        $this->move(6, '15:20', $ashaApp, ApplicationStage::Reviewing, $ravi);
        $this->move(5, '11:10', $rohanApp, ApplicationStage::Rejected, $ravi, 'Solid Java and Spring Boot projects, but this role is Python day to day. Suggested our graduate programme when it opens.');
        $this->move(5, '14:00', $arjunApp, ApplicationStage::Reviewing, $priya);
        $this->move(4, '10:40', $devApp, ApplicationStage::Reviewing, $priya, 'Mostly ML work, but FastAPI and Docker appear in production projects. Worth a call about the API side of the role.');
        $this->at(4, '17:00');
        app(ReviewApplication::class)->addNote($kiranApp, 'Interview went well: clear answers on API design and testing. Second round with the team lead next.', $priya);
        $this->done('Priya Demo added a note on Kiran Demo’s application');
        $this->move(3, '12:30', $ashaApp, ApplicationStage::Interview, $ravi, 'Technical interview on Thursday at 11:00.');
        $this->move(2, '15:45', $kiranApp, ApplicationStage::Offer, $ravi, 'Offer sent after the team-lead round.');

        $this->at(1, '18:00');
        $devops->forceFill(['status' => JobStatus::Closed, 'closed_at' => now()])->save();
        Audit::record(AuditAction::JobClosed, $devops, ['title' => $devops->title], $priya);
        $this->done('Priya Demo closed “DevOps Engineer”');
    }

    /**
     * Asha's practice set and resume suggestions, and Ravi's evidence summary for Kiran. Each is
     * skipped if it already exists and tried twice; the number that still didn't finish is returned.
     */
    private function aiWriting(): int
    {
        $this->section('AI writing (this can take a few minutes with a local model)');
        $ravi = User::where('email', 'recruiter@hiresense.test')->firstOrFail();
        $asha = User::where('email', 'candidate@hiresense.test')->firstOrFail();
        $python = JobPosting::where('title', 'Python Developer')->firstOrFail();
        $ashaRun = AnalysisRun::where('user_id', $asha->id)->where('job_posting_id', $python->id)->whereNull('application_id')->latest('id')->firstOrFail();
        $kiranApp = Application::whereHas('candidate', fn ($q) => $q->where('email', self::MARKER))->firstOrFail();

        $missing = 0;
        $this->at(3, '13:00');
        $practice = $this->write($asha, AiGenerationKind::InterviewQuestions, ['analysis_run_id' => $ashaRun->id], $python->title);
        if ($practice?->wasRecentlyCreated) {
            $practice->questions()->orderBy('position')->limit(2)->get()->each(fn ($q) => $q->forceFill(['practiced_at' => now()])->save());
        }
        $missing += $practice ? 0 : 1;

        $this->at(2, '09:00');
        $missing += $this->write($asha, AiGenerationKind::ResumeSuggestions, ['analysis_run_id' => $ashaRun->id, 'resume_id' => $ashaRun->resume_id], $python->title) ? 0 : 1;

        $this->at(1, '11:00');
        $missing += $this->write($ravi, AiGenerationKind::RecruiterSummary, ['application_id' => $kiranApp->id, 'analysis_run_id' => $kiranApp->analysis->id], $python->title) ? 0 : 1;

        return $missing;
    }

    /** Freeze the clock at a moment in the story, so every row and log entry is dated like real use. */
    private function at(int $daysAgo, string $time): void
    {
        Carbon::setTestNow($this->start->copy()->subDays($daysAgo)->setTimeFromTimeString($time));
    }

    /** @return array{0: User, 1: Resume} */
    private function candidate(string $name, string $email, string $file, string $headline): array
    {
        $user = DatabaseSeeder::account(Role::Candidate, $name, $email);
        $user->candidateProfile()->create(['headline' => $headline]);
        $this->done("{$name} created an account");

        return [$user, $this->upload($user, $file, str_replace(' ', '_', $name).'_Resume.pdf')];
    }

    private function upload(User $user, string $file, string $filename): Resume
    {
        $path = database_path("demo/resumes/{$file}.pdf");
        $resume = app(StoreResume::class)->handle($user, new UploadedFile($path, $filename, 'application/pdf', null, true))->refresh();
        if ($resume->parse_status !== ParseStatus::Parsed) {
            throw new RuntimeException("The AI service couldn’t read {$file}.pdf: ".($resume->parse_error ?? 'unknown error'));
        }
        $skills = $resume->skills()->count();
        $this->done("{$user->name} uploaded a resume: {$skills} skills read");

        return $resume;
    }

    private function analyse(User $user, Resume $resume, JobPosting $job): AnalysisRun
    {
        $run = app(RequestAnalysis::class)->handle($user, $resume, $job)->refresh();

        return $this->checkEstimate($run, "{$user->name} checked the match with “{$job->title}”");
    }

    private function apply(User $user, JobPosting $job, Resume $resume): Application
    {
        $application = app(SubmitApplication::class)->handle($user, $job, $resume);
        $this->checkEstimate($application->analysis()->firstOrFail(), "{$user->name} applied to “{$job->title}”");

        return $application;
    }

    private function checkEstimate(AnalysisRun $run, string $what): AnalysisRun
    {
        $run->refresh();
        if ($run->status !== AnalysisStatus::Completed) {
            throw new RuntimeException("{$what}, but no estimate was calculated: ".($run->error_message ?? $run->status->value));
        }
        $this->done("{$what}: estimated match {$run->score}");

        return $run;
    }

    private function move(int $daysAgo, string $time, Application $application, ApplicationStage $to, User $by, string $note = ''): void
    {
        $this->at($daysAgo, $time);
        app(ReviewApplication::class)->moveStage($application, $to, $note, $by);
        $this->done("{$by->name} moved {$application->candidate->name} to “".self::STAGE_LABELS[$to->value].'”'.($note !== '' ? ' with a note' : ''));
    }

    /** The finished text, or null if the model didn't give a usable answer in two tries. */
    private function write(User $user, AiGenerationKind $kind, array $link, string $jobTitle): ?AiGeneration
    {
        $what = self::AI_LABELS[$kind->value];
        $existing = AiGeneration::where('kind', $kind)->where('user_id', $user->id)->where($link)
            ->where('status', AnalysisStatus::Completed)->first();
        if ($existing) {
            $this->done("{$user->name}: {$what} already written");

            return $existing;
        }

        for ($try = 1; $try <= 2; $try++) {
            // An earlier failed demo attempt would only clutter the screens.
            AiGeneration::where('kind', $kind)->where('user_id', $user->id)->where($link)
                ->where('status', '!=', AnalysisStatus::Completed)->delete();
            try {
                $generation = app(StartAiGeneration::class)->handle($user, $kind, $link, $jobTitle)->refresh();
                if ($generation->status === AnalysisStatus::Completed) {
                    $this->done("{$user->name}: {$what} written by {$generation->model}");

                    return $generation;
                }
                $error = $generation->error_message ?? $generation->status->value;
            } catch (AiServiceUnavailable) {
                $error = 'the AI service didn’t answer in time';
            }
        }
        AiGeneration::where('kind', $kind)->where('user_id', $user->id)->where($link)
            ->where('status', '!=', AnalysisStatus::Completed)->delete();
        $this->line("  <fg=yellow>!</> {$user->name}: {$what} didn’t finish ({$error})");

        return null;
    }

    /** @param array{title: string, location_type: string, location: ?string, experience_min_years: int, description: string, required: list<string>, preferred: list<string>} $data */
    private function postJob(User $by, Organization $org, array $data): JobPosting
    {
        $job = new JobPosting(collect($data)->only(['title', 'description', 'location_type', 'location', 'experience_min_years'])->all());
        $job->organization_id = $org->id;
        $job->created_by = $by->id;
        $job->status = JobStatus::Published;
        $job->published_at = now();
        $job->save();
        app(JobRequirementWriter::class)->sync($job, $data['required'], $data['preferred']);
        Audit::record(AuditAction::JobPublished, $job, ['title' => $job->title], $by);
        $this->done("{$by->name} published “{$job->title}”");

        return $job;
    }

    /** One of DatabaseSeeder's jobs, dated back to when the story starts. */
    private function seededJob(Organization $org, string $title, int $daysAgo): JobPosting
    {
        $job = JobPosting::where('organization_id', $org->id)->where('title', $title)->first()
            ?? throw new RuntimeException("The seeded job “{$title}” is missing. Start again with migrate:fresh --seed.");

        $this->at($daysAgo, '09:30');
        $job->forceFill([
            'created_at' => now(),
            'published_at' => $job->status === JobStatus::Published ? now() : null,
        ])->save();

        return $job;
    }

    /** A job description the candidate pasted from elsewhere, private to them. */
    private function jobTarget(User $user): JobPosting
    {
        $job = new JobPosting([
            'title' => 'Backend Engineer Intern',
            'description' => (string) file_get_contents(database_path('demo/jobs/backend-intern.txt')),
            'location_type' => 'remote',
            'location' => null,
            'experience_min_years' => 0,
        ]);
        $job->organization_id = null;
        $job->created_by = $user->id;
        $job->status = JobStatus::Private;
        $job->save();
        app(JobRequirementWriter::class)->sync($job, ['Python', 'FastAPI', 'Flask', 'SQL', 'PostgreSQL'], ['Docker', 'AWS', 'Redis', 'GitHub Actions']);
        $this->done("{$user->name} saved a job description from elsewhere: “{$job->title}”");

        return $job;
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>");
    }

    private function done(string $what): void
    {
        $this->line('  <fg=green>✓</> '.now()->format('d M H:i').'  '.$what);
    }
}
