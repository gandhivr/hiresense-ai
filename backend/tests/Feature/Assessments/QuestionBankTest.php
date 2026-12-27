<?php

namespace Tests\Feature\Assessments;

use App\Enums\AuditAction;
use App\Http\Requests\Assessments\QuestionRequest;
use App\Models\AssessmentQuestion;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\SampleQuestions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AssessmentFixtures;
use Tests\TestCase;

/** The organization's question bank and a job's rounds: what the hiring team sets up before inviting anyone. */
class QuestionBankTest extends TestCase
{
    use AssessmentFixtures, RefreshDatabase;

    private User $recruiter;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
    }

    public function test_a_choice_question_is_stored_with_lettered_options_and_its_key(): void
    {
        $id = $this->choiceQuestion($this->recruiter, 'Which are prime?', ['21', '23', '27', '29'], [1, 3], marks: 2);

        $this->getJson('/api/v1/recruiter/questions')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.type', 'multiple_choice')
            ->assertJsonPath('data.0.options', [['id' => 'a', 'text' => '21'], ['id' => 'b', 'text' => '23'], ['id' => 'c', 'text' => '27'], ['id' => 'd', 'text' => '29']])
            ->assertJsonPath('data.0.correct_options', ['b', 'd'])
            ->assertJsonPath('data.0.rounds_count', 0)
            ->assertJsonPath('meta.bank_size', 1)
            ->assertJsonPath('meta.topics', ['Quantitative']);
        $this->assertSame(1, AuditLog::where('action', AuditAction::QuestionSaved->value)->count());
    }

    public function test_questions_are_checked_before_they_are_saved(): void
    {
        $this->actingAs($this->recruiter)->fromSpa();
        $base = ['topic' => 'Quantitative', 'body' => 'Pick one.', 'marks' => 1];

        $this->postJson('/api/v1/recruiter/questions', [...$base, 'type' => 'single_choice', 'options' => ['Only one'], 'correct' => [0]])
            ->assertUnprocessable()->assertJsonValidationErrors(['options' => 'at least two']);
        $this->postJson('/api/v1/recruiter/questions', [...$base, 'type' => 'single_choice', 'options' => ['A', 'B'], 'correct' => [0, 1]])
            ->assertUnprocessable()->assertJsonValidationErrors(['correct' => 'exactly one']);
        $this->postJson('/api/v1/recruiter/questions', [...$base, 'type' => 'single_choice', 'options' => ['A', 'B'], 'correct' => [2]])
            ->assertUnprocessable()->assertJsonValidationErrors('correct');
        $this->postJson('/api/v1/recruiter/questions', [...$base, 'type' => 'single_choice', 'options' => ['A', 'A'], 'correct' => [0]])
            ->assertUnprocessable()->assertJsonValidationErrors(['options.0' => 'Two options are the same']);
        // Rows of a marking guide get plain messages, not "The key_points.0.text field is required."
        $this->postJson('/api/v1/recruiter/questions', [...$base, 'type' => 'short_text', 'marks' => 1, 'key_points' => [['text' => '', 'marks' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['key_points.0.text' => 'Write what each key point is about']);
        // The marking guide must add up to the question's marks.
        $this->postJson('/api/v1/recruiter/questions', [...$base, 'type' => 'long_text', 'marks' => 3,
            'key_points' => [['text' => 'Names a trade-off', 'marks' => 1], ['text' => 'Gives an example', 'marks' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['key_points' => 'add up to 2']);

        $this->assertSame(0, AssessmentQuestion::count());
    }

    public function test_sample_questions_fill_an_empty_bank_once(): void
    {
        $this->actingAs($this->recruiter)->fromSpa()->postJson('/api/v1/recruiter/questions/samples')
            ->assertCreated()
            ->assertJsonPath('data.added', count(SampleQuestions::all()));

        $this->getJson('/api/v1/recruiter/questions?type=code')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/recruiter/questions?q=binary+search')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/recruiter/questions?topic=SQL')->assertOk()->assertJsonPath('data.0.body', 'Which SQL clause filters groups after they have been aggregated?');

        $this->postJson('/api/v1/recruiter/questions/samples')->assertUnprocessable()->assertJsonValidationErrors('samples');
        $this->assertSame(count(SampleQuestions::all()), AssessmentQuestion::count());
    }

    public function test_every_sample_question_passes_the_same_checks_as_the_api(): void
    {
        foreach (SampleQuestions::all() as $sample) {
            $attributes = QuestionRequest::validateInput($sample);
            $this->assertNotEmpty($attributes['body']);
        }
    }

    public function test_another_organization_cannot_see_or_change_the_bank(): void
    {
        $id = $this->choiceQuestion($this->recruiter, 'What is 2 + 2?', ['3', '4'], [1]);
        $other = $this->recruiterWithOrg('Other Org');

        $this->actingAs($other)->fromSpa()->getJson('/api/v1/recruiter/questions')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/v1/recruiter/questions/{$id}", ['type' => 'single_choice', 'body' => 'Changed', 'marks' => 1, 'options' => ['A', 'B'], 'correct' => [0]])
            ->assertNotFound();
        $this->deleteJson("/api/v1/recruiter/questions/{$id}")->assertNotFound();

        $candidate = User::factory()->candidate()->create();
        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/recruiter/questions')->assertForbidden();
        $this->assertSame('What is 2 + 2?', AssessmentQuestion::findOrFail($id)->body);
    }

    public function test_a_round_draws_from_the_teams_own_questions(): void
    {
        $job = $this->publishedJob(recruiter: $this->recruiter);
        $q1 = $this->choiceQuestion($this->recruiter, 'What is 2 + 2?', ['3', '4'], [1]);
        $q2 = $this->choiceQuestion($this->recruiter, 'Which are even?', ['2', '3', '4'], [0, 2], marks: 2);
        $foreign = $this->choiceQuestion($this->recruiterWithOrg('Other Org'), 'Elsewhere?', ['Yes', 'No'], [0]);

        $this->actingAs($this->recruiter)->fromSpa()->postJson("/api/v1/recruiter/jobs/{$job->id}/rounds", [
            'type' => 'aptitude', 'title' => 'Aptitude', 'duration_minutes' => 20, 'question_ids' => [$q1, $foreign],
        ])->assertUnprocessable()->assertJsonValidationErrors('question_ids');
        $this->postJson("/api/v1/recruiter/jobs/{$job->id}/rounds", [
            'type' => 'aptitude', 'title' => 'Aptitude', 'duration_minutes' => 2, 'question_ids' => [$q1],
        ])->assertUnprocessable()->assertJsonValidationErrors(['duration_minutes' => 'at least 5']);

        $roundId = $this->addRound($this->recruiter, $job, [$q2, $q1], ['question_count' => 1]);
        $this->getJson("/api/v1/recruiter/jobs/{$job->id}/rounds")
            ->assertOk()
            ->assertJsonPath('data.0.id', $roundId)
            ->assertJsonPath('data.0.position', 1)
            ->assertJsonPath('data.0.question_ids', [$q2, $q1])
            ->assertJsonPath('data.0.pool', ['questions' => 2, 'marks' => 3, 'draw' => 1])
            ->assertJsonPath('data.0.attempts_count', 0);

        // Another organization's recruiter can't see or change the job's rounds.
        $this->actingAs($this->recruiterWithOrg('Third Org'))->fromSpa()
            ->getJson("/api/v1/recruiter/jobs/{$job->id}/rounds")->assertNotFound();
        $this->deleteJson("/api/v1/recruiter/rounds/{$roundId}")->assertNotFound();

        // Deleting a question takes it out of the round's pool.
        $this->actingAs($this->recruiter)->fromSpa()->deleteJson("/api/v1/recruiter/questions/{$q2}")->assertNoContent();
        $this->getJson("/api/v1/recruiter/jobs/{$job->id}/rounds")->assertJsonPath('data.0.question_ids', [$q1]);
    }

    public function test_rounds_can_be_reordered_and_removed_until_someone_is_invited(): void
    {
        $job = $this->publishedJob(recruiter: $this->recruiter);
        $q = $this->choiceQuestion($this->recruiter, 'What is 2 + 2?', ['3', '4'], [1]);
        $aptitude = $this->addRound($this->recruiter, $job, [$q]);
        $technical = $this->addRound($this->recruiter, $job, [$q], ['type' => 'technical', 'title' => 'Technical']);
        $interview = $this->addRound($this->recruiter, $job, [], ['type' => 'interview', 'title' => 'Interview']);

        $this->putJson("/api/v1/recruiter/jobs/{$job->id}/rounds/order", ['ids' => [$technical, $aptitude]])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->putJson("/api/v1/recruiter/jobs/{$job->id}/rounds/order", ['ids' => [$technical, $aptitude, $interview]])
            ->assertOk()
            ->assertJsonPath('data.0.id', $technical)
            ->assertJsonPath('data.1.id', $aptitude)
            ->assertJsonPath('data.2.position', 3);

        // An empty round can't be used to invite anyone.
        $application = $this->applyTo($job);
        $this->actingAs($this->recruiter)->fromSpa()
            ->postJson("/api/v1/recruiter/applications/{$application->id}/assessments", ['round_id' => $interview])
            ->assertUnprocessable()->assertJsonValidationErrors(['round_id' => 'Prepare questions']);

        $this->invite($this->recruiter, $application, $aptitude);
        $this->deleteJson("/api/v1/recruiter/rounds/{$aptitude}")->assertUnprocessable()->assertJsonValidationErrors('round');

        $this->deleteJson("/api/v1/recruiter/rounds/{$technical}")->assertNoContent();
        $this->getJson("/api/v1/recruiter/jobs/{$job->id}/rounds")
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $aptitude)
            ->assertJsonPath('data.0.position', 1)
            ->assertJsonPath('data.0.attempts_count', 1);
    }
}
