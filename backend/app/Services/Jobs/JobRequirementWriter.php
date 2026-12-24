<?php

namespace App\Services\Jobs;

use App\Enums\RequirementType;
use App\Models\JobPosting;
use App\Models\JobRequirement;
use App\Services\Skills\SkillResolver;
use Illuminate\Support\Facades\DB;

/**
 * Replaces a job's required/preferred skills, resolving each to the taxonomy.
 * Duplicates collapse after resolving ("JS" + "JavaScript" become one), and when a skill
 * is listed as both required and preferred, required wins.
 */
class JobRequirementWriter
{
    public function __construct(private readonly SkillResolver $resolver) {}

    /**
     * @param  list<string>  $required
     * @param  list<string>  $preferred
     */
    public function sync(JobPosting $job, array $required, array $preferred): void
    {
        $resolved = $this->resolver->resolveMany([...$required, ...$preferred]);

        $rows = [];
        $seen = [];
        $lists = [RequirementType::Required->value => $required, RequirementType::Preferred->value => $preferred];

        foreach ($lists as $type => $inputs) {
            foreach ($inputs as $input) {
                $match = $resolved[SkillResolver::key((string) $input)] ?? null;
                if ($match === null) {
                    continue;
                }
                $dedupeKey = mb_strtolower($match['name']);
                if (isset($seen[$dedupeKey])) {
                    continue;
                }
                $seen[$dedupeKey] = true;
                $rows[] = [
                    'skill_id' => $match['skill_id'],
                    'raw_text' => $match['name'],
                    'requirement_type' => $type,
                ];
            }
        }

        DB::transaction(function () use ($job, $rows) {
            JobRequirement::where('job_posting_id', $job->id)->delete();
            $job->requirements()->createMany($rows);
        });

        $job->unsetRelation('requirements');
    }
}
