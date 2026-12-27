<?php

namespace Tests\Feature\Account;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The facts the privacy page shows: contact, how long things are kept, and where AI writing runs. */
class SiteTest extends TestCase
{
    use RefreshDatabase;

    private function aiSays(array $status): void
    {
        Http::fake(['http://ai.test/internal/v1/llm/status' => Http::response($status)]);
    }

    public function test_anyone_can_read_it_and_it_names_no_account(): void
    {
        config(['hiresense.privacy_contact' => 'privacy@example.test', 'hiresense.audit.retention_days' => 90, 'session.lifetime' => 120]);
        $this->aiSays(['enabled' => true, 'ready' => true, 'provider' => 'ollama', 'model' => 'llama3.2', 'message' => 'Ready']);

        $this->getJson('/api/v1/site')
            ->assertOk()
            ->assertExactJson(['data' => [
                'privacy_contact' => 'privacy@example.test',
                'activity_retention_days' => 90,
                'session_minutes' => 120,
                'ai_writing' => 'local',
                'ai_provider' => null,
                'question_ai_provider' => null,
            ]]);
    }

    public function test_a_hosted_model_is_named_because_resume_text_goes_to_it(): void
    {
        $this->aiSays(['enabled' => true, 'ready' => true, 'provider' => 'anthropic', 'model' => 'claude', 'message' => 'Ready']);

        $this->getJson('/api/v1/site')
            ->assertJsonPath('data.ai_writing', 'external')
            ->assertJsonPath('data.ai_provider', 'anthropic')
            ->assertJsonPath('data.privacy_contact', null);
    }

    public function test_ai_writing_switched_off(): void
    {
        $this->aiSays(['enabled' => false, 'ready' => false, 'provider' => null, 'model' => null, 'message' => 'Off']);

        $this->getJson('/api/v1/site')->assertJsonPath('data.ai_writing', 'off')->assertJsonPath('data.ai_provider', null);
    }

    public function test_an_ai_service_that_does_not_answer_is_unknown_not_off(): void
    {
        Http::fake(['http://ai.test/*' => Http::response('', 503)]);

        $this->getJson('/api/v1/site')->assertOk()->assertJsonPath('data.ai_writing', 'unknown');
    }
}
