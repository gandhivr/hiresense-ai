<?php

namespace Database\Seeders;

use App\Enums\JobStatus;
use App\Enums\Role;
use App\Models\JobPosting;
use App\Models\Organization;
use App\Models\User;
use App\Services\Jobs\JobRequirementWriter;
use Illuminate\Database\Seeder;

/**
 * The skill taxonomy, plus fictional demo accounts and jobs for your own computer. Password for
 * every demo account: "password". In production the demo part is skipped unless
 * HIRESENSE_DEMO_DATA=true (config hiresense.demo.allowed): never on a public server.
 *
 * No model factories here: they need Faker, a dev-only package the Docker image doesn't install.
 * `php artisan hiresense:demo-data` builds the fuller demo story on top of this.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(SkillSeeder::class);

        if (! config('hiresense.demo.allowed')) {
            $this->command?->warn('Skipped the demo accounts: demo data is off in production (HIRESENSE_DEMO_DATA).');
            $this->command?->line('Create the first admin with: php artisan hiresense:create-admin');

            return;
        }

        self::account(Role::Admin, 'Demo Admin', 'admin@hiresense.test');

        $candidate = self::account(Role::Candidate, 'Asha Demo', 'candidate@hiresense.test');
        $candidate->candidateProfile()->create(['headline' => 'Junior Python Developer']);

        $recruiter = self::account(Role::Recruiter, 'Ravi Demo', 'recruiter@hiresense.test');
        $org = Organization::create(['name' => 'Demo Tech Pvt Ltd', 'website' => 'https://example.com']);
        $org->members()->attach($recruiter->id, ['member_role' => 'owner']);

        $this->demoJobs($recruiter, $org);
    }

    /** A fictional demo account with the password "password", ready to sign in. */
    public static function account(Role $role, string $name, string $email): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => 'password', // hashed by the model's cast
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    private function demoJobs(User $recruiter, Organization $org): void
    {
        $writer = app(JobRequirementWriter::class);

        $jobs = [
            [
                'title' => 'Python Developer',
                'status' => JobStatus::Published,
                'location_type' => 'hybrid',
                'location' => 'Ahmedabad',
                'experience_min_years' => 1,
                'description' => "We are looking for a Python Developer to build and maintain REST APIs and data tools.\n\n"
                    ."Responsibilities:\n- Design and build REST APIs with FastAPI or Django\n- Write clean, tested Python code\n"
                    ."- Work with PostgreSQL databases and write efficient SQL\n- Collaborate with frontend developers using Git\n\n"
                    ."Requirements:\n- Strong Python skills\n- Experience with Django or FastAPI\n- Good knowledge of SQL\n\n"
                    ."Nice to have:\n- Docker\n- AWS\n- Experience with Pandas",
                'required' => ['Python', 'Django', 'REST API', 'SQL', 'Git'],
                'preferred' => ['FastAPI', 'Docker', 'AWS', 'Pandas'],
            ],
            [
                'title' => 'Laravel Developer',
                'status' => JobStatus::Published,
                'location_type' => 'remote',
                'location' => null,
                'experience_min_years' => 2,
                'description' => "Join our product team to build web applications with Laravel and Vue.\n\n"
                    ."Responsibilities:\n- Build features in Laravel, including APIs and queue jobs\n- Write PHPUnit tests\n"
                    ."- Optimise MySQL queries\n\nRequirements: PHP, Laravel, MySQL, Git.\nNice to have: Vue.js, Redis, Docker.",
                'required' => ['PHP', 'Laravel', 'MySQL', 'Git'],
                'preferred' => ['Vue.js', 'Redis', 'Docker', 'PHPUnit'],
            ],
            [
                'title' => 'Junior Data Analyst',
                'status' => JobStatus::Draft,
                'location_type' => 'onsite',
                'location' => 'Ahmedabad',
                'experience_min_years' => 0,
                'description' => "Draft posting. Analyse business data, build dashboards in Power BI and present findings.\n"
                    .'Requirements: SQL, Excel, Python (Pandas). Nice to have: Tableau, Statistics.',
                'required' => ['SQL', 'Excel', 'Python', 'Pandas'],
                'preferred' => ['Power BI', 'Tableau', 'Statistics'],
            ],
        ];

        foreach ($jobs as $data) {
            $job = new JobPosting([
                'title' => $data['title'],
                'description' => $data['description'],
                'location_type' => $data['location_type'],
                'location' => $data['location'],
                'experience_min_years' => $data['experience_min_years'],
            ]);
            $job->organization_id = $org->id;
            $job->created_by = $recruiter->id;
            $job->status = $data['status'];
            $job->published_at = $data['status'] === JobStatus::Published ? now() : null;
            $job->save();
            $writer->sync($job, $data['required'], $data['preferred']);
        }
    }
}
