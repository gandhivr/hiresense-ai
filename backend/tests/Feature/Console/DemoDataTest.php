<?php

namespace Tests\Feature\Console;

use App\Enums\AnalysisStatus;
use App\Enums\JobStatus;
use App\Enums\Role;
use App\Models\AiGeneration;
use App\Models\AnalysisRun;
use App\Models\Application;
use App\Models\ApplicationNote;
use App\Models\AuditLog;
use App\Models\JobPosting;
use App\Models\Skill;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MatchFixtures;
use Tests\TestCase;

/** The demo accounts (DatabaseSeeder) and the demo story (`php artisan hiresense:demo-data`). */
class DemoDataTest extends TestCase
{
    use MatchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function fakeAiService(): void
    {
        Http::fake([
            'http://ai.test/internal/v1/ping' => Http::response(['status' => 'ok']),
            'http://ai.test/internal/v1/parse-resume' => Http::response([
                'parser_version' => 'resume-1',
                'taxonomy_version' => '2026.12.3',
                'page_count' => 1,
                'sections' => [
                    ['type' => 'header', 'heading' => null, 'page' => 1, 'text' => "Demo Person\ndemo@example.test", 'items' => []],
                    ['type' => 'experience', 'heading' => 'Experience', 'page' => 1, 'text' => 'Built REST APIs in Python and Django.', 'items' => []],
                ],
                'skills' => [
                    ['name' => 'Python', 'category' => 'language', 'strength' => 'strong', 'mentions' => 2, 'source' => 'extracted',
                        'evidence' => [['text' => 'Built REST APIs in Python and Django.', 'section' => 'experience', 'page' => 1]]],
                ],
                'education' => ['highest_level' => 'bachelor', 'certifications' => []],
                'warnings' => [],
            ]),
            'http://ai.test/internal/v1/match' => Http::response($this->matched()),
        ]);
    }

