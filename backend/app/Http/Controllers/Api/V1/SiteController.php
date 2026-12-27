<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Ai\AiFeatures;
use Illuminate\Http\JsonResponse;

/**
 * Public facts about this installation, for the privacy page: who to contact, how long the
 * activity log is kept, and where AI writing runs. Nothing about any account.
 */
class SiteController extends Controller
{
    public function __invoke(AiFeatures $features): JsonResponse
    {
        $ai = $features->status();
        $writer = $ai['question_writer'];

        return response()->json(['data' => [
            'privacy_contact' => config('hiresense.privacy_contact') ?: null,
            'activity_retention_days' => (int) config('hiresense.audit.retention_days'),
            'session_minutes' => (int) config('session.lifetime'),
            // off: no AI writing. local: a model on this server. external: a hosted model, so
            // resume text is sent to that provider. unknown: the AI service didn't answer.
            'ai_writing' => match (true) {
                ! $ai['reachable'] => 'unknown',
                ! $ai['enabled'] => 'off',
                $ai['runs_locally'] => 'local',
                default => 'external',
            },
            'ai_provider' => $ai['enabled'] && ! $ai['runs_locally'] ? $ai['provider'] : null,
            // Another provider that writes test questions, from a job's title, skills and duties only.
            'question_ai_provider' => $writer['enabled'] && ! $writer['runs_locally'] ? $writer['provider'] : null,
        ]]);
    }
}
