<?php

namespace Tests\Feature\Resumes;

use App\Enums\ParseStatus;
use App\Jobs\ParseResume;
use App\Models\Resume;
use App\Models\Skill;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiServiceUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** ParseResume: the queued job that sends a resume to the AI service and stores what it read. */
class ResumeParsingTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://ai.test/internal/v1/parse-resume';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Skill::create(['canonical_name' => 'Python', 'category' => 'language']);
    }

    /** A realistic ParseResumeResponse for a fictional resume. */
    private function parsed(array $overrides = []): array
    {
        return array_replace([
            'parser_version' => 'resume-1',
            'taxonomy_version' => '2026.12.3',
            'page_count' => 1,
            'sections' => [
                ['type' => 'header', 'heading' => null, 'page' => 1, 'text' => "Kiran Demo\nkiran@example.test", 'items' => []],
                ['type' => 'experience', 'heading' => 'Work experience', 'page' => 1,
                    'text' => "Built a REST API in Python for inventory.\nWrote SQL reports.", 'items' => []],
            ],
            'skills' => [
                ['name' => 'Python', 'category' => 'language', 'strength' => 'strong', 'mentions' => 2, 'source' => 'extracted',
                    'evidence' => [['text' => 'Built a REST API in Python for inventory.', 'section' => 'experience', 'page' => 1]]],
                ['name' => 'SQL', 'category' => 'database', 'strength' => 'weak', 'mentions' => 1, 'source' => 'extracted',
                    'evidence' => [['text' => 'SQL, Git', 'section' => 'skills', 'page' => 1]]],
            ],
            'education' => ['highest_level' => 'bachelor', 'certifications' => ['AWS Certified Developer - Associate']],
            'warnings' => ['personal_details_removed'],
        ], $overrides);
    }

    private function resumeWithFile(User $owner, string $key = 'resumes/1/a.pdf'): Resume
    {
        Storage::disk('local')->put($key, "%PDF-1.4\n%%EOF\n");
        $resume = new Resume(['original_filename' => 'cv.pdf', 'mime_type' => 'application/pdf', 'file_size' => 16]);
        $resume->forceFill(['user_id' => $owner->id, 'storage_key' => $key, 'parse_status' => ParseStatus::Pending])->save();

        return $resume;
    }

    private function run_job(Resume $resume, ?string $key = null): void
    {
        (new ParseResume($resume->id, $key ?? $resume->storage_key))->handle(app(AiClient::class));
    }

    public function test_it_stores_sections_skills_education_and_versions(): void
    {
        Http::fake([self::URL => Http::response($this->parsed())]);
        $resume = $this->resumeWithFile(User::factory()->candidate()->create());

        $this->run_job($resume);

        $resume->refresh();
        $this->assertSame(ParseStatus::Parsed, $resume->parse_status);
        $this->assertNull($resume->parse_error);
        $this->assertSame(['resume-1', '2026.12.3', 'bachelor', 1], [
            $resume->parser_version, $resume->taxonomy_version, $resume->education_level, $resume->page_count,
        ]);
        $this->assertSame(['AWS Certified Developer - Associate'], $resume->certifications);
        $this->assertSame(['personal_details_removed'], $resume->parse_warnings);
        $this->assertNotNull($resume->parsed_at);

        $this->assertSame(['header', 'experience'], $resume->sections->pluck('section_type')->all());
        $this->assertSame('Work experience', $resume->sections[1]->heading);

        $python = $resume->skills->firstWhere('name', 'Python');
        $this->assertSame('strong', $python->strength);
        $this->assertNotNull($python->skill_id, 'known skills are linked to the taxonomy');
        $this->assertSame('experience', $python->evidence[0]['section']);
        $this->assertNull($resume->skills->firstWhere('name', 'SQL')->skill_id);

        Http::assertSent(fn (Request $r) => $r->url() === self::URL
            && $r->hasHeader('X-Internal-Token', str_repeat('t', 40))
            && $r->hasHeader('X-Correlation-ID')
            && $r->isMultipart()
            && $r->hasFile('file'));
    }

    public function test_a_file_the_service_refuses_fails_with_its_message_and_is_not_retried(): void
    {
        Http::fake([self::URL => Http::response(['detail' => [
            'code' => 'no_text',
            'message' => 'This PDF has no selectable text (it may be a scanned image).',
        ]], 422)]);
        $resume = $this->resumeWithFile(User::factory()->candidate()->create());

        $this->run_job($resume); // no exception: the queue must not retry

        $resume->refresh();
        $this->assertSame(ParseStatus::Failed, $resume->parse_status);
        $this->assertSame('This PDF has no selectable text (it may be a scanned image).', $resume->parse_error);
    }

    public function test_an_outage_is_retried_by_the_queue_then_explained(): void
    {
        Http::fake([self::URL => Http::response('Bad gateway', 502)]);
        $resume = $this->resumeWithFile(User::factory()->candidate()->create());
        $job = new ParseResume($resume->id, $resume->storage_key);

        try {
            $job->handle(app(AiClient::class));
            $this->fail('An outage must be thrown so the queue retries it.');
        } catch (AiServiceUnavailable) {
        }
        $this->assertSame(ParseStatus::Parsing, $resume->fresh()->parse_status);
        $this->assertSame([10, 30], $job->backoff());
        $this->assertSame(3, $job->tries);

        $job->failed(new AiServiceUnavailable('down'));

        $resume->refresh();
        $this->assertSame(ParseStatus::Failed, $resume->parse_status);
        $this->assertSame(ParseResume::UNAVAILABLE_MESSAGE, $resume->parse_error);
    }

    public function test_a_service_that_is_not_running_counts_as_an_outage(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $resume = $this->resumeWithFile(User::factory()->candidate()->create());

        $this->expectException(AiServiceUnavailable::class);
        $this->run_job($resume);
    }

    public function test_a_result_for_a_file_that_was_replaced_meanwhile_is_thrown_away(): void
    {
        Http::fake();
        $resume = $this->resumeWithFile(User::factory()->candidate()->create(), 'resumes/1/new.pdf');

        $this->run_job($resume, 'resumes/1/old.pdf');

        Http::assertNothingSent();
        $this->assertSame(ParseStatus::Pending, $resume->fresh()->parse_status);
    }

    public function test_reading_the_same_file_again_keeps_the_candidates_corrections(): void
    {
        $resume = $this->resumeWithFile(User::factory()->candidate()->create());
        $sql = $resume->skills()->create(['name' => 'SQL', 'source' => 'extracted', 'strength' => 'weak']);
        $sql->hidden_at = now();
        $sql->save();
        $resume->skills()->create(['name' => 'Python', 'source' => 'candidate']);
        $resume->skills()->create(['name' => 'Go', 'source' => 'candidate']);
        Http::fake([self::URL => Http::response($this->parsed())]);

        $this->run_job($resume);

        $skills = $resume->skills()->get()->keyBy('name');
        $this->assertNotNull($skills['SQL']->hidden_at, 'a skill marked "not right" stays hidden');
        $this->assertSame('extracted', $skills['Python']->source->value, 'now found with evidence, so it replaces the added one');
        $this->assertSame('candidate', $skills['Go']->source->value);
        $this->assertCount(3, $skills);
    }

    public function test_upload_is_read_through_the_queue(): void
    {
        // phpunit.xml uses the sync queue, so the job runs during the request.
        Http::fake([self::URL => Http::response($this->parsed())]);
        $candidate = User::factory()->candidate()->create();
        $pdf = UploadedFile::fake()->createWithContent('Kiran CV.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n".str_repeat('%', 500)."\n%%EOF\n");

        $id = $this->actingAs($candidate)->fromSpa()->post('/api/v1/resumes', ['file' => $pdf])->assertCreated()->json('data.id');

        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/resumes/{$id}")
            ->assertOk()
            ->assertJsonPath('data.parse_status', 'parsed')
            ->assertJsonPath('data.education_level', 'bachelor')
            ->assertJsonPath('data.warnings', ['personal_details_removed'])
            ->assertJsonPath('data.skills.0.name', 'Python')
            ->assertJsonPath('data.skills.0.recognized', true)
            ->assertJsonPath('data.skills.0.evidence.0.text', 'Built a REST API in Python for inventory.')
            ->assertJsonPath('data.sections.1.type', 'experience');
    }

    public function test_the_candidate_can_retry_a_failed_read(): void
    {
        Queue::fake();
        $candidate = User::factory()->candidate()->create();
        $resume = $this->resumeWithFile($candidate);
        $resume->forceFill(['parse_status' => ParseStatus::Failed, 'parse_error' => ParseResume::UNAVAILABLE_MESSAGE])->save();

        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/parse")
            ->assertOk()
            ->assertJsonPath('data.parse_status', 'pending')
            ->assertJsonPath('data.parse_error', null);
        Queue::assertPushed(ParseResume::class, fn (ParseResume $job) => $job->resumeId === $resume->id);

        $resume->forceFill(['parse_status' => ParseStatus::Parsed])->save();
        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/parse")
            ->assertUnprocessable()->assertJsonValidationErrors('resume');

        $other = User::factory()->candidate()->create();
        $this->actingAs($other)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/parse")->assertNotFound();
    }
}
