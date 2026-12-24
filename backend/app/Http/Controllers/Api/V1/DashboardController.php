<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AnalysisStatus;
use App\Enums\ApplicationStage;
use App\Enums\JobStatus;
use App\Enums\ParseStatus;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\JobPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Headline counts per role. */
class DashboardController extends Controller
{
    public function candidate(Request $request): JsonResponse
    {
        $user = $request->user();
        $latest = $user->analysisRuns()->where('status', AnalysisStatus::Completed->value)->latest('id')->first();

        return response()->json(['data' => [
            'role' => 'candidate',
            'resumes' => $user->resumes()->count(),
            'parsed_resumes' => $user->resumes()->where('parse_status', ParseStatus::Parsed->value)->count(),
            'job_targets' => $user->jobTargets()->count(),
            'open_jobs' => JobPosting::published()->count(),
            'analyses' => $user->analysisRuns()->count(),
            'applications' => $user->applications()->count(),
            'active_applications' => $user->applications()
                ->whereNotIn('stage', [ApplicationStage::Rejected->value, ApplicationStage::Withdrawn->value])
                ->count(),
            'latest_analysis' => $latest ? [
                'id' => $latest->id,
                'score' => $latest->score,
                'job_title' => $latest->job_title,
                'completed_at' => $latest->completed_at?->toIso8601String(),
            ] : null,
        ]]);
    }

    public function recruiter(Request $request): JsonResponse
    {
        $org = $request->user()->organization();
        $counts = $org
            ? JobPosting::where('organization_id', $org->id)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
            : collect();

        $applications = $org
            ? Application::whereHas('jobPosting', fn ($q) => $q->where('organization_id', $org->id))
                ->selectRaw('stage, COUNT(*) as total')
                ->groupBy('stage')
                ->pluck('total', 'stage')
            : collect();

        return response()->json(['data' => [
            'role' => 'recruiter',
            'organization' => $org?->name,
            'jobs' => (int) $counts->sum(),
            'published_jobs' => (int) ($counts[JobStatus::Published->value] ?? 0),
            'draft_jobs' => (int) ($counts[JobStatus::Draft->value] ?? 0),
            'applications' => (int) $applications->sum(),
            'new_applications' => (int) ($applications[ApplicationStage::Applied->value] ?? 0),
            'in_interview' => (int) ($applications[ApplicationStage::Interview->value] ?? 0),
        ]]);
    }
}
