<?php

namespace App\Services\Ai;

use App\Actions\Assessments\FinishAttempt;
use App\Enums\AnalysisStatus;
use App\Enums\AttemptStatus;
use App\Enums\QuestionType;
use App\Enums\RequirementType;
use App\Models\AiGeneration;
use App\Models\AnalysisFinding;
use App\Models\AnalysisRun;
use App\Models\AssessmentAnswer;
use App\Models\AssessmentAttempt;
use App\Models\JobPosting;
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
            'answer_marks' => null, // one request per answer: see answer()
            'assessment_summary' => self::assessment($generation),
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

        $lines = $resume->sections
            ->filter(fn (ResumeSection $s) => in_array($s->section_type, self::RESUME_LINE_SECTIONS, true))
            ->flatMap(fn (ResumeSection $s) => collect(preg_split('/\R/u', (string) $s->extracted_text))
                ->map(fn ($line) => trim($line))
                ->filter(fn ($line) => mb_strlen($line) >= 15)
                ->map(fn ($line) => ['text' => Str::limit($line, 600, ''), 'section' => $s->section_type]))
            ->take(60)
            ->values()
            ->all();

        return [
            'job' => $job,
            'lines' => $lines,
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

        return $job ? [
            'title' => Str::limit($job->title, 160, ''),
            'required_skills' => array_slice($job->skillNames(RequirementType::Required), 0, 60),
            'preferred_skills' => array_slice($job->skillNames(RequirementType::Preferred), 0, 60),
            'description' => Str::limit((string) $job->description, 20000, ''),
        ] : null;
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
