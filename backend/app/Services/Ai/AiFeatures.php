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
    private const CACHE_KEY = 'hiresense.ai.llm_status.2';

    public function __construct(private AiClient $ai) {}

    /**
     * The main model, which may read resume text, and the one that writes test questions: the
     * same, unless the AI service has a Gemini key.
     *
     * @return array{reachable: bool, enabled: bool, ready: bool, provider: string|null, model: string|null, message: string, runs_locally: bool,
     *     question_writer: array{enabled: bool, ready: bool, provider: string|null, model: string|null, message: string, runs_locally: bool}, source_check: bool}
     */
    public function status(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, 30, function () {
            try {
                $s = $this->ai->llmStatus((string) Str::uuid());
            } catch (AiServiceUnavailable|AiRequestRejected) {
                $off = self::shape(['message' => 'The AI service isn’t responding, so AI writing is unavailable.']);

                return ['reachable' => false] + $off + ['question_writer' => $off, 'source_check' => false];
            }

            return [
                // False only when the AI service didn't answer, so the rest is a guess.
                'reachable' => true,
                ...self::shape($s),
                'question_writer' => self::shape(is_array($s['question_writer'] ?? null) ? $s['question_writer'] : $s),
                'source_check' => (bool) ($s['source_check'] ?? false),
            ];
        });
    }

    /** @param array<string, mixed> $s one model's status, as the AI service gives it */
    private static function shape(array $s): array
    {
        $enabled = (bool) ($s['enabled'] ?? false);
        $provider = is_string($s['provider'] ?? null) ? Str::limit($s['provider'], 20, '') : null;

        return [
            'enabled' => $enabled,
            'ready' => $enabled && ($s['ready'] ?? false),
            'provider' => $provider,
            'model' => is_string($s['model'] ?? null) ? Str::limit($s['model'], 80, '') : null,
            'message' => Str::limit((string) ($s['message'] ?? ''), 200, ''),
            // A local model: what it reads never leaves the computer the app runs on.
            'runs_locally' => $provider === 'ollama',
        ];
    }
}
