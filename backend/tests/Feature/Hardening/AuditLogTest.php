<?php

namespace Tests\Feature\Hardening;

use App\Enums\AuditAction;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\JobPosting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MatchFixtures;
use Tests\TestCase;

/** The activity log: what is recorded, by whom, and what is never written into it. */
class AuditLogTest extends TestCase
{
    use MatchFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
    }

    private function last(AuditAction $action): AuditLog
    {
        return AuditLog::where('action', $action->value)->latest('id')->firstOrFail();
    }

    /** The whole row as text, to check that personal data never ends up in it. */
    private function rowText(AuditLog $log): string
    {
        return json_encode($log->getAttributes(), JSON_UNESCAPED_UNICODE);
    }

    public function test_sign_in_events_are_logged_without_the_typed_email(): void
    {
        $user = User::factory()->candidate()->create(['email' => 'priya.demo@example.test']);

        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'priya.demo@example.test', 'password' => 'wrong'])->assertUnprocessable();
        $failed = $this->last(AuditAction::LoginFailed);
        $this->assertNull($failed->user_id);
        $this->assertSame('user', $failed->subject_type);
        $this->assertSame($user->id, $failed->subject_id);
        $this->assertSame(['reason' => 'wrong_password'], $failed->properties);
        $this->assertNotNull($failed->ip_address);

        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'nobody.demo@example.test', 'password' => 'wrong'])->assertUnprocessable();
        $unknown = $this->last(AuditAction::LoginFailed);
        $this->assertNull($unknown->subject_id);
        $this->assertSame(['reason' => 'unknown_account'], $unknown->properties);
        $this->assertStringNotContainsString('nobody.demo', $this->rowText($unknown));

        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'priya.demo@example.test', 'password' => 'password'])->assertOk();
        $this->assertSame($user->id, $this->last(AuditAction::LoggedIn)->user_id);
        $this->assertSame('candidate', $this->last(AuditAction::LoggedIn)->actor_role);

        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertSame($user->id, $this->last(AuditAction::LoggedOut)->user_id);

        foreach (AuditLog::all() as $log) {
            $this->assertStringNotContainsString('priya.demo@example.test', $this->rowText($log));
        }
    }

    public function test_suspended_sign_in_and_registration_are_logged(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', [
            'name' => 'Meera Demo', 'email' => 'meera.demo@example.test',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1', 'role' => 'candidate',
        ])->assertCreated();
        $registered = $this->last(AuditAction::Registered);
        $this->assertSame($registered->user_id, $registered->subject_id);
        $this->assertSame(['role' => 'candidate'], $registered->properties);

        $suspended = User::factory()->candidate()->create(['email' => 'held.demo@example.test']);
        $suspended->forceFill(['status' => 'suspended'])->save();
        $this->app['auth']->forgetGuards();
        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'held.demo@example.test', 'password' => 'password'])->assertUnprocessable();
        $log = $this->last(AuditAction::LoginFailed);
        $this->assertNull($log->user_id);
        $this->assertSame($suspended->id, $log->subject_id);
        $this->assertSame(['reason' => 'suspended'], $log->properties);
    }

    public function test_resume_events_record_the_size_but_not_the_file_name(): void
    {
        $candidate = User::factory()->candidate()->create();
        $pdf = UploadedFile::fake()->createWithContent('Asha Demo Resume.pdf', "%PDF-1.4\n".str_repeat('%', 3000)."\n%%EOF\n");

        $id = $this->actingAs($candidate)->fromSpa()->postJson('/api/v1/resumes', ['file' => $pdf])->assertCreated()->json('data.id');
        $uploaded = $this->last(AuditAction::ResumeUploaded);
        $this->assertSame($candidate->id, $uploaded->user_id);
        $this->assertSame(['resume', $id], [$uploaded->subject_type, $uploaded->subject_id]);
        $this->assertSame(['size_kb' => 3], $uploaded->properties);
        $this->assertStringNotContainsString('Asha', $this->rowText($uploaded));

        $this->deleteJson("/api/v1/resumes/{$id}")->assertNoContent();
        $this->assertSame($id, $this->last(AuditAction::ResumeDeleted)->subject_id);
    }

    public function test_the_hiring_teams_actions_are_logged_and_notes_are_not_copied(): void
    {
        $recruiter = $this->recruiterWithOrg();
        $candidate = User::factory()->candidate()->create();
        $key = "resumes/{$candidate->id}/cv.pdf";
        Storage::disk('local')->put($key, "%PDF-1.4\nfictional\n%%EOF\n");
        $resume = $this->parsedResume($candidate, $key);
        $job = $this->publishedJob(recruiter: $recruiter);

        $appId = $this->actingAs($candidate)->fromSpa()
            ->postJson("/api/v1/jobs/{$job->id}/applications", ['resume_id' => $resume->id])->assertCreated()->json('data.id');
        $this->assertSame(['job_id' => $job->id], $this->last(AuditAction::ApplicationSubmitted)->properties);

        // The candidate opening their own copy isn't logged; the hiring team opening it is.
        $this->get("/api/v1/applications/{$appId}/resume")->assertOk();
        $this->assertSame(0, AuditLog::where('action', AuditAction::ApplicationResumeViewed->value)->count());

        $this->actingAs($recruiter);
        $this->get("/api/v1/applications/{$appId}/resume")->assertOk();
        $viewed = $this->last(AuditAction::ApplicationResumeViewed);
        $this->assertSame([$recruiter->id, 'recruiter', $appId], [$viewed->user_id, $viewed->actor_role, $viewed->subject_id]);

        $noteText = 'Strong Django project, ask about tests.';
        $this->patchJson("/api/v1/applications/{$appId}/status", ['stage' => 'interview', 'note' => $noteText])->assertOk();
        $this->assertSame(['from' => 'applied', 'to' => 'interview'], $this->last(AuditAction::ApplicationStageChanged)->properties);
        $note = $this->last(AuditAction::ApplicationNoteAdded);
        $this->assertSame(['length' => mb_strlen($noteText)], $note->properties);
        $this->assertStringNotContainsString('Django', $this->rowText($note));

        // Same stage again with no note: nothing changed, nothing logged.
        $this->patchJson("/api/v1/applications/{$appId}/status", ['stage' => 'interview'])->assertOk();
        $this->assertSame(1, AuditLog::where('action', AuditAction::ApplicationStageChanged->value)->count());

        $this->actingAs($candidate)->postJson("/api/v1/applications/{$appId}/withdraw")->assertOk();
        $this->assertSame($appId, $this->last(AuditAction::ApplicationWithdrawn)->subject_id);
        $this->assertSame(Application::find($appId)->job_posting_id, $this->last(AuditAction::ApplicationWithdrawn)->properties['job_id']);
    }

    public function test_job_lifecycle_is_logged(): void
    {
        $recruiter = $this->recruiterWithOrg();
        $payload = ['title' => 'Data Engineer', 'description' => 'Build and run data pipelines in Python for the analytics team, with tests.', 'location_type' => 'remote', 'required_skills' => ['Python'], 'preferred_skills' => []];

        $id = $this->actingAs($recruiter)->fromSpa()->postJson('/api/v1/jobs', $payload)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/jobs/{$id}/publish")->assertOk();
        $this->postJson("/api/v1/jobs/{$id}/close")->assertOk();

        $actions = AuditLog::where('subject_type', 'job_posting')->where('subject_id', $id)->orderBy('id')->pluck('action')->map->value->all();
        $this->assertSame(['job.created', 'job.published', 'job.closed'], $actions);
        $this->assertSame(['title' => 'Data Engineer'], $this->last(AuditAction::JobCreated)->properties);

        $draft = $this->postJson('/api/v1/jobs', $payload)->json('data.id');
        $this->deleteJson("/api/v1/jobs/{$draft}")->assertNoContent();
        $this->assertSame($draft, $this->last(AuditAction::JobDeleted)->subject_id);
        $this->assertNull(JobPosting::find($draft));
    }

    public function test_entries_cant_be_edited_and_old_ones_are_pruned(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->fromSpa()->postJson('/api/v1/auth/logout')->assertNoContent();
        $log = $this->last(AuditAction::LoggedOut);

        $log->forceFill(['action' => AuditAction::UserSuspended])->save();
        $this->assertSame('auth.logout', AuditLog::find($log->id)->action->value);

        config(['hiresense.audit.retention_days' => 90]);
        AuditLog::whereKey($log->id)->update(['created_at' => now()->subDays(91)]);
        $this->artisan('model:prune', ['--model' => [AuditLog::class]])->assertSuccessful();
        $this->assertNull(AuditLog::find($log->id));
    }
}
