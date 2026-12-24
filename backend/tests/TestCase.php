<?php

namespace Tests;

use App\Enums\ParseStatus;
use App\Models\Organization;
use App\Models\Resume;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Tests never reach the real AI service: every call must be faked with Http::fake().
        Http::preventStrayRequests();
        config(['hiresense.ai_service.url' => 'http://ai.test', 'hiresense.ai_service.token' => str_repeat('t', 40)]);
    }

    /**
     * Make requests look like they come from the React SPA, so Sanctum treats them as
     * stateful (session + cookies), exactly as in the browser.
     */
    protected function fromSpa(): static
    {
        return $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
            'Accept' => 'application/json',
        ]);
    }

    /** A resume the AI service has already read: a header, an experience section and a few skills. */
    protected function parsedResume(User $owner, string $key = 'resumes/test/parsed.pdf'): Resume
    {
        $resume = new Resume(['original_filename' => 'Demo CV.pdf', 'mime_type' => 'application/pdf', 'file_size' => 2000]);
        $resume->forceFill([
            'user_id' => $owner->id,
            'storage_key' => $key,
            'parse_status' => ParseStatus::Parsed,
            'parser_version' => 'resume-1',
            'taxonomy_version' => '2026.12.3',
            'education_level' => 'bachelor',
            'certifications' => [],
            'parsed_at' => now(),
        ])->save();

        $resume->sections()->createMany([
            ['section_type' => 'header', 'heading' => null, 'extracted_text' => "Demo Person\ndemo@example.test", 'page_reference' => 1, 'position' => 0],
            ['section_type' => 'experience', 'heading' => 'Experience', 'extracted_text' => 'Built REST APIs in Python and Django.', 'page_reference' => 1, 'position' => 1],
        ]);
        $resume->skills()->createMany([
            ['name' => 'Python', 'source' => 'extracted', 'strength' => 'strong', 'mentions' => 2,
                'evidence' => [['text' => 'Built REST APIs in Python and Django.', 'section' => 'experience', 'page' => 1]]],
            ['name' => 'Django', 'source' => 'extracted', 'strength' => 'strong', 'mentions' => 1,
                'evidence' => [['text' => 'Built REST APIs in Python and Django.', 'section' => 'experience', 'page' => 1]]],
            ['name' => 'Excel', 'source' => 'extracted', 'strength' => 'weak', 'mentions' => 1,
                'evidence' => [['text' => 'Excel, Git', 'section' => 'skills', 'page' => 1]]],
        ]);

        return $resume;
    }

    protected function recruiterWithOrg(string $orgName = 'Acme Hiring'): User
    {
        $recruiter = User::factory()->recruiter()->create();
        Organization::create(['name' => $orgName])->members()->attach($recruiter->id, ['member_role' => 'owner']);

        return $recruiter;
    }
}
