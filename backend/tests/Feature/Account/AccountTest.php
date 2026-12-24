<?php

namespace Tests\Feature\Account;

use App\Models\Application;
use App\Models\ApplicationNote;
use App\Models\AuditLog;
use App\Models\JobPosting;
use App\Models\Organization;
use App\Models\Resume;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MatchFixtures;
use Tests\TestCase;
use ZipArchive;

/** The account page: name, password, "Download my data" and "Delete my account". */
class AccountTest extends TestCase
{
    use MatchFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
    }

    /** A fictional candidate with a resume file on disk. */
    private function candidateWithResume(string $name = 'Asha Fictional'): array
    {
        $candidate = User::factory()->candidate()->create(['name' => $name]);
        $key = "resumes/{$candidate->id}/cv.pdf";
        Storage::disk('local')->put($key, "%PDF-1.4\n%%EOF\n");

        return [$candidate, $this->parsedResume($candidate, $key)];
    }

    private function apply(User $candidate, Resume $resume, JobPosting $job): Application
    {
        $id = $this->actingAs($candidate)->fromSpa()
            ->postJson("/api/v1/jobs/{$job->id}/applications", ['resume_id' => $resume->id])
            ->assertCreated()->json('data.id');

        return Application::findOrFail($id);
    }

    private function note(User $recruiter, Application $application, string $body): void
    {
        $this->actingAs($recruiter)->fromSpa()
            ->postJson("/api/v1/applications/{$application->id}/notes", ['body' => $body])
            ->assertCreated();
    }

    /** @return array{files: list<string>, data: array<string, mixed>, json: string, readme: string} */
    private function unzip(TestResponse $response): array
    {
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[] = $zip->getNameIndex($i);
        }
        $json = $zip->getFromName('hiresense-data.json');
        $readme = $zip->getFromName('README.txt');
        $zip->close();
        @unlink($path); // a real response deletes it once sent

        sort($files, SORT_STRING | SORT_FLAG_CASE);

        return ['files' => $files, 'data' => json_decode($json, true), 'json' => $json, 'readme' => $readme];
    }

    public function test_the_page_shows_the_account_and_what_it_holds(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $this->apply($candidate, $resume, $this->publishedJob());

        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/account')
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Asha Fictional')
            ->assertJsonPath('data.user.email_verified', true)
            ->assertJsonPath('data.holdings.role', 'candidate')
            ->assertJsonPath('data.holdings.can_delete', true)
            ->assertJsonPath('data.holdings.resumes', 1)
            ->assertJsonPath('data.holdings.applications', 1)
            // The analysis an application makes is counted with the application, not twice.
            ->assertJsonPath('data.holdings.analyses', 0);

        $recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $this->publishedJob(recruiter: $recruiter);
        $this->actingAs($recruiter)->getJson('/api/v1/account')
            ->assertJsonPath('data.holdings.organization', 'Demo Hiring Co')
            ->assertJsonPath('data.holdings.colleagues', 0)
            ->assertJsonPath('data.holdings.jobs', 1);
    }

    public function test_the_name_can_be_changed(): void
    {
        $user = User::factory()->candidate()->create(['name' => 'Old Name']);

        $this->actingAs($user)->fromSpa()->patchJson('/api/v1/account', ['name' => ''])->assertJsonValidationErrors('name');
        $this->patchJson('/api/v1/account', ['name' => 'Asha Fictional'])
            ->assertOk()->assertJsonPath('data.name', 'Asha Fictional');

        $this->assertSame('Asha Fictional', $user->fresh()->name);
        $this->assertTrue(AuditLog::where('action', 'account.profile_updated')->where('user_id', $user->id)->exists());
    }

    public function test_changing_the_password_needs_the_current_one_and_a_new_one(): void
    {
        $user = User::factory()->candidate()->create();

        $this->actingAs($user)->fromSpa()->putJson('/api/v1/account/password', [
            'current_password' => 'not-it', 'password' => 'a-new-password', 'password_confirmation' => 'a-new-password',
        ])->assertJsonValidationErrors(['current_password' => 'That isn’t your current password.']);

        $this->putJson('/api/v1/account/password', [
            'current_password' => 'password', 'password' => 'password', 'password_confirmation' => 'password',
        ])->assertJsonValidationErrors(['password' => 'Choose a password that’s different from the current one.']);

        $this->putJson('/api/v1/account/password', [
            'current_password' => 'password', 'password' => 'short', 'password_confirmation' => 'short',
        ])->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_a_new_password_signs_out_other_devices_but_not_this_one(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->candidate()->create();
        $someoneElse = User::factory()->candidate()->create();
        $row = fn (string $id, int $userId) => ['id' => $id, 'user_id' => $userId, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => base64_encode(serialize([])), 'last_activity' => time()];
        DB::table('sessions')->insert([$row('phone-of-the-owner', $user->id), $row('laptop-of-someone-else', $someoneElse->id)]);
        $oldToken = $user->remember_token;

        $this->actingAs($user)->fromSpa()->putJson('/api/v1/account/password', [
            'current_password' => 'password', 'password' => 'a-new-password', 'password_confirmation' => 'a-new-password',
        ])->assertOk()->assertJsonPath('message', 'Password changed. Any other device signed in to this account has been signed out.');

        $user->refresh();
        $this->assertTrue(Hash::check('a-new-password', $user->password));
        $this->assertNotSame($oldToken, $user->remember_token); // "remember me" cookies stop working
        $this->assertFalse(DB::table('sessions')->where('id', 'phone-of-the-owner')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'laptop-of-someone-else')->exists());
        $this->assertTrue(AuditLog::where('action', 'auth.password_changed')->where('user_id', $user->id)->exists());

        $this->getJson('/api/v1/me')->assertOk(); // this browser is still signed in
    }

    public function test_a_candidate_can_delete_everything_including_files(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $recruiter = $this->recruiterWithOrg();
        $application = $this->apply($candidate, $resume, $this->publishedJob(recruiter: $recruiter));
        $this->note($recruiter, $application, 'Strong Django work.');
        $disk = Storage::disk('local');
        $disk->assertExists([$resume->storage_key, $application->resume_storage_key]);

        $this->actingAs($candidate)->fromSpa()->deleteJson('/api/v1/account', ['password' => 'not-it'])
            ->assertJsonValidationErrors(['password' => 'That isn’t your password.']);
        $this->assertModelExists($candidate);

        $this->deleteJson('/api/v1/account', ['password' => 'password'])->assertNoContent();

        $this->assertGuest('web');
        $this->assertModelMissing($candidate);
        $this->assertModelMissing($resume);
        $this->assertModelMissing($application); // the copy the hiring team received goes too
        $this->assertSame(0, ApplicationNote::count());
        $disk->assertMissing([$resume->storage_key, $application->resume_storage_key]);

        $log = AuditLog::where('action', 'account.deleted')->sole();
        $this->assertNull($log->user_id); // no account to point to
        $this->assertSame(['role' => 'candidate'], $log->properties);
        $this->assertModelExists($recruiter);
    }

    public function test_the_last_recruiter_takes_the_organization_and_its_applications_with_them(): void
    {
        $recruiter = $this->recruiterWithOrg('Solo Hiring Co');
        $org = $recruiter->organization();
        $job = $this->publishedJob(recruiter: $recruiter);
        [$candidate, $resume] = $this->candidateWithResume();
        $application = $this->apply($candidate, $resume, $job);

        $this->actingAs($recruiter)->fromSpa()->getJson('/api/v1/account')
            ->assertJsonPath('data.holdings.applications', 1);

        $this->deleteJson('/api/v1/account', ['password' => 'password'])->assertNoContent();

        $this->assertModelMissing($org);
        $this->assertModelMissing($job);
        $this->assertModelMissing($application);
        Storage::disk('local')->assertMissing($application->resume_storage_key);
        // The candidate keeps their account and their own resume.
        $this->assertModelExists($candidate);
        $this->assertModelExists($resume);
        Storage::disk('local')->assertExists($resume->storage_key);
    }

    public function test_with_a_colleague_the_jobs_move_to_them(): void
    {
        $recruiter = $this->recruiterWithOrg('Team Hiring Co');
        $org = $recruiter->organization();
        $colleague = User::factory()->recruiter()->create();
        $org->members()->attach($colleague->id, ['member_role' => 'member']);
        $job = $this->publishedJob(recruiter: $recruiter);
        [$candidate, $resume] = $this->candidateWithResume();
        $application = $this->apply($candidate, $resume, $job);
        $this->note($recruiter, $application, 'Invite to interview.');

        $this->actingAs($recruiter)->fromSpa()->getJson('/api/v1/account')
            ->assertJsonPath('data.holdings.colleagues', 1)
            ->assertJsonPath('data.holdings.applications', 0);

        $this->deleteJson('/api/v1/account', ['password' => 'password'])->assertNoContent();

        $this->assertModelExists($org);
        $this->assertSame($colleague->id, $job->fresh()->created_by);
        $this->assertSame('owner', $org->members()->whereKey($colleague->id)->first()->pivot->member_role);
        $this->assertModelExists($application);
        Storage::disk('local')->assertExists($application->resume_storage_key);
        // The note stays with the application, without a name.
        $this->assertNull(ApplicationNote::sole()->author_id);
    }

    public function test_the_only_admin_cannot_delete_their_account(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->fromSpa()->getJson('/api/v1/account')
            ->assertJsonPath('data.holdings.can_delete', false)
            ->assertJsonPath('data.holdings.other_admins', 0);
        $this->deleteJson('/api/v1/account', ['password' => 'password'])->assertJsonValidationErrors('account');
        $this->assertModelExists($admin);

        User::factory()->admin()->create();
        $this->deleteJson('/api/v1/account', ['password' => 'password'])->assertNoContent();
        $this->assertModelMissing($admin);
    }

    public function test_a_candidate_downloads_their_data_without_the_hiring_teams_notes(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        $recruiter = $this->recruiterWithOrg();
        $application = $this->apply($candidate, $resume, $this->publishedJob(recruiter: $recruiter));
        $this->note($recruiter, $application, 'Private note about the interview.');

        $response = $this->actingAs($candidate)->fromSpa()->get('/api/v1/account/export');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/zip')
            ->assertDownload('hiresense-data-'.now()->format('Y-m-d').'.zip');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        ['files' => $files, 'data' => $data, 'json' => $json, 'readme' => $readme] = $this->unzip($response);
        $this->assertSame([
            "applications/{$application->id}-demo-cv.pdf",
            'hiresense-data.json',
            'README.txt',
            "resumes/{$resume->id}-demo-cv.pdf",
        ], $files);
        $this->assertSame('hiresense-export-1', $data['format']);
        $this->assertSame($candidate->email, $data['account']['email']);
        $this->assertSame(['Python', 'Django', 'Excel'], array_column($data['resumes'][0]['skills'], 'name'));
        $this->assertSame('Backend Engineer (Python)', $data['applications'][0]['job_title']);
        $this->assertCount(1, $data['analyses']);

        // Where files sit on the server, and what the hiring team wrote, stay out.
        $this->assertStringNotContainsString($resume->storage_key, $json);
        $this->assertStringNotContainsString($application->resume_storage_key, $json);
        $this->assertStringNotContainsString('Private note', $json);
        $this->assertStringContainsString('Not included: notes the hiring team wrote', $readme);
        $this->assertTrue(AuditLog::where('action', 'account.exported')->where('user_id', $candidate->id)->exists());
    }

    public function test_a_recruiter_downloads_their_jobs_and_notes_but_no_resumes(): void
    {
        $recruiter = $this->recruiterWithOrg('Demo Hiring Co');
        $job = $this->publishedJob(recruiter: $recruiter);
        [$candidate, $resume] = $this->candidateWithResume();
        $application = $this->apply($candidate, $resume, $job);
        $this->note($recruiter, $application, 'Strong Django work.');

        $response = $this->actingAs($recruiter)->fromSpa()->get('/api/v1/account/export')->assertOk();

        ['files' => $files, 'data' => $data, 'json' => $json] = $this->unzip($response);
        $this->assertSame(['hiresense-data.json', 'README.txt'], $files);
        $this->assertSame('Demo Hiring Co', $data['organizations'][0]['name']);
        $this->assertSame(1, $data['jobs'][0]['applications']);
        $this->assertSame('Strong Django work.', $data['notes_written'][0]['text']);
        $this->assertStringNotContainsString($candidate->email, $json);
        $this->assertStringNotContainsString('Built REST APIs', $json);
    }

    public function test_a_missing_file_is_named_in_the_readme_instead_of_failing(): void
    {
        [$candidate, $resume] = $this->candidateWithResume();
        Storage::disk('local')->delete($resume->storage_key);

        $response = $this->actingAs($candidate)->fromSpa()->get('/api/v1/account/export')->assertOk();

        ['files' => $files, 'readme' => $readme] = $this->unzip($response);
        $this->assertSame(['hiresense-data.json', 'README.txt'], $files);
        $this->assertStringContainsString("resumes/{$resume->id}-demo-cv.pdf", $readme);
    }

    public function test_signed_out_visitors_get_nothing(): void
    {
        $this->fromSpa()->getJson('/api/v1/account')->assertUnauthorized();
        $this->getJson('/api/v1/account/export')->assertUnauthorized();
        $this->deleteJson('/api/v1/account', ['password' => 'password'])->assertUnauthorized();
        $this->assertSame(0, Organization::count());
    }
}
