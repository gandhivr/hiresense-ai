<?php

namespace Database\Factories;

use App\Enums\JobStatus;
use App\Models\JobPosting;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JobPosting>
 */
class JobPostingFactory extends Factory
{
    protected $model = JobPosting::class;

    public function definition(): array
    {
        return [
            'title' => fake()->randomElement(['Python Developer', 'Laravel Developer', 'Data Analyst', 'Frontend Engineer']),
            'description' => fake()->paragraphs(3, true),
            'location_type' => 'remote',
            'location' => null,
            'experience_min_years' => 1,
            'status' => JobStatus::Draft,
        ];
    }

    /** A posting owned by the recruiter's organization. */
    public function forRecruiter(User $recruiter, ?Organization $org = null): static
    {
        $org ??= $recruiter->organization();

        return $this->state(fn () => ['organization_id' => $org->id, 'created_by' => $recruiter->id]);
    }

    public function published(): static
    {
        return $this->state(fn () => ['status' => JobStatus::Published, 'published_at' => now()]);
    }

    public function closed(): static
    {
        return $this->state(fn () => ['status' => JobStatus::Closed, 'published_at' => now()->subDay(), 'closed_at' => now()]);
    }

    /** A candidate's private job target. */
    public function targetOf(User $candidate): static
    {
        return $this->state(fn () => ['organization_id' => null, 'created_by' => $candidate->id, 'status' => JobStatus::Private]);
    }
}
