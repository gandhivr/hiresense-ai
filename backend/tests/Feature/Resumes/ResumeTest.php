<?php

namespace Tests\Feature\Resumes;

use App\Enums\ParseStatus;
use App\Jobs\ParseResume;
use App\Models\Resume;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResumeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake(); // reading the file is covered in ResumeParsingTest
    }

    private function pdf(string $name = 'Asha CV.pdf', int $bytes = 2000): UploadedFile
    {
        $body = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n".str_repeat('%', max(0, $bytes - 60))."\n%%EOF\n";

        return UploadedFile::fake()->createWithContent($name, $body);
    }

    private function upload(User $user, UploadedFile $file)
    {
        return $this->actingAs($user)->fromSpa()->post('/api/v1/resumes', ['file' => $file]);
    }

    public function test_candidate_uploads_a_pdf_to_private_storage(): void
    {
        $candidate = User::factory()->candidate()->create();

        $res = $this->upload($candidate, $this->pdf());

        $res->assertCreated()
            ->assertJsonPath('data.original_filename', 'Asha CV.pdf')
            ->assertJsonPath('data.parse_status', 'pending')
            ->assertJsonMissingPath('data.storage_key');

        $resume = Resume::firstOrFail();
        $this->assertSame(ParseStatus::Pending, $resume->parse_status);
        // Stored under a random name, not the user's filename.
        $this->assertStringStartsWith("resumes/{$candidate->id}/", $resume->storage_key);
        $this->assertStringNotContainsString('Asha', $resume->storage_key);
        Storage::disk('local')->assertExists($resume->storage_key);
        Queue::assertPushed(ParseResume::class, fn (ParseResume $job) => $job->resumeId === $resume->id
            && $job->storageKey === $resume->storage_key);
    }

    public function test_non_pdf_content_is_rejected_even_with_pdf_extension(): void
    {
        $candidate = User::factory()->candidate()->create();
        $fake = UploadedFile::fake()->createWithContent('cv.pdf', "<?php echo 'not a pdf'; ?>");

        $this->upload($candidate, $fake)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('resumes', 0);
    }

    public function test_wrong_extension_is_rejected(): void
    {
        $candidate = User::factory()->candidate()->create();
        $file = UploadedFile::fake()->createWithContent('cv.exe', "%PDF-1.4\n%%EOF\n");

        $this->upload($candidate, $file)->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_files_over_5mb_are_rejected(): void
    {
        $candidate = User::factory()->candidate()->create();

        $this->upload($candidate, $this->pdf('big.pdf', 5 * 1024 * 1024 + 2048))
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'The resume must be 5 MB or smaller.');
    }

    public function test_candidate_can_keep_at_most_five_resumes(): void
    {
        $candidate = User::factory()->candidate()->create();
        for ($i = 1; $i <= 5; $i++) {
            $this->upload($candidate, $this->pdf("cv{$i}.pdf"))->assertCreated();
        }

        $this->upload($candidate, $this->pdf('cv6.pdf'))->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_list_shows_only_own_resumes(): void
    {
        $mine = User::factory()->candidate()->create();
        $theirs = User::factory()->candidate()->create();
        $this->upload($mine, $this->pdf('mine.pdf'));
        $this->upload($theirs, $this->pdf('theirs.pdf'));

        $this->actingAs($mine)->fromSpa()->getJson('/api/v1/resumes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.original_filename', 'mine.pdf');
    }

    public function test_owner_can_view_the_file_inline(): void
    {
        $candidate = User::factory()->candidate()->create();
        $id = $this->upload($candidate, $this->pdf())->json('data.id');

        $res = $this->actingAs($candidate)->fromSpa()->get("/api/v1/resumes/{$id}/file");

        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $res->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
    }

    public function test_other_users_get_404_for_every_resume_action(): void
    {
        $owner = User::factory()->candidate()->create();
        $intruder = User::factory()->candidate()->create();
        $id = $this->upload($owner, $this->pdf())->json('data.id');

        $as = $this->actingAs($intruder)->fromSpa();
        $as->getJson("/api/v1/resumes/{$id}")->assertNotFound();
        $as->get("/api/v1/resumes/{$id}/file")->assertNotFound();
        $as->post("/api/v1/resumes/{$id}/replace", ['file' => $this->pdf('evil.pdf')])->assertNotFound();
        $as->deleteJson("/api/v1/resumes/{$id}")->assertNotFound();

        $this->assertDatabaseHas('resumes', ['id' => $id, 'original_filename' => 'Asha CV.pdf']);
    }

    public function test_recruiters_cannot_reach_resume_endpoints(): void
    {
        $owner = User::factory()->candidate()->create();
        $id = $this->upload($owner, $this->pdf())->json('data.id');

        $this->actingAs($this->recruiterWithOrg())->fromSpa()->get("/api/v1/resumes/{$id}/file")->assertForbidden();
    }

    public function test_replace_swaps_the_file_and_resets_parsing(): void
    {
        $candidate = User::factory()->candidate()->create();
        $id = $this->upload($candidate, $this->pdf('old.pdf'))->json('data.id');
        $resume = Resume::findOrFail($id);
        $oldKey = $resume->storage_key;
        $resume->parse_status = ParseStatus::Parsed;
        $resume->save();
        $resume->sections()->create(['section_type' => 'skills', 'extracted_text' => 'Python']);
        $resume->skills()->create(['name' => 'Python', 'source' => 'extracted', 'strength' => 'weak']);
        $resume->skills()->create(['name' => 'Go', 'source' => 'candidate']);

        $this->actingAs($candidate)->fromSpa()->post("/api/v1/resumes/{$id}/replace", ['file' => $this->pdf('new.pdf')])
            ->assertOk()
            ->assertJsonPath('data.original_filename', 'new.pdf')
            ->assertJsonPath('data.parse_status', 'pending');

        $resume->refresh();
        $this->assertNotSame($oldKey, $resume->storage_key);
        Storage::disk('local')->assertMissing($oldKey);
        Storage::disk('local')->assertExists($resume->storage_key);
        $this->assertSame(0, $resume->sections()->count());
        $this->assertSame(0, $resume->skills()->count(), 'corrections to the old file are dropped');
        Queue::assertPushed(ParseResume::class, fn (ParseResume $job) => $job->storageKey === $resume->storage_key);
    }

    public function test_delete_removes_record_and_file(): void
    {
        $candidate = User::factory()->candidate()->create();
        $id = $this->upload($candidate, $this->pdf())->json('data.id');
        $key = Resume::findOrFail($id)->storage_key;

        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/resumes/{$id}")->assertNoContent();

        $this->assertDatabaseMissing('resumes', ['id' => $id]);
        Storage::disk('local')->assertMissing($key);
    }

    public function test_control_characters_are_stripped_from_filenames(): void
    {
        $candidate = User::factory()->candidate()->create();

        $this->upload($candidate, $this->pdf("../../evil\x07name.pdf"))
            ->assertCreated()
            ->assertJsonPath('data.original_filename', 'evilname.pdf');
    }
}
