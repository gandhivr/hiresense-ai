<?php

namespace Tests\Concerns;

use App\Models\Application;
use App\Models\JobPosting;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Builds assessments the way the hiring team does, through the API: questions in the bank, a
 * round on a job, applicants. Needs Storage::fake('local') and Queue::fake() in setUp.
 */
trait AssessmentFixtures
{
    use MatchFixtures;

    /** A fictional candidate who has applied to $job with a parsed resume. */
    protected function applyTo(JobPosting $job, string $name = 'Asha Fictional'): Application
    {
        $candidate = User::factory()->candidate()->create(['name' => $name]);
        $key = "resumes/{$candidate->id}/cv.pdf";
        Storage::disk('local')->put($key, "%PDF-1.4\n%%EOF\n");
        $resume = $this->parsedResume($candidate, $key);

        $id = $this->actingAs($candidate)->fromSpa()
            ->postJson("/api/v1/jobs/{$job->id}/applications", ['resume_id' => $resume->id])
            ->assertCreated()
            ->json('data.id');

        return Application::findOrFail($id);
    }

    /** @param list<string> $options @param list<int> $correct indexes */
    protected function choiceQuestion(User $recruiter, string $body, array $options, array $correct, int $marks = 1, string $topic = 'Quantitative'): int
    {
        return $this->actingAs($recruiter)->fromSpa()->postJson('/api/v1/recruiter/questions', [
            'type' => count($correct) > 1 ? 'multiple_choice' : 'single_choice',
            'topic' => $topic,
            'body' => $body,
            'marks' => $marks,
            'options' => $options,
            'correct' => $correct,
        ])->assertCreated()->json('data.id');
    }

    /** @param list<array{text: string, marks: float|int}> $keyPoints */
    protected function writtenQuestion(User $recruiter, string $body, array $keyPoints, int $marks, string $type = 'short_text'): int
    {
        return $this->actingAs($recruiter)->fromSpa()->postJson('/api/v1/recruiter/questions', [
            'type' => $type,
            'topic' => 'Engineering',
            'body' => $body,
            'marks' => $marks,
            'key_points' => $keyPoints,
            'code_language' => $type === 'code' ? 'Python' : null,
        ])->assertCreated()->json('data.id');
    }

    /** @param list<int> $questionIds @param array<string, mixed> $settings */
    protected function addRound(User $recruiter, JobPosting $job, array $questionIds, array $settings = []): int
    {
        return $this->actingAs($recruiter)->fromSpa()->postJson("/api/v1/recruiter/jobs/{$job->id}/rounds", [
            'type' => 'aptitude',
            'title' => 'Aptitude test',
            'instructions' => 'Work alone. Calculators are allowed.',
            'duration_minutes' => 20,
            'shuffle' => false,
            'question_ids' => $questionIds,
            ...$settings,
        ])->assertCreated()->json('data.id');
    }

    protected function invite(User $recruiter, Application $application, int $roundId, array $extra = []): int
    {
        return $this->actingAs($recruiter)->fromSpa()
            ->postJson("/api/v1/recruiter/applications/{$application->id}/assessments", ['round_id' => $roundId, ...$extra])
            ->assertCreated()
            ->json('data.id');
    }
}