    public function test_the_seeder_skips_the_demo_accounts_when_demo_data_is_off(): void
    {
        config(['hiresense.demo.allowed' => false]);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::count());
        $this->assertGreaterThan(200, Skill::count()); // the taxonomy is still loaded
    }

    public function test_the_seeder_makes_demo_accounts_that_can_sign_in_without_factories(): void
    {
        // Factories need Faker, which the Docker image doesn't install (composer --no-dev).
        $this->assertStringNotContainsString('::factory(', (string) file_get_contents(database_path('seeders/DatabaseSeeder.php')));
        $this->assertStringNotContainsString('::factory(', (string) file_get_contents(app_path('Console/Commands/LoadDemoData.php')));

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(Role::Recruiter, User::where('email', 'recruiter@hiresense.test')->sole()->role);
        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'candidate@hiresense.test', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.role', 'candidate');
    }

    public function test_the_story_is_refused_when_demo_data_is_off_or_the_ai_service_is_down(): void
    {
        config(['hiresense.demo.allowed' => false]);
        $this->artisan('hiresense:demo-data')->expectsOutputToContain('Demo data is off here')->assertFailed();

        config(['hiresense.demo.allowed' => true]);
        Http::fake(['http://ai.test/*' => Http::response(null, 503)]);
        $this->artisan('hiresense:demo-data')->expectsOutputToContain('The AI service isn’t answering')->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_with_ai_is_refused_when_ai_writing_is_off(): void
    {
        Http::fake([
            'http://ai.test/internal/v1/ping' => Http::response(['status' => 'ok']),
            'http://ai.test/internal/v1/llm/status' => Http::response(['enabled' => false, 'ready' => false, 'provider' => 'none', 'model' => null, 'message' => '']),
        ]);

        $this->artisan('hiresense:demo-data', ['--with-ai' => true])->expectsOutputToContain('AI writing isn’t ready')->assertFailed();
    }

    public function test_it_tells_the_whole_story_through_the_real_actions(): void
    {
        $this->fakeAiService();
        $before = Carbon::now();

        $this->artisan('hiresense:demo-data')->expectsOutputToContain('Demo story loaded')->assertSuccessful();

        $this->assertFalse(Carbon::hasTestNow(), 'the clock must be real again');
        $this->assertSame(8, User::where('role', Role::Candidate->value)->count());
        $this->assertSame(2, User::where('role', Role::Recruiter->value)->count());

        // Every stage the hiring team uses, each change made by a person.
        $this->assertEquals(
            ['applied' => 2, 'interview' => 2, 'offer' => 1, 'rejected' => 1, 'reviewing' => 2],
            Application::selectRaw('stage, COUNT(*) as n')->groupBy('stage')->orderBy('stage')->pluck('n', 'stage')->map(fn ($n) => (int) $n)->all(),
        );
        $this->assertSame(7, ApplicationNote::count());

        // Every estimate came back from the (here: faked) AI service: 3 of the candidate's own, 1 per application.
        $this->assertSame(11, AnalysisRun::where('status', AnalysisStatus::Completed->value)->count());
        $this->assertSame(0, AnalysisRun::where('status', '!=', AnalysisStatus::Completed->value)->count());
        Http::assertSentCount(1 + 8 + 11); // ping, one read per resume, one match per estimate

        // Dated like three weeks of real use, never in the future.
        $kiran = Application::whereHas('candidate', fn ($q) => $q->where('email', 'kiran@hiresense.test'))->sole();
        $this->assertTrue($kiran->applied_at->isSameDay($before->copy()->subDays(12)));
        $this->assertSame(0, AuditLog::where('created_at', '>', $before)->count());
        $this->assertSame(JobStatus::Closed, JobPosting::where('title', 'DevOps Engineer')->sole()->status);

        // The activity log names the command as the device.
        $this->assertGreaterThan(20, AuditLog::where('user_agent', 'php artisan hiresense:demo-data')->count());

        // A second run changes nothing.
        $this->artisan('hiresense:demo-data')->expectsOutputToContain('already loaded')->assertSuccessful();
        $this->assertSame(8, Application::count());
    }

    public function test_ai_writing_that_fails_is_retried_then_left_for_a_second_run(): void
    {
        $this->fakeAiService();
        $meta = ['provider' => 'ollama', 'model' => 'llama3.2', 'prompt_version' => 'v1', 'generated_at' => '2026-12-23T10:00:00+00:00', 'dropped' => 0];
        $unusable = Http::response(['detail' => ['code' => 'llm_bad_output', 'message' => 'The AI model didn’t return a usable answer.']], 422);
        Http::fake([
            'http://ai.test/internal/v1/llm/status' => Http::response(['enabled' => true, 'ready' => true, 'provider' => 'ollama', 'model' => 'llama3.2', 'message' => 'Ready']),
            'http://ai.test/internal/v1/llm/interview-questions' => Http::response(['meta' => $meta, 'questions' => [
                ['category' => 'technical', 'focus_type' => 'skill', 'focus' => 'Python', 'question' => 'How do you test an API?', 'why' => 'Shown in work.', 'strong_answer' => ['Fixtures']],
                ['category' => 'behavioural', 'focus_type' => 'general', 'focus' => null, 'question' => 'Tell me about a bug you fixed.', 'why' => 'Teams.', 'strong_answer' => ['Result']],
                ['category' => 'scenario', 'focus_type' => 'general', 'focus' => null, 'question' => 'The API is slow. What first?', 'why' => 'Speed.', 'strong_answer' => ['Measure']],
            ]]),
            // The local model fails twice, then (on the second run) answers.
            'http://ai.test/internal/v1/llm/resume-suggestions' => Http::sequence()->pushResponse($unusable)->pushResponse($unusable)
                ->push(['meta' => $meta, 'suggestions' => [['original' => 'Built REST APIs in Python and Django.', 'section' => 'experience',
                    'rewrite' => 'Built Python and Django REST APIs', 'why' => 'Leads with the tools.']]]),
            'http://ai.test/internal/v1/llm/recruiter-summary' => Http::response(['meta' => $meta, 'summary' => 'The resume shows Python in work.',
                'strengths' => [], 'gaps' => [], 'to_check' => ['Ask about testing.']]),
        ]);
        $before = Carbon::now();

        $this->artisan('hiresense:demo-data', ['--with-ai' => true])
            ->expectsOutputToContain('resume suggestions didn’t finish')
            ->expectsOutputToContain('Run the same command again')
            ->assertSuccessful();

        $this->assertSame(['interview_questions', 'recruiter_summary'], AiGeneration::orderBy('kind')->pluck('kind')->map->value->all());
        $this->assertSame(2, AiGeneration::where('kind', 'interview_questions')->sole()->questions()->whereNotNull('practiced_at')->count());

        // The second run writes only what is missing, dated inside the story, and leaves the rest alone.
        $this->artisan('hiresense:demo-data', ['--with-ai' => true])
            ->expectsOutputToContain('practice questions already written')
            ->expectsOutputToContain('resume suggestions written by llama3.2')
            ->assertSuccessful();

        $this->assertSame(8, Application::count());
        $this->assertSame(3, AiGeneration::where('status', AnalysisStatus::Completed->value)->count());
        $this->assertSame(0, AiGeneration::where('status', '!=', AnalysisStatus::Completed->value)->count());
        $suggestions = AiGeneration::where('kind', 'resume_suggestions')->sole();
        $this->assertTrue($suggestions->created_at->isSameDay($before->copy()->subDays(2)));
        $calls = fn (string $endpoint) => Http::recorded(fn ($request) => str_ends_with($request->url(), "llm/{$endpoint}"))->count();
        $this->assertSame(3, $calls('resume-suggestions')); // two failed tries, then the second run
        $this->assertSame(1, $calls('interview-questions'));
        $this->assertSame(1, $calls('recruiter-summary'));
    }
}
