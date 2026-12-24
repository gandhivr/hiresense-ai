<?php

namespace Tests\Feature\Resumes;

use App\Enums\ParseStatus;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The candidate reviews and corrects the skills read from their resume. */
class ResumeSkillTest extends TestCase
{
    use RefreshDatabase;

    private function skillId($resume, string $name): int
    {
        return $resume->skills()->where('name', $name)->value('id');
    }

    public function test_the_resume_shows_what_was_read_from_it(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);

        $this->actingAs($candidate)->fromSpa()->getJson("/api/v1/resumes/{$resume->id}")
            ->assertOk()
            ->assertJsonCount(3, 'data.skills')
            ->assertJsonPath('data.skills.0.name', 'Python')
            ->assertJsonPath('data.skills.0.source', 'extracted')
            ->assertJsonPath('data.skills.0.hidden', false)
            ->assertJsonPath('data.sections.1.heading', 'Experience');

        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/resumes')
            ->assertJsonPath('data.0.skills_count', 3)
            ->assertJsonMissingPath('data.0.skills');
    }

    public function test_added_skills_are_matched_to_the_skill_list(): void
    {
        $pg = Skill::create(['canonical_name' => 'PostgreSQL', 'category' => 'database']);
        $pg->aliases()->create(['alias' => 'postgres', 'is_exact' => false]);
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);

        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/skills", ['name' => '  postgres '])
            ->assertCreated()
            ->assertJsonPath('data.name', 'PostgreSQL')
            ->assertJsonPath('data.category', 'database')
            ->assertJsonPath('data.source', 'candidate')
            ->assertJsonPath('data.recognized', true)
            ->assertJsonPath('data.evidence', []);

        // Not in the skill list: kept as typed, matched word for word later.
        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/skills", ['name' => 'Inventory forecasting'])
            ->assertCreated()
            ->assertJsonPath('data.recognized', false);

        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/skills", ['name' => 'python'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_a_found_skill_can_be_marked_not_right_and_restored(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $excel = $this->skillId($resume, 'Excel');

        $this->actingAs($candidate)->fromSpa()->patchJson("/api/v1/resumes/{$resume->id}/skills/{$excel}", ['hidden' => true])
            ->assertOk()->assertJsonPath('data.hidden', true);
        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/resumes')->assertJsonPath('data.0.skills_count', 2);

        // Typing it back in restores it with its evidence, rather than adding a copy without any.
        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/skills", ['name' => 'Excel'])
            ->assertOk()
            ->assertJsonPath('data.hidden', false)
            ->assertJsonPath('data.source', 'extracted')
            ->assertJsonPath('data.evidence.0.text', 'Excel, Git');
    }

    public function test_every_left_out_skill_can_be_put_back_at_once(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $resume->skills()->whereIn('name', ['Python', 'Excel'])->update(['hidden_at' => now()]);
        $other = User::factory()->candidate()->create();

        $this->actingAs($other)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/skills/restore")->assertNotFound();
        $this->assertSame(2, $resume->skills()->whereNotNull('hidden_at')->count());

        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/skills/restore")
            ->assertOk()->assertJsonPath('restored', 2);
        $this->assertSame(0, $resume->skills()->whereNotNull('hidden_at')->count());
        $this->actingAs($candidate)->fromSpa()->getJson('/api/v1/resumes')->assertJsonPath('data.0.skills_count', 3);
    }

    public function test_added_skills_are_removed_and_found_skills_are_hidden(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $added = $resume->skills()->create(['name' => 'Go', 'source' => 'candidate']);
        $python = $this->skillId($resume, 'Python');

        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/resumes/{$resume->id}/skills/{$python}")
            ->assertUnprocessable();
        $this->actingAs($candidate)->fromSpa()->patchJson("/api/v1/resumes/{$resume->id}/skills/{$added->id}", ['hidden' => true])
            ->assertUnprocessable();

        $this->actingAs($candidate)->fromSpa()->deleteJson("/api/v1/resumes/{$resume->id}/skills/{$added->id}")->assertNoContent();
        $this->assertDatabaseMissing('candidate_skills', ['id' => $added->id]);
    }

    public function test_skills_cannot_be_changed_before_the_resume_is_read(): void
    {
        $candidate = User::factory()->candidate()->create();
        $resume = $this->parsedResume($candidate);
        $resume->forceFill(['parse_status' => ParseStatus::Parsing])->save();

        $this->actingAs($candidate)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/skills", ['name' => 'Go'])
            ->assertUnprocessable()->assertJsonValidationErrors('resume');
    }

    public function test_other_people_cannot_see_or_change_the_skills(): void
    {
        $owner = User::factory()->candidate()->create();
        $resume = $this->parsedResume($owner);
        $python = $this->skillId($resume, 'Python');
        $other = User::factory()->candidate()->create();
        $theirs = $this->parsedResume($other, 'resumes/test/other.pdf');

        $this->actingAs($other)->fromSpa()->getJson("/api/v1/resumes/{$resume->id}")->assertNotFound();
        $this->actingAs($other)->fromSpa()->postJson("/api/v1/resumes/{$resume->id}/skills", ['name' => 'Go'])->assertNotFound();
        $this->actingAs($other)->fromSpa()->patchJson("/api/v1/resumes/{$resume->id}/skills/{$python}", ['hidden' => true])->assertNotFound();
        // Their own resume id with someone else's skill id: the skill must belong to that resume.
        $this->actingAs($other)->fromSpa()->patchJson("/api/v1/resumes/{$theirs->id}/skills/{$python}", ['hidden' => true])->assertNotFound();

        $this->assertNull($resume->skills()->find($python)->hidden_at);
    }
}
