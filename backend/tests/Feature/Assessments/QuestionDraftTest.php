<?php

namespace Tests\Feature\Assessments;

use App\Jobs\RunAiGeneration;
use App\Models\AiGeneration;
use App\Models\Application;
use App\Models\AssessmentQuestion;
use App\Models\JobPosting;
use App\Models\PreparedQuestion;
use App\Models\User;
use App\Services\Ai\AiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AssessmentFixtures;
use Tests\TestCase;

/**
 * Questions drafted by a language model (faked here), for the bank and for one applicant's
 * interview. A draft changes nothing until a person adds it, and can be added once.
 */
class QuestionDraftTest extends TestCase
{
    use AssessmentFixtures, RefreshDatabase;

    private const AI = 'http://ai.test/internal/v1/llm/';

    private const META = ['provider' => 'ollama', 'model' => 'llama3.2', 'prompt_version' => 'draft-1', 'generated_at' => '2026-12-26T10:00:00+00:00', 'dropped' => 1];

    private const LINE = 'Built REST APIs in Python and Django for a booking site.';

    private const CHOICE = ['type' => 'single_choice', 'topic' => 'SQL', 'body' => 'What does DISTINCT do?', 'marks' => 1,
        'options' => ['Sorts rows', 'Removes duplicate rows', 'Counts rows', 'Locks rows'], 'correct_option' => 1, 'key_points' => null,
        'code_language' => null, 'reason' => 'It keeps one of each.', 'checked' => 'disagreed'];

    private User $recruiter;

    private JobPosting $job;

    private Application $application;

