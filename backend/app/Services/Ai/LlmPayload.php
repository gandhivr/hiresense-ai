<?php

namespace App\Services\Ai;

use App\Actions\Assessments\FinishAttempt;
use App\Enums\AnalysisStatus;
use App\Enums\AttemptStatus;
use App\Enums\QuestionType;
use App\Enums\RequirementType;
use App\Enums\RoundType;
use App\Models\AiGeneration;
use App\Models\AnalysisFinding;
use App\Models\AnalysisRun;
use App\Models\AssessmentAnswer;
use App\Models\AssessmentAttempt;
use App\Models\AssessmentQuestion;
use App\Models\AssessmentRound;
use App\Models\JobPosting;
use App\Models\Organization;
use App\Models\Resume;
use App\Models\ResumeSection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the bodies of the AI service's /internal/v1/llm/* requests (docs/ai-service.md).
 *
 * Only what each task needs is sent. The resume header (name, contact lines) never is, and the
 * AI service also removes emails, phone numbers and links from everything it passes to a model.
 * Each builder returns null when what the request was based on no longer exists.
 */
class LlmPayload
{
    private const RESUME_LINE_SECTIONS = ['experience', 'projects', 'summary', 'achievements'];

    /** @return array<string, mixed>|null */
    public static function for(AiGeneration $generation): ?array
    {
        return match ($generation->kind->value) {
            'interview_questions' => self::interview($generation),
            'resume_suggestions' => self::suggestions($generation),
            'recruiter_summary' => self::summary($generation),
            'answer_marks', 'round_draft' => null, // one request per part: see answer() and roundStep()
            'assessment_summary' => self::assessment($generation),
            'interview_draft' => self::interviewDraft($generation),
            'question_drafts' => self::questionDrafts($generation),
        };
    }

