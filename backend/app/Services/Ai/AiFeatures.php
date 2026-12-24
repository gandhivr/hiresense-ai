<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Whether the language-model features can be used right now, as the AI service reports it.
 * Pages ask often, so the answer is cached briefly; starting a new request checks afresh.
 */
class AiFeatures
{
    private const CACHE_KEY = 'hiresense.ai.llm_status';

    public function __construct(private AiClient $ai) {}

    /** @return array{reachable: bool, enabled: bool, ready: bool, provider: string|null, model: string|null, message: string, runs_locally: bool} */
    public function status(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, 30, function () {
            try {
                $s = $this->ai->llmStatus((string) Str::uuid());
            } catch (AiServiceUnavailable|AiRequestRejected) {
                return ['reachable' => false] + self::shape(false, false, null, null, 'The AI service isn’t responding, so AI writing is unavailable.');
            }

            return self::shape(
                (bool) ($s['enabled'] ?? false),
                (bool) ($s['ready'] ?? false),
                is_string($s['provider'] ?? null) ? Str::limit($s['provider'], 20, '') : null,
                is_string($s['model'] ?? null) ? Str::limit($s['model'], 80, '') : null,
                Str::limit((string) ($s['message'] ?? ''), 200, ''),
            );
        });
    }

    private static function shape(bool $enabled, bool $ready, ?string $provider, ?string $model, string $message): array
    {
        return [
            // False only when the AI service didn't answer, so the rest is a guess.
            'reachable' => true,
            'enabled' => $enabled,
            'ready' => $enabled && $ready,
            'provider' => $provider,
            'model' => $model,
            'message' => $message,
            // A local model: resume text never leaves the computer the app runs on.
            'runs_locally' => $provider === 'ollama',
        ];
    }
}
