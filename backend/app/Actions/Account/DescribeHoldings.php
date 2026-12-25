<?php

namespace App\Actions\Account;

use App\Enums\Role;
use App\Models\AiGeneration;
use App\Models\AnalysisRun;
use App\Models\Application;
use App\Models\ApplicationNote;
use App\Models\AssessmentAttempt;
use App\Models\JobPosting;
use App\Models\User;

/**
 * What an account holds, as counts: shown before someone deletes it, so they know what goes
 * and what stays. DeleteAccount follows the same rules.
 */
final class DescribeHoldings
{
    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $base = [
            'role' => $user->role->value,
            'can_delete' => DeleteAccount::blockedReason($user) === null,
            'blocked_reason' => DeleteAccount::blockedReason($user),
            // The activity log keeps what happened and when (no content) after an account goes.
            'activity_retention_days' => (int) config('hiresense.audit.retention_days'),
        ];

        return $base + match ($user->role) {
            Role::Candidate => [
                'resumes' => $user->resumes()->count(),
                'analyses' => AnalysisRun::where('user_id', $user->id)->whereNull('application_id')->count(),
                'applications' => $user->applications()->count(),
                // Invitations and answers go with the applications.
                'assessments' => AssessmentAttempt::whereIn('application_id', $user->applications()->select('id'))->count(),
                'job_targets' => $user->jobTargets()->count(),
                'ai_writing' => AiGeneration::where('user_id', $user->id)->count(),
            ],
            Role::Recruiter => $this->recruiter($user),
            Role::Admin => [
                'other_admins' => self::otherActiveAdmins($user),
            ],
        };
    }

    /** @return array<string, mixed> */
    private function recruiter(User $user): array
    {
        $org = $user->organization();
        $colleagues = $org ? $org->members()->whereKeyNot($user->id)->count() : 0;
        $jobs = JobPosting::where('created_by', $user->id);

        return [
            'organization' => $org?->name,
            // With colleagues, the jobs move to one of them; without, they are deleted with the
            // organization, and so are the applications sent to them.
            'colleagues' => $colleagues,
            'jobs' => (clone $jobs)->count(),
            'organization_jobs' => $org ? JobPosting::where('organization_id', $org->id)->count() : 0,
            'applications' => $colleagues > 0 || ! $org
                ? 0
                : Application::whereIn('job_posting_id', JobPosting::where('organization_id', $org->id)->select('id'))->count(),
            // The question bank is the organization's: it goes only with the organization.
            'questions' => $colleagues > 0 || ! $org ? 0 : $org->questions()->count(),
            'notes' => ApplicationNote::where('author_id', $user->id)->count(),
        ];
    }

    public static function otherActiveAdmins(User $user): int
    {
        return User::where('role', Role::Admin->value)->where('status', 'active')->whereKeyNot($user->id)->count();
    }
}
