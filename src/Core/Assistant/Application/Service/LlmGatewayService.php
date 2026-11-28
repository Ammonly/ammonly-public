<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Contract\LlmRestAdapterInterface;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Domain\Model\LlmCompletionRequest;
use App\Core\Assistant\Domain\Model\LlmCompletionResult;
use App\Core\Assistant\Infrastructure\Llm\AnthropicMessagesAdapter;
use App\Core\Assistant\Infrastructure\Llm\GeminiRestAdapter;
use App\Core\Assistant\Infrastructure\Llm\OpenAiCompatibleRestAdapter;
use App\Core\Assistant\Infrastructure\Llm\PinnedCurlJsonTransport;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;

/**
 * Coordinates LLM adapter selection, concurrency slots, circuit-breaker health, quotas,
 * structured envelope repair (preventing truncated `{"thought": ...` leaks), and same-tier fallback.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class LlmGatewayService
{
    /** @var list<LlmRestAdapterInterface> */
    private array $adapters;

    /**
     * @param list<LlmRestAdapterInterface>|null $adapters
     */
    public function __construct(
        private AiQuotaAndCircuitBreakerService $quotaService,
        private AiRuntimeLimitsConfig $limitsConfig,
        private ?SqlAiIntegrationRepository $integrationRepo = null,
        ?array $adapters = null,
    ) {
        $this->adapters = $adapters ?? [
            new OpenAiCompatibleRestAdapter(),
            new AnthropicMessagesAdapter(),
            new GeminiRestAdapter(),
        ];
    }

    public function complete(
        AiIntegrationConfig $primaryConfig,
        LlmCompletionRequest $request,
        int $humanUserId,
    ): LlmCompletionResult {
        $tier = $primaryConfig->tier;
        $releaseSlot = $this->quotaService->acquireConcurrencySlot($tier);

        try {
            try {
                return $this->dispatchSingle($primaryConfig, $request, $humanUserId, false);
            } catch (AiCopilotException $primaryError) {
                if (!$this->canAttemptFallback($primaryConfig, $primaryError)) {
                    throw $primaryError;
                }
                $fallback = $this->integrationRepo?->findById($tier, (int) $primaryConfig->fallbackIntegrationId);
                if ($fallback === null || $fallback->status !== 'active' || $fallback->id === $primaryConfig->id) {
                    throw $primaryError;
                }

                return $this->dispatchSingle($fallback, $request, $humanUserId, true);
            }
        } finally {
            $releaseSlot();
        }
    }

    /**
     * Completes a structured Copilot turn and guarantees a valid envelope (retrying once on truncated JSON,
     * failing closed instead of ever leaking raw `{"thought": ...` fragments to the chat UI).
     *
     * @return array{0: LlmCompletionResult, 1: array<string, mixed>}
     */
    public function completeStructured(
        AiIntegrationConfig $primaryConfig,
        LlmCompletionRequest $request,
        int $humanUserId,
    ): array {
        $res = $this->complete($primaryConfig, $request, $humanUserId);
        $envelope = $res->parsedEnvelope;
        if ($envelope !== null && (!$res->wasTruncated || isset($envelope['assistant_message']))) {
            return [$res, $envelope];
        }

        $isMalformedJson = $res->wasTruncated
            || PinnedCurlJsonTransport::looksLikeTruncatedOrMalformedJsonEnvelope($res->rawText);
        if (!$isMalformedJson) {
            return [$res, ['intent' => 'direct_answer', 'assistant_message' => $res->rawText]];
        }

        $repairMessages = [
            ...$request->messages,
            [
                'role'    => 'user',
                'content' => 'Your previous output was truncated or invalid JSON. Return ONLY a compact valid JSON '
                    . 'object with keys "intent" and "assistant_message" (plus "queries" if needed).',
            ],
        ];
        $repairReq = new LlmCompletionRequest(
            systemPrompt: $request->systemPrompt,
            messages: $repairMessages,
            jsonSchema: $request->jsonSchema,
            protocolMode: $request->protocolMode,
            maxOutputTokens: $request->maxOutputTokens,
            temperature: 0.0,
            connectTimeoutSeconds: $request->connectTimeoutSeconds,
            requestTimeoutSeconds: $request->requestTimeoutSeconds,
            thinkingBudgetTokens: 0
        );
        $retryRes = $this->complete($primaryConfig, $repairReq, $humanUserId);
        if ($retryRes->parsedEnvelope !== null) {
            return [$retryRes, $retryRes->parsedEnvelope];
        }

        throw AiCopilotException::upstreamFailed(
            'AI model returned an incomplete structured response. Please try asking again.'
        );
    }

    /**
     * Tests connectivity and model discovery on an AI integration and persists diagnostics.
     *
     * @return array{ok: bool, models: list<string>, latency_ms: int, message: string}
     */
    public function testConnection(AiIntegrationConfig $config): array
    {
        $tier = $config->tier;
        $connectTimeout = $this->limitsConfig->connectTimeoutSeconds($tier);
        $requestTimeout = min(15, $this->limitsConfig->requestTimeoutSeconds($tier, $config->timeoutOverrideSeconds()));
        $adapter = $this->resolveAdapter($config->driver);
        $startNs = hrtime(true);

        try {
            $models = $adapter->listModels($config, $connectTimeout, $requestTimeout);
            $latencyMs = (int) max(0, round((hrtime(true) - $startNs) / 1_000_000.0));
            $msg = sprintf(
                'Connected successfully (%d ms). Discovered %d model(s).',
                $latencyMs,
                count($models)
            );
            $this->integrationRepo?->recordDiagnosticResult($tier, $config->id, true, $msg);
            $this->quotaService->recordSuccess($tier, $config->id);

            return ['ok' => true, 'models' => $models, 'latency_ms' => $latencyMs, 'message' => $msg];
        } catch (AiCopilotException $e) {
            $latencyMs = (int) max(0, round((hrtime(true) - $startNs) / 1_000_000.0));
            $this->integrationRepo?->recordDiagnosticResult($tier, $config->id, false, $e->getMessage());

            return ['ok' => false, 'models' => [], 'latency_ms' => $latencyMs, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return list<string>
     */
    public function discoverModels(AiIntegrationConfig $config): array
    {
        $tier = $config->tier;

        return $this->resolveAdapter($config->driver)->listModels(
            $config,
            $this->limitsConfig->connectTimeoutSeconds($tier),
            min(15, $this->limitsConfig->requestTimeoutSeconds($tier, $config->timeoutOverrideSeconds()))
        );
    }

    private function dispatchSingle(
        AiIntegrationConfig $config,
        LlmCompletionRequest $request,
        int $humanUserId,
        bool $isFallback,
    ): LlmCompletionResult {
        $tier = $config->tier;
        $this->quotaService->assertCircuitClosed($tier, $config->id);
        $this->quotaService->assertQuotasAvailable($tier, $config, $humanUserId);

        $adapter = $this->resolveAdapter($config->driver);
        try {
            $result = $adapter->complete($config, $request)->withRoutingContext($config->id, $isFallback);
            $this->quotaService->recordSuccess($tier, $config->id);
            $this->quotaService->recordUsage($tier, $config->id, $humanUserId, $result->totalTokens);

            return $result;
        } catch (AiCopilotException $e) {
            if ($e->errorCode === 'ai_upstream_failed') {
                $this->quotaService->recordFailure($tier, $config->id);
            }
            throw $e;
        }
    }

    private function canAttemptFallback(AiIntegrationConfig $config, AiCopilotException $error): bool
    {
        return $config->fallbackIntegrationId !== null
            && $config->fallbackIntegrationId > 0
            && $this->integrationRepo !== null
            && in_array($error->errorCode, ['ai_upstream_failed', 'ai_circuit_open'], true);
    }

    private function resolveAdapter(string $driver): LlmRestAdapterInterface
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->supports($driver)) {
                return $adapter;
            }
        }

        throw AiCopilotException::upstreamFailed(sprintf('Unsupported AI LLM driver "%s".', $driver), 422);
    }
}
