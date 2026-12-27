<?php

namespace App\Services\Ai;

use App\Enums\AiGenerationKind;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Calls the internal Python AI service (contract: docs/ai-service.md).
 *
 * Every call carries the shared X-Internal-Token and an X-Correlation-ID, so one request can
 * be followed through both services' logs. Resume and job text are never logged here.
 */
class AiClient
{
    /** @return array<string, mixed> ParseResumeResponse */
    public function parseResume(string $pdfBytes, string $correlationId): array
    {
        return $this->send($correlationId, '/internal/v1/parse-resume', fn (PendingRequest $http) => $http
            ->attach('file', $pdfBytes, 'resume.pdf', ['Content-Type' => 'application/pdf'])
            ->post('/internal/v1/parse-resume'));
    }

    /**
     * @param  array<string, mixed>  $payload  MatchRequest
     * @return array<string, mixed> MatchResponse
     */
    public function match(array $payload, string $correlationId): array
    {
        return $this->send($correlationId, '/internal/v1/match', fn (PendingRequest $http) => $http
            ->post('/internal/v1/match', $payload));
    }

    /** For the admin's health check: the service answers and accepts this app's token. */
    public function ping(string $correlationId): void
    {
        $this->send($correlationId, '/internal/v1/ping', fn (PendingRequest $http) => $http
            ->timeout(5)
            ->get('/internal/v1/ping'));
    }

    /** @return array<string, mixed> LLMStatus: enabled, provider, model, ready, message */
    public function llmStatus(string $correlationId): array
    {
        return $this->send($correlationId, '/internal/v1/llm/status', fn (PendingRequest $http) => $http
            ->timeout(8)
            ->get('/internal/v1/llm/status'));
    }

    /**
     * Ask the language model to write one kind of text. Slower than the other calls (a local
     * model may first have to load), so it has its own, longer timeout.
     *
     * @param  array<string, mixed>  $payload  see LlmPayload
     * @param  string|null  $path  for a part that isn't written by the kind's usual endpoint
     * @return array<string, mixed>
     */
    public function llm(AiGenerationKind $kind, array $payload, string $correlationId, ?string $path = null): array
    {
        $path ??= $kind->endpoint();

        return $this->send($correlationId, $path, fn (PendingRequest $http) => $http
            ->timeout(max(1, (int) config('hiresense.ai_service.llm_timeout')))
            ->post($path, $payload));
    }

    /** @param Closure(PendingRequest): Response $call */
    private function send(string $correlationId, string $path, Closure $call): array
    {
        $config = config('hiresense.ai_service');
        $context = ['path' => $path, 'correlation_id' => $correlationId];

        if (empty($config['token'])) {
            Log::error('AI_SERVICE_TOKEN is not set; the AI service cannot be called.', $context);
            throw new AiServiceUnavailable('The AI service token is not configured.');
        }

        $http = Http::baseUrl(rtrim((string) $config['url'], '/'))
            ->timeout(max(1, (int) $config['timeout']))
            ->connectTimeout(5)
            ->acceptJson()
            ->withHeaders([
                'X-Internal-Token' => $config['token'],
                'X-Correlation-ID' => $correlationId,
            ]);

        try {
            $response = $call($http);
        } catch (ConnectionException $e) {
            Log::warning('AI service unreachable', $context + ['error' => $e->getMessage()]);
            throw new AiServiceUnavailable('The AI service could not be reached.', previous: $e);
        }

        if ($response->successful()) {
            $body = $response->json();
            if (! is_array($body)) {
                Log::error('AI service returned a body that is not JSON', $context + ['status' => $response->status()]);
                throw new AiServiceUnavailable('The AI service returned an unreadable answer.');
            }

            return $body;
        }

        // 413/422: the input itself was refused. The service puts a candidate-safe message in detail.message.
        if (in_array($response->status(), [413, 422], true)) {
            $detail = $response->json('detail');
            if (is_array($detail) && is_string($detail['code'] ?? null) && is_string($detail['message'] ?? null)) {
                throw new AiRequestRejected($detail['code'], $detail['message']);
            }
            // A schema validation error from FastAPI means Laravel sent something malformed: a bug, not the user's fault.
            Log::error('AI service rejected the request shape', $context + ['status' => $response->status()]);
            throw new AiRequestRejected('invalid_request', 'Something went wrong while preparing this request. Please try again later.');
        }

        if ($response->status() === 401) {
            Log::error('AI service refused the internal token; check AI_SERVICE_TOKEN matches AI_INTERNAL_TOKEN.', $context);
        } else {
            Log::warning('AI service error', $context + ['status' => $response->status()]);
        }

        throw new AiServiceUnavailable("The AI service answered {$response->status()}.");
    }
}
