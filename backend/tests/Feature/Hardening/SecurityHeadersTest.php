<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_answers_carry_security_headers_and_a_strict_policy(): void
    {
        $res = $this->actingAs(User::factory()->candidate()->create())->fromSpa()->getJson('/api/v1/me')->assertOk();

        $res->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
            ->assertHeaderMissing('Strict-Transport-Security'); // only over HTTPS

        // Errors too.
        $this->getJson('/api/v1/resumes/999999')->assertNotFound()->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_resume_pdfs_cant_be_framed_or_cached_and_keep_their_viewer(): void
    {
        Storage::fake('local');
        $candidate = User::factory()->candidate()->create();
        Storage::disk('local')->put('resumes/x/cv.pdf', "%PDF-1.4\n%%EOF\n");
        $resume = $this->parsedResume($candidate, 'resumes/x/cv.pdf');

        $res = $this->actingAs($candidate)->fromSpa()->get("/api/v1/resumes/{$resume->id}/file")->assertOk();

        $res->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderMissing('Content-Security-Policy');
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }

    public function test_other_websites_cant_read_api_answers(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:5173']]);

        // With one allowed origin the answer always names it, so a browser on another site
        // sees a mismatch and refuses to hand the response to that site's scripts.
        $allowed = $this->withHeaders(['Origin' => 'https://evil.example', 'Accept' => 'application/json'])
            ->getJson('/api/v1/me')
            ->headers->get('Access-Control-Allow-Origin');
        $this->assertNotContains($allowed, ['*', 'https://evil.example']);

        $this->withHeaders(['Origin' => 'http://localhost:5173'])
            ->getJson('/api/v1/me')
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
    }

    public function test_https_requests_get_hsts(): void
    {
        $this->actingAs(User::factory()->candidate()->create())
            ->withHeaders(['Origin' => 'https://localhost', 'Referer' => 'https://localhost/', 'Accept' => 'application/json'])
            ->get('https://localhost/api/v1/me')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
