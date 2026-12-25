<?php

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** `php artisan hiresense:database-doc` writes docs/database.md from the migrated schema. */
class DatabaseDocTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_documents_the_apps_own_tables_and_their_keys(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dbdoc');

        try {
            $this->artisan('hiresense:database-doc', ['--path' => $path])->assertSuccessful();
            $md = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }

        $this->assertStringContainsString("```mermaid\nerDiagram", $md);
        $this->assertStringContainsString('job_postings ||--o{ applications : "job_posting_id"', $md);
        $this->assertStringContainsString('### `audit_logs`', $md);
        // 19 through phase 9, and 5 for assessments (phase 10).
        $this->assertSame(24, substr_count($md, "\n### `"));
        $this->assertStringContainsString('assessment_rounds ||--o{ assessment_attempts : "assessment_round_id"', $md);
        // Laravel's own tables are left out.
        $this->assertStringNotContainsString('### `sessions`', $md);
        $this->assertStringNotContainsString('### `jobs`', $md);
    }
}
