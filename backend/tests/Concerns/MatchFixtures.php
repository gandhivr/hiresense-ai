<?php

namespace Tests\Concerns;

use App\Models\JobPosting;
use App\Models\User;

/** A published job and a realistic AI-service match response, shared by the analysis and application tests. */
trait MatchFixtures
{
    protected function publishedJob(
        array $required = ['Python', 'Django', 'FastAPI'],
        array $preferred = ['Redis'],
        ?User $recruiter = null,
    ): JobPosting {
        $recruiter ??= $this->recruiterWithOrg();
        $job = JobPosting::factory()->forRecruiter($recruiter)->published()->create([
            'title' => 'Backend Engineer (Python)',
            'description' => "Requirements:\n- Python\n- Django or FastAPI\nNice to have: Redis.",
        ]);
        $job->requirements()->createMany([
            ...array_map(fn ($s) => ['raw_text' => $s, 'requirement_type' => 'required'], $required),
            ...array_map(fn ($s) => ['raw_text' => $s, 'requirement_type' => 'preferred'], $preferred),
        ]);

        return $job;
    }

    /** A realistic MatchResponse: Python and Django shown, FastAPI covered by Django (either/or), Redis missing. */
    protected function matched(): array
    {
        $ev = [['text' => 'Built REST APIs in Python and Django.', 'section' => 'experience', 'page' => 1]];

        return [
            'score' => 72,
            'score_label' => 'estimated match',
            'score_version' => 'v1',
            'taxonomy_version' => '2026.12.3',
            'breakdown' => [
                ['signal' => 'required_skills', 'label' => 'Required skills', 'weight' => 0.5, 'applied_weight' => 0.625,
                    'included' => true, 'value' => 1.0, 'points' => 62.5, 'max_points' => 62.5,
                    'detail' => '2 of 2 shown with evidence; 1 either/or requirement counted once'],
                ['signal' => 'preferred_skills', 'label' => 'Preferred skills', 'weight' => 0.2, 'applied_weight' => 0.25,
                    'included' => true, 'value' => 0.0, 'points' => 0, 'max_points' => 25, 'detail' => '0 of 1 shown with evidence'],
                ['signal' => 'relevant_experience', 'label' => 'Relevant experience', 'weight' => 0.2, 'applied_weight' => 0,
                    'included' => false, 'value' => null, 'points' => 0, 'max_points' => 0, 'detail' => 'No responsibilities in the job.'],
                ['signal' => 'education', 'label' => 'Education', 'weight' => 0.1, 'applied_weight' => 0.125,
                    'included' => true, 'value' => 0.75, 'points' => 9.4, 'max_points' => 12.5, 'detail' => 'Asks for bachelor'],
            ],
            'findings' => [
                ['skill' => 'Python', 'requirement' => 'required', 'status' => 'matched', 'recognized' => true, 'via' => null,
                    'alternatives' => [], 'evidence' => $ev, 'note' => 'Shown in work experience.'],
                ['skill' => 'Django', 'requirement' => 'required', 'status' => 'matched', 'recognized' => true, 'via' => null,
                    'alternatives' => ['FastAPI'], 'evidence' => $ev, 'note' => 'Shown in work experience.'],
                ['skill' => 'FastAPI', 'requirement' => 'required', 'status' => 'missing', 'recognized' => true, 'via' => null,
                    'alternatives' => ['Django'], 'evidence' => [], 'note' => 'Not found, but the job accepts Django instead, which the resume shows.'],
                ['skill' => 'Redis', 'requirement' => 'preferred', 'status' => 'missing', 'recognized' => true, 'via' => null,
                    'alternatives' => [], 'evidence' => [], 'note' => 'Not found in the resume.'],
            ],
            'relevance_pairs' => [],
            'notes' => ['This is an estimate to help a person decide. It is never a pass or fail.'],
        ];
    }
}