    /** @return array<string, mixed>|null */
    public static function interview(AiGeneration $generation): ?array
    {
        $run = self::completedRun($generation->analysis_run_id);
        $job = $run ? self::job($run) : null;
        if (! $run || ! $job) {
            return null;
        }
        $findings = self::findings($run);

        return [
            'job' => $job,
            'evidenced_skills' => $findings->where('status', 'matched')->pluck('skill_name')->unique()->values()->take(60)->all(),
            'gaps' => self::gaps($findings)->map(fn (AnalysisFinding $f) => ['skill' => $f->skill_name, 'status' => $f->status])->values()->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function suggestions(AiGeneration $generation): ?array
    {
        $run = self::completedRun($generation->analysis_run_id);
        $resume = $generation->resume_id ? Resume::with('sections')->find($generation->resume_id) : null;
        $job = $run ? self::job($run) : null;
        if (! $run || ! $resume || ! $job) {
            return null;
        }

        return [
            'job' => $job,
            'lines' => self::resumeLines($resume->sections->map(fn (ResumeSection $s) => ['type' => $s->section_type, 'text' => $s->extracted_text])),
            'listed_only' => self::findings($run)->where('status', 'weak')->pluck('skill_name')->unique()->values()->take(60)->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function summary(AiGeneration $generation): ?array
    {
        $application = $generation->application()->with('analysis')->first();
        $run = $application?->analysis;
        if (! $run || $run->status !== AnalysisStatus::Completed || ! ($job = self::job($run))) {
            return null;
        }
        $findings = self::findings($run);
        $covered = self::coveredByAlternative($findings);

        return [
            'job' => $job,
            'findings' => $findings
                ->reject(fn (AnalysisFinding $f) => $covered->contains($f->id))
                ->take(120)
                ->map(fn (AnalysisFinding $f) => [
                    'skill' => $f->skill_name,
                    'requirement' => $f->requirement_type === 'preferred' ? 'preferred' : 'required',
                    'status' => $f->status,
                    'evidence' => array_slice($f->evidence ?? [], 0, 2),
                ])
                ->values()
                ->all(),
            'education' => $run->input['resume']['education'] ?? null,
        ];
    }

    /**
     * The written and code answers an AI can suggest marks for: answered, with a marking guide.
     * Those still to mark if there are any; otherwise all of them, as a second opinion.
     *
     * @return list<int> positions
     */
    public static function answersToMark(AssessmentAttempt $attempt): array
    {
        $answers = $attempt->answers()->get()->keyBy('position');
        $written = collect($attempt->questions())
            ->filter(fn (array $q, int $i) => ! QuestionType::from($q['type'])->isChoice()
                && ($q['key_points'] ?? []) !== []
                && $answers->has($i) && FinishAttempt::isAnswered($answers[$i]))
            ->keys();
        $unmarked = $written->filter(fn (int $i) => $answers[$i]->marks_awarded === null);

        return ($unmarked->isEmpty() ? $written : $unmarked)->values()->all();
    }

    /**
     * One answer to suggest marks for. Nothing about the candidate or the monitoring is sent.
     *
     * @return array<string, mixed>|null
     */
    public static function answer(AssessmentAttempt $attempt, int $position): ?array
    {
        $question = $attempt->questions()[$position] ?? null;
        $answer = $attempt->answers()->where('position', $position)->first();
        if ($question === null || ! $answer || ($question['key_points'] ?? []) === []) {
            return null;
        }

        return [
            'question' => $question['body'],
            'type' => $question['type'],
            'code_language' => $question['code_language'] ? Str::limit($question['code_language'], 40, '') : null,
            'key_points' => array_map(fn (array $p) => ['text' => $p['text'], 'marks' => $p['marks']], $question['key_points']),
            'answer' => (string) $answer->text,
        ];
    }

    /**
     * A marked attempt, to write notes on. Monitoring records aren't sent: they are facts for a
     * person to weigh, not something for a model to interpret.
     *
     * @return array<string, mixed>|null
     */
    public static function assessment(AiGeneration $generation): ?array
    {
        $attempt = $generation->assessmentAttempt;
        if (! $attempt || $attempt->status !== AttemptStatus::Submitted || $attempt->unmarkedCount() > 0) {
            return null;
        }
        $answers = $attempt->answers()->get()->keyBy('position');
        $suggested = collect($attempt->markSuggestions?->content['items'] ?? [])->keyBy('position');

        return [
            'job_title' => $generation->job_title,
            'round_title' => Str::limit($attempt->round_title, 160, ''),
            'questions' => collect($attempt->questions())->take(60)->map(function (array $q, int $i) use ($answers, $suggested) {
                /** @var AssessmentAnswer|null $answer */
                $answer = $answers->get($i);
                $texts = fn (?array $ids) => collect($q['options'] ?? [])->whereIn('id', $ids ?? [])->pluck('text');
                $choice = QuestionType::from($q['type'])->isChoice();
                // Which points were missed is only known when the team's mark agrees with the suggestion.
                $agreed = isset($suggested[$i]['points']) && (float) $suggested[$i]['marks'] === $answer?->marks_awarded;
                $points = fn (string $verdict) => $agreed
                    ? collect($suggested[$i]['points'])->where('verdict', $verdict)->pluck('text')->values()->all()
                    : [];

                return [
                    'number' => $i + 1,
                    'type' => $q['type'],
                    'topic' => $q['topic'] ? Str::limit($q['topic'], 80, '') : null,
                    'body' => $q['body'],
                    'marks' => $q['marks'],
                    'awarded' => $answer?->marks_awarded ?? 0,
                    'expected' => ($choice ? $texts($q['correct_options']) : collect($q['key_points'] ?? [])->pluck('text'))->take(10)->values()->all(),
                    'answer' => $choice ? $texts($answer?->selected_options)->implode('; ') : (string) $answer?->text,
                    'not_covered' => $points('not_covered'),
                    'partly' => $points('partly'),
                ];
            })->values()->all(),
        ];
    }

    /**
     * One applicant's interview: the resume and job as they were when they applied, without the
     * resume's header, and what they are already asked, so new questions are about something else.
     *
     * @return array<string, mixed>|null
     */
    public static function interviewDraft(AiGeneration $generation): ?array
    {
        $application = $generation->application()->with('analysis')->first();
        $round = $generation->assessment_round_id ? AssessmentRound::with('questions')->find($generation->assessment_round_id) : null;
        $run = $application?->analysis;
        if (! $round || ! $run || $run->status !== AnalysisStatus::Completed || ! ($job = self::job($run))) {
            return null;
        }
        $findings = self::findings($run);
        $prepared = $application->preparedQuestions()->where('assessment_round_id', $round->id)->get();
        $lastDraft = AiGeneration::where('kind', $generation->kind)
            ->where('application_id', $application->id)
            ->where('assessment_round_id', $round->id)
            ->where('id', '<', $generation->id)
            ->where('status', AnalysisStatus::Completed)
            ->latest('id')
            ->first();

        return [
            'job' => $job,
            'lines' => self::resumeLines(collect($run->input['resume']['sections'] ?? [])),
            'evidenced_skills' => $findings->where('status', 'matched')->pluck('skill_name')->unique()->values()->take(60)->all(),
            'gaps' => self::gaps($findings)
                ->sortBy(fn (AnalysisFinding $f) => $f->requirement_type === 'preferred')
                ->map(fn (AnalysisFinding $f) => ['skill' => $f->skill_name, 'status' => $f->status])->values()->all(),
            'avoid' => $prepared->pluck('body')->concat($round->questions->pluck('body'))->map(fn ($b) => Str::limit($b, 500, ''))->take(60)->values()->all(),
            'used' => $prepared->pluck('about.text')->concat(collect($lastDraft?->content['questions'] ?? [])->pluck('about.text'))
                ->filter()->unique()->take(60)->values()->all(),
            'count' => (int) ($generation->content['request']['count'] ?? 5),
        ];
    }

    /**
     * Questions for the bank: only the topic and what the bank already has are sent.
     *
     * @return array<string, mixed>|null
     */
    public static function questionDrafts(AiGeneration $generation): ?array
    {
        $asked = $generation->content['request'] ?? null;
        $org = $generation->organization_id ? Organization::find($generation->organization_id) : null;
        if (! $asked || ! $org) {
            return null;
        }
        $lastDraft = AiGeneration::where('kind', $generation->kind)
            ->where('user_id', $generation->user_id)
            ->where('id', '<', $generation->id)
            ->where('status', AnalysisStatus::Completed)
            ->latest('id')
            ->first();

        return [
            'topic' => $asked['topic'],
            'type' => $asked['type'],
            'level' => $asked['level'],
            'count' => (int) $asked['count'],
            'code_language' => $asked['code_language'] ?? null,
            'avoid' => collect($lastDraft?->content['questions'] ?? [])->pluck('body')
                ->concat($org->questions()->where('topic', $asked['topic'])->latest('id')->limit(25)->pluck('body'))
                ->map(fn ($b) => Str::limit((string) $b, 500, ''))->unique()->take(60)->values()->all(),
        ];
    }

    /**
     * One part of a drafted round. The questions may be written by a model outside this server, so
     * only the job itself is used: nothing about any applicant.
     *
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    public static function roundStep(AiGeneration $generation, array $step): array
    {
        $job = $generation->jobPosting;
        $content = $generation->content;
        $avoid = fn (Collection $bodies) => $bodies->concat($content['avoid'] ?? [])
            ->map(fn ($b) => Str::limit((string) $b, 500, ''))->unique()->take(60)->values()->all();

        if ($step['type'] === 'interview') {
            return [
                'job' => self::postedJob($job),
                'avoid' => $avoid($job->rounds()->where('type', RoundType::Interview)->with('questions')->get()->flatMap->questions->pluck('body')),
                'used' => $content['used'] ?? [],
                'count' => (int) $step['count'],
            ];
        }

        return [
            'topic' => $step['topic'],
            'type' => $step['type'],
            'level' => $content['request']['level'],
            'count' => (int) $step['count'],
            'code_language' => $step['code_language'] ?? null,
            'avoid' => $avoid(collect($content['questions'])->where('topic', $step['topic'])->pluck('body')
                ->concat(AssessmentQuestion::where('organization_id', $job->organization_id)->where('topic', $step['topic'])->latest('id')->limit(25)->pluck('body'))),
            // Leaves out answers that fail a check, and compares the rest with documentation.
            'verify' => true,
        ];
    }

    /**
     * The lines of a resume worth asking or writing about. The header (name, contacts) isn't one of these sections.
     *
     * @param  Collection<int, array{type: string, text: string|null}>  $sections
     * @return list<array{text: string, section: string}>
     */
    private static function resumeLines(Collection $sections): array
    {
        return $sections
            ->filter(fn (array $s) => in_array($s['type'], self::RESUME_LINE_SECTIONS, true))
            ->flatMap(fn (array $s) => collect(preg_split('/\R/u', (string) $s['text']))
                ->map(fn ($line) => trim($line))
                ->filter(fn ($line) => mb_strlen($line) >= 15)
                ->map(fn ($line) => ['text' => Str::limit($line, 600, ''), 'section' => $s['type']]))
            ->take(60)
            ->values()
            ->all();
    }

    /**
     * The job as the analysis compared it: frozen in `input` for an application, otherwise as it is now.
     *
     * @return array<string, mixed>|null
     */
    private static function job(AnalysisRun $run): ?array
    {
        $frozen = $run->input['job'] ?? null;
        if (is_array($frozen)) {
            return [
                'title' => Str::limit((string) $run->job_title, 160, ''),
                'required_skills' => array_slice((array) ($frozen['required_skills'] ?? []), 0, 60),
                'preferred_skills' => array_slice((array) ($frozen['preferred_skills'] ?? []), 0, 60),
                'description' => isset($frozen['description']) ? Str::limit((string) $frozen['description'], 20000, '') : null,
            ];
        }
        $job = JobPosting::with('requirements')->find($run->job_posting_id);

        return $job ? self::postedJob($job) : null;
    }

    /** @return array<string, mixed> */
    private static function postedJob(JobPosting $job): array
    {
        return [
            'title' => Str::limit($job->title, 160, ''),
            'required_skills' => array_slice($job->skillNames(RequirementType::Required), 0, 60),
            'preferred_skills' => array_slice($job->skillNames(RequirementType::Preferred), 0, 60),
            'description' => Str::limit((string) $job->description, 20000, ''),
        ];
    }

    private static function completedRun(?int $id): ?AnalysisRun
    {
        $run = $id ? AnalysisRun::find($id) : null;

        return $run && $run->status === AnalysisStatus::Completed ? $run : null;
    }

    /** @return Collection<int, AnalysisFinding> */
    private static function findings(AnalysisRun $run): Collection
    {
        return $run->findings()->orderBy('position')->get();
    }

    /**
     * Requirements the candidate should prepare for: not found, only listed or unclear. A skill
     * whose either/or alternative is shown isn't a gap ("Django or FastAPI" with Django shown).
     *
     * @param  Collection<int, AnalysisFinding>  $findings
     * @return Collection<int, AnalysisFinding>
     */
    private static function gaps(Collection $findings): Collection
    {
        $covered = self::coveredByAlternative($findings);

        return $findings
            ->filter(fn (AnalysisFinding $f) => in_array($f->status, ['missing', 'weak', 'unclear'], true) && ! $covered->contains($f->id))
            ->unique('skill_name')
            ->take(60);
    }

    /**
     * @param  Collection<int, AnalysisFinding>  $findings
     * @return Collection<int, int> ids of findings met through an either/or alternative
     */
    private static function coveredByAlternative(Collection $findings): Collection
    {
        $shown = $findings->where('status', 'matched')->pluck('skill_name')->map(fn ($n) => mb_strtolower($n))->all();

        return $findings
            ->filter(fn (AnalysisFinding $f) => $f->status !== 'matched'
                && collect($f->alternatives ?? [])->contains(fn ($alt) => in_array(mb_strtolower((string) $alt), $shown, true)))
            ->pluck('id');
    }
}
