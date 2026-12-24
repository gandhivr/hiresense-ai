<?php

namespace App\Actions\Account;

use App\Models\Application;
use App\Models\JobPosting;
use App\Models\Organization;
use App\Models\User;
use App\Support\Sessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Deletes an account and everything it holds, files included.
 *
 * The database removes most of it through foreign keys (cascades on users.id): a candidate's
 * resumes, analyses, job targets, AI writing and applications. Files on disk aren't in the
 * database, so this collects their keys first and deletes them once the rows are gone.
 *
 * A recruiter's jobs belong to their organization. If colleagues remain, the jobs move to one of
 * them; if not, the organization goes too, with its jobs and the applications sent to them.
 * Notes they wrote stay with the application, without a name (application_notes.author_id).
 * Activity-log entries stay, without the account, until AUDIT_RETENTION_DAYS removes them.
 */
final class DeleteAccount
{
    /** Why this account can't be deleted yet, or null. */
    public static function blockedReason(User $user): ?string
    {
        if ($user->isAdmin() && DescribeHoldings::otherActiveAdmins($user) === 0) {
            return 'You’re the only active admin. Make another admin first (php artisan hiresense:create-admin), then delete this account.';
        }

        return null;
    }

    public function handle(User $user): void
    {
        if ($reason = self::blockedReason($user)) {
            throw ValidationException::withMessages(['account' => $reason]);
        }

        $files = [];
        DB::transaction(function () use ($user, &$files) {
            $files = [
                ...$user->resumes()->pluck('storage_key')->all(),
                ...$user->applications()->pluck('resume_storage_key')->all(),
            ];

            foreach ($user->organizations()->get() as $organization) {
                $files = [...$files, ...$this->leave($user, $organization)];
            }

            // Anything still created by this account goes with it (users.id cascades), including
            // applications sent to those jobs.
            $files = [...$files, ...Application::whereIn('job_posting_id', JobPosting::where('created_by', $user->id)->select('id'))
                ->pluck('resume_storage_key')->all()];

            $user->delete();
        });

        Sessions::deleteRows($user->id);

        $disk = Storage::disk(config('hiresense.resumes.disk'));
        foreach (array_unique(array_filter($files)) as $key) {
            if (! $disk->delete($key)) {
                // The rows are gone; log the key (not the content) so the file can be removed by hand.
                Log::warning('File of a deleted account could not be deleted', ['storage_key' => $key]);
            }
        }
    }

    /** @return list<string> keys of files that go with the organization */
    private function leave(User $user, Organization $organization): array
    {
        $successor = $organization->members()->whereKeyNot($user->id)->orderBy('organization_members.id')->first();

        if ($successor) {
            JobPosting::where('organization_id', $organization->id)->where('created_by', $user->id)
                ->update(['created_by' => $successor->id]);
            $ownersLeft = $organization->members()->whereKeyNot($user->id)->wherePivot('member_role', 'owner')->exists();
            if (! $ownersLeft) {
                $organization->members()->updateExistingPivot($successor->id, ['member_role' => 'owner']);
            }

            return [];
        }

        // The last member: the organization goes, and with it (cascades) its jobs, the applications
        // sent to them, their analyses and AI writing.
        $files = Application::whereIn('job_posting_id', JobPosting::where('organization_id', $organization->id)->select('id'))
            ->pluck('resume_storage_key')->all();
        $organization->delete();

        return $files;
    }
}
