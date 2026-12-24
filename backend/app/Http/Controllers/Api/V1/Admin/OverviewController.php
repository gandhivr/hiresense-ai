<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AnalysisStatus;
use App\Http\Controllers\Controller;
use App\Models\AiGeneration;
use App\Models\AnalysisRun;
use App\Models\Application;
use App\Models\JobPosting;
use App\Models\Resume;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiFeatures;
use App\Services\Ai\AiRequestRejected;
use App\Services\Ai\AiServiceUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The admin's first screen: is everything running, and how much is being used.
 * Counts only: an admin never sees resumes, analyses or notes.
 */
class OverviewController extends Controller
{
    public function __invoke(AiClient $ai, AiFeatures $features): JsonResponse
    {
        $weekAgo = now()->subDays(7);

        return response()->json(['data' => [
            'health' => [
                'database' => $this->database(),
                'queue' => $this->queue(),
                'ai_service' => $this->aiService($ai),
                'ai_writing' => $features->status(fresh: true),
            ],
            'counts' => [
                'users' => [
                    'candidate' => User::where('role', 'candidate')->count(),
                    'recruiter' => User::where('role', 'recruiter')->count(),
                    'admin' => User::where('role', 'admin')->count(),
                    'suspended' => User::where('status', '!=', 'active')->count(),
                    'new_this_week' => User::where('created_at', '>=', $weekAgo)->count(),
                ],
                'resumes' => Resume::count(),
                'jobs_published' => JobPosting::where('status', 'published')->count(),
                'applications' => Application::count(),
                'analyses_this_week' => [
                    'completed' => AnalysisRun::where('created_at', '>=', $weekAgo)->where('status', AnalysisStatus::Completed)->count(),
                    'failed' => AnalysisRun::where('created_at', '>=', $weekAgo)->where('status', AnalysisStatus::Failed)->count(),
                ],
                'ai_writing_this_week' => AiGeneration::where('created_at', '>=', $weekAgo)->count(),
            ],
        ]]);
    }

    private function database(): array
    {
        $started = microtime(true);
        try {
            DB::select('select 1');
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'The database isn’t answering.'];
        }

        return ['ok' => true, 'message' => 'Answering in '.round((microtime(true) - $started) * 1000).' ms'];
    }

    private function queue(): array
    {
        $driver = (string) config('queue.default');
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');
        $failed = DB::table($failedTable)->count();

        $pending = null;
        $oldestSeconds = null;
        if ($driver === 'database') {
            $table = (string) config('queue.connections.database.table', 'jobs');
            $pending = DB::table($table)->count();
            $oldest = DB::table($table)->min('created_at'); // a Unix time in Laravel's jobs table
            $oldestSeconds = $oldest ? max(0, now()->timestamp - (int) $oldest) : null;
        }

        // Jobs waiting over 5 minutes usually mean no worker is running.
        $stuck = $oldestSeconds !== null && $oldestSeconds > 300;

        return [
            'ok' => ! $stuck,
            'driver' => $driver,
            'pending' => $pending,
            'oldest_pending_seconds' => $oldestSeconds,
            'failed' => $failed,
            'message' => $stuck
                ? 'Jobs have been waiting for over 5 minutes. Is `php artisan queue:work` running?'
                : ($pending === null ? 'Pending jobs aren’t counted for this driver.' : "{$pending} waiting"),
            'recent_failures' => DB::table($failedTable)
                ->latest('failed_at')
                ->limit(5)
                ->get(['id', 'payload', 'exception', 'failed_at'])
                ->map(fn ($row) => [
                    'id' => $row->id,
                    'job' => class_basename((string) (json_decode((string) $row->payload, true)['displayName'] ?? 'Unknown job')),
                    'error' => $this->firstLine((string) $row->exception),
                    'failed_at' => Carbon::parse($row->failed_at)->toIso8601String(),
                ])
                ->all(),
        ];
    }

    private function aiService(AiClient $ai): array
    {
        $started = microtime(true);
        try {
            $ai->ping((string) Str::uuid());
        } catch (AiServiceUnavailable|AiRequestRejected $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        return ['ok' => true, 'message' => 'Answering in '.round((microtime(true) - $started) * 1000).' ms'];
    }

    /** "Class: message in /path/File.php:12" → "Class: message", without the server's file paths. */
    private function firstLine(string $exception): string
    {
        $line = strtok($exception, "\n") ?: '';
        $line = (string) preg_replace('/ in \S+:\d+$/', '', $line);
        $line = (string) preg_replace('/^[A-Za-z0-9_\\\\]+\\\\/', '', $line); // drop the namespace

        return Str::limit($line, 220);
    }
}
