<?php

namespace App\Services\Ai;

use App\Enums\RequirementType;
use App\Models\CandidateSkill;
use App\Models\JobPosting;
use App\Models\Resume;
use App\Models\ResumeSection;
use Illuminate\Support\Str;

/**
 * Builds the body of POST /internal/v1/match from stored data.
 *
 * - Skills the candidate marked "not right" are left out; skills they added are sent with
 *   source "candidate" (no evidence, so they count as listed only).
 * - The header section (name and contact lines) is not sent: matching doesn't need it.
 * - The job's skill lists come from what the recruiter (or candidate) entered. Either/or
 *   groups, responsibilities and the education requirement are read by the service from
 *   the description.
 */
class MatchPayload
{
    /** @return array<string, mixed> */
    public static function build(Resume $resume, JobPosting $job): array
    {
        $skills = $resume->skills
            ->filter(fn (CandidateSkill $s) => $s->hidden_at === null)
            ->take(500)
            ->map(fn (CandidateSkill $s) => [
                'name' => $s->name,
                'category' => $s->category,
                'strength' => $s->strength === 'strong' ? 'strong' : 'weak',
                'mentions' => max(1, $s->mentions),
                'source' => $s->source->value,
                'evidence' => $s->evidence ?? [],
            ])
            ->values()
            ->all();

        $sections = $resume->sections
            ->reject(fn (ResumeSection $s) => $s->section_type === 'header')
            ->take(60)
            ->map(fn (ResumeSection $s) => [
                'type' => $s->section_type,
                'text' => Str::limit($s->extracted_text, 60000, ''),
                'page' => $s->page_reference,
            ])
            ->values()
            ->all();

        return [
            'resume' => [
                'skills' => $skills,
                'sections' => $sections,
                'education' => [
                    'highest_level' => $resume->education_level,
                    'certifications' => array_slice($resume->certifications ?? [], 0, 30),
                ],
            ],
            'job' => [
                'required_skills' => array_slice($job->skillNames(RequirementType::Required), 0, 60),
                'preferred_skills' => array_slice($job->skillNames(RequirementType::Preferred), 0, 60),
                'description' => Str::limit($job->description, 20000, ''),
            ],
        ];
    }
}