    private int $round;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Notification::fake();
        $this->recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $this->job = $this->publishedJob(recruiter: $this->recruiter);
        $this->application = $this->applyTo($this->job, 'Asha Fictional');
        $this->round = $this->addRound($this->recruiter, $this->job, [], ['type' => 'interview', 'title' => 'Written interview']);
        $this->completeAnalysis();
    }

    /** The application's frozen analysis, finished, with resume text to draw on. */
    private function completeAnalysis(): void
    {
        $run = $this->application->analysis;
        $input = $run->input;
        $input['resume']['sections'] = [
            ['type' => 'projects', 'text' => self::LINE."\nShort line", 'page' => 1],
            ['type' => 'education', 'text' => 'BSc in Computer Science from a fictional university', 'page' => 1],
        ];
        $run->forceFill(['status' => 'completed', 'input' => $input])->save();
        foreach ([['Python', 'required', 'matched'], ['Redis', 'preferred', 'missing'], ['Docker', 'required', 'missing']] as $i => [$skill, $type, $status]) {
            $run->findings()->forceCreate(['position' => $i, 'skill_name' => $skill, 'requirement_type' => $type, 'status' => $status, 'evidence' => [], 'alternatives' => []]);
        }
    }

    private function asRecruiter(): static
    {
        return $this->actingAs($this->recruiter)->fromSpa();
    }

    /** @param list<array<string, mixed>> $questions what the fake model drafts */
    private function fakeAi(string $endpoint, array $questions, bool $enabled = true): void
    {
        Http::fake([
            self::AI.'status' => Http::response(['enabled' => $enabled, 'ready' => $enabled, 'provider' => 'ollama', 'model' => 'llama3.2', 'message' => 'Ready']),
            self::AI.$endpoint => Http::response(['meta' => self::META, 'questions' => $questions]),
        ]);
    }

    private function write(int $generation): AiGeneration
    {
        (new RunAiGeneration($generation))->handle(app(AiClient::class));

        return AiGeneration::findOrFail($generation);
    }

    /** @return array<string, mixed> */
    private static function interviewQuestion(string $body, string $about = self::LINE): array
    {
        return ['type' => 'long_text', 'topic' => 'Python', 'body' => $body, 'about' => ['kind' => 'resume', 'text' => $about],
            'key_points' => [['text' => 'Explains the choice', 'marks' => 1], ['text' => 'Names a problem', 'marks' => 1]]];
    }

    private function draftInterview(array $questions): AiGeneration
    {
        $this->fakeAi('draft-interview', $questions);

        return $this->write($this->asRecruiter()->postJson($this->interviewUrl('drafts'), ['count' => 5])->assertAccepted()->json('data.id'));
    }

    private function draftBank(array $questions, array $asked = []): AiGeneration
    {
        $this->fakeAi('draft-questions', $questions);

        return $this->write($this->asRecruiter()
            ->postJson('/api/v1/recruiter/questions/drafts', ['topic' => 'SQL', 'type' => 'single_choice', 'level' => 'basic', 'count' => 2, ...$asked])
            ->assertAccepted()->json('data.id'));
    }

    private function interviewUrl(string $what): string
    {
        return "/api/v1/recruiter/applications/{$this->application->id}/rounds/{$this->round}/{$what}";
    }

    public function test_only_what_is_needed_is_sent_to_draft_an_interview(): void
    {
        $this->asRecruiter()->postJson($this->interviewUrl('questions'), [
            'type' => 'long_text', 'body' => 'Already asked?', 'marks' => 1, 'key_points' => [],
        ])->assertCreated();
        $this->draftInterview([self::interviewQuestion('How did you design the booking API?')]);

        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), 'draft-interview')) {
                return false;
            }
            $this->assertSame([['text' => self::LINE, 'section' => 'projects']], $r['lines']); // no education, no header, no short line
            $this->assertSame(['Docker', 'Redis'], array_column($r['gaps'], 'skill')); // required ones first
            $this->assertSame(['Already asked?'], $r['avoid']);
            $this->assertSame(5, $r['count']);
            $this->assertStringNotContainsString('Asha', $r->body());

            return true;
        });
    }

    public function test_a_draft_reaches_the_interview_only_when_a_person_adds_it_and_once(): void
    {
        $draft = $this->draftInterview([self::interviewQuestion('How did you design the booking API?'), self::interviewQuestion('What broke first?')]);
        $this->assertSame(0, PreparedQuestion::count());
        $this->getJson($this->interviewUrl('questions'))->assertOk()->assertJsonPath('data.can_draft', true)
            ->assertJsonPath('data.draft.drafts.questions.0.state', 'new')
            // Lists, never null: the page draws them as they come.
            ->assertJsonPath('data.draft.drafts.questions.0.options', [])
            ->assertJsonPath('data.draft.drafts.questions.0.correct', [])
            ->assertJsonPath('data.draft.drafts.questions.0.about.text', self::LINE)
            ->assertJsonPath('data.draft.model.name', 'llama3.2');

        // The person changed the wording first; what it is about comes from the draft, not the request.
        $edited = ['type' => 'long_text', 'body' => 'How did you design the booking API, and why?', 'marks' => 1, 'key_points' => [],
            'about' => ['kind' => 'resume', 'text' => 'made up'], 'draft_id' => $draft->id, 'draft_index' => 0];
        $this->postJson($this->interviewUrl('questions'), $edited)->assertCreated()
            ->assertJsonPath('data.ai_drafted', true)->assertJsonPath('data.about.text', self::LINE);
        $this->postJson($this->interviewUrl('questions'), $edited)->assertJsonValidationErrors(['draft' => 'That draft has already been added.']);
        $this->assertSame(1, PreparedQuestion::count());

        $this->patchJson("/api/v1/recruiter/drafts/{$draft->id}", ['index' => 1, 'dismissed' => true])->assertOk()
            ->assertJsonPath('data.drafts.questions.*.state', ['added', 'dismissed']);
        $this->patchJson("/api/v1/recruiter/drafts/{$draft->id}", ['index' => 1, 'dismissed' => false])->assertOk()
            ->assertJsonPath('data.drafts.questions.1.state', 'new');
        $this->patchJson("/api/v1/recruiter/drafts/{$draft->id}", ['index' => 7, 'dismissed' => true])->assertJsonValidationErrorFor('index');
    }

    public function test_a_question_that_cannot_be_saved_leaves_its_draft_in_place(): void
    {
        $draft = $this->draftBank([self::CHOICE]);
        $this->postJson('/api/v1/recruiter/questions', ['type' => 'single_choice', 'body' => '', 'marks' => 1, 'draft_id' => $draft->id, 'draft_index' => 0])
            ->assertUnprocessable();
        $this->assertSame([], $draft->fresh()->content['added'] ?? []);
    }

    public function test_the_next_draft_avoids_what_the_last_one_was_about(): void
    {
        $this->draftInterview([self::interviewQuestion('How did you design the booking API?')]);
        $this->draftInterview([self::interviewQuestion('Another?', 'Docker')]);
        $sent = Http::recorded(fn (Request $r) => str_ends_with($r->url(), 'draft-interview'))->map(fn ($pair) => $pair[0]['used'])->values()->all();
        $this->assertSame([[self::LINE]], $sent); // each faked reply starts a new recording
    }

    public function test_bank_drafts_keep_the_key_and_the_check_and_drop_what_the_form_would_refuse(): void
    {
        $draft = $this->draftBank([self::CHOICE, ['options' => ['Same', 'Same'], 'correct_option' => 0] + self::CHOICE, ['type' => 'poem'] + self::CHOICE]);
        $this->getJson('/api/v1/recruiter/questions/drafts')->assertOk()->assertJsonCount(1, 'data.drafts.questions')
            ->assertJsonPath('data.drafts.request.topic', 'SQL')
            ->assertJsonPath('data.drafts.questions.0.correct', [1])
            ->assertJsonPath('data.drafts.questions.0.key_points', [])
            ->assertJsonPath('data.drafts.questions.0.checked', 'disagreed')
            ->assertJsonPath('data.dropped', 3); // one by the service, two here
        $this->assertSame(0, AssessmentQuestion::count());

        $question = collect($draft->content['questions'][0])->only(['type', 'topic', 'body', 'marks', 'options', 'correct'])->all();
        $this->postJson('/api/v1/recruiter/questions', $question + ['draft_id' => $draft->id, 'draft_index' => 0])->assertCreated()
            ->assertJsonPath('data.correct_options', ['b']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'assessment.question_saved', 'properties->ai_drafted' => true]);
    }

    public function test_drafts_are_seen_only_by_those_they_belong_to(): void
    {
        $bank = $this->draftBank([self::CHOICE]);
        $interview = $this->draftInterview([self::interviewQuestion('How did you design the booking API?')]);
        $colleague = User::factory()->recruiter()->create();
        $this->recruiter->organization()->members()->attach($colleague->id, ['member_role' => 'member']);

        // A colleague shares the application, so also its interview drafts; bank drafts are personal.
        $this->actingAs($colleague)->fromSpa()->getJson("/api/v1/ai/generations/{$interview->id}")->assertOk();
        $this->getJson("/api/v1/ai/generations/{$bank->id}")->assertNotFound();
        $this->getJson('/api/v1/recruiter/questions/drafts')->assertOk()->assertJsonPath('data', null);
        $this->postJson('/api/v1/recruiter/questions', ['type' => 'long_text', 'body' => 'x', 'marks' => 1, 'draft_id' => $bank->id, 'draft_index' => 0])
            ->assertJsonValidationErrorFor('draft');

        foreach ([$this->recruiterWithOrg('Another Company'), $this->application->candidate] as $other) {
            foreach ([$bank, $interview] as $generation) {
                $this->actingAs($other)->fromSpa()->getJson("/api/v1/ai/generations/{$generation->id}")->assertNotFound();
                $this->patchJson("/api/v1/recruiter/drafts/{$generation->id}", ['index' => 0, 'dismissed' => true])->assertStatus($other->isCandidate() ? 403 : 404);
            }
        }
        $this->actingAs($this->recruiterWithOrg('Third Company'))->fromSpa()->postJson($this->interviewUrl('drafts'), ['count' => 3])->assertNotFound();
    }

    public function test_drafting_needs_the_analysis_and_the_ai(): void
    {
        $this->fakeAi('draft-interview', [], enabled: false);
        $this->asRecruiter()->postJson($this->interviewUrl('drafts'), ['count' => 3])->assertJsonValidationErrorFor('ai');
        $this->application->analysis->forceFill(['status' => 'failed'])->save();
        $this->getJson($this->interviewUrl('questions'))->assertJsonPath('data.can_draft', false);
        $this->postJson($this->interviewUrl('drafts'), ['count' => 3])->assertJsonValidationErrorFor('application');
    }

    public function test_the_same_request_twice_is_written_once(): void
    {
        $this->fakeAi('draft-questions', [self::CHOICE]);
        $asked = ['topic' => 'SQL', 'type' => 'single_choice', 'level' => 'basic', 'count' => 2];
        $first = $this->asRecruiter()->postJson('/api/v1/recruiter/questions/drafts', $asked)->assertAccepted()->json('data.id');
        $this->postJson('/api/v1/recruiter/questions/drafts', $asked)->assertOk()->assertJsonPath('data.id', $first);
    }
}
