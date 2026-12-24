<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Infrastructure\Llm;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Contract\LlmRestAdapterInterface;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Domain\Model\LlmChatAttachment;
use App\Core\Assistant\Domain\Model\LlmCompletionRequest;
use App\Core\Assistant\Domain\Model\LlmCompletionResult;

/**
 * Google Gemini REST (`generateContent` & `models`) adapter using header-only `x-goog-api-key`,
 * `thinkingBudget` control for Gemini 2.5+, thought-part filtering, and `MAX_TOKENS` detection.
 *
 * @package App\Core\Assistant\Infrastructure\Llm
 */
final readonly class GeminiRestAdapter implements LlmRestAdapterInterface
{
    public function __construct(
        private PinnedCurlJsonTransport $transport = new PinnedCurlJsonTransport(),
    ) {
    }

    public function supports(string $driver): bool
    {
        return $driver === 'gemini';
    }

    public function complete(AiIntegrationConfig $config, LlmCompletionRequest $request): LlmCompletionResult
    {
        $contents = $this->buildContents($request->messages, $request->attachments);
        $model = $config->effectiveModel();
        $genConfig = [
            'maxOutputTokens' => max(1024, $request->maxOutputTokens),
            'temperature'     => $request->temperature,
        ];
        if ($request->jsonSchema !== null) {
            $genConfig['responseMimeType'] = 'application/json';
        }
        $useThinkingCap = $request->thinkingBudgetTokens !== null && $this->supportsThinkingConfig($model);
        if ($useThinkingCap) {
            $genConfig['thinkingConfig'] = ['thinkingBudget' => max(0, (int) $request->thinkingBudgetTokens)];
        }

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $request->systemPrompt]]],
            'contents'          => $contents,
            'generationConfig'  => $genConfig,
        ];
        $endpoint = $this->resolveGenerateEndpoint($config->apiUrl, $model);
        $headers = $this->buildRequestHeaders($config);

        $resp = $this->transport->requestJson(
            'POST',
            $endpoint,
            $headers,
            $payload,
            $config->allowPrivateNetwork,
            $request->connectTimeoutSeconds,
            $request->requestTimeoutSeconds
        );
        if ($resp['status'] === 400 && $useThinkingCap) {
            unset($payload['generationConfig']['thinkingConfig']);
            $resp = $this->transport->requestJson(
                'POST',
                $endpoint,
                $headers,
                $payload,
                $config->allowPrivateNetwork,
                $request->connectTimeoutSeconds,
                $request->requestTimeoutSeconds
            );
        }
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['decoded'])) {
            throw AiCopilotException::upstreamFailed(
                $this->formatUpstreamError('Gemini API', $resp['status'], $resp['decoded'])
            );
        }

        $body = $resp['decoded'];
        [$rawText, $wasTruncated] = $this->extractTextAndFinishState($body);
        $usage = is_array($body['usageMetadata'] ?? null) ? $body['usageMetadata'] : [];
        $inTokens = max(0, (int) ($usage['promptTokenCount'] ?? 0));
        $outTokens = max(0, (int) ($usage['candidatesTokenCount'] ?? 0));
        $total = max($inTokens + $outTokens, (int) ($usage['totalTokenCount'] ?? 0));

        return new LlmCompletionResult(
            rawText: $rawText,
            parsedEnvelope: PinnedCurlJsonTransport::extractJsonObject($rawText),
            modelUsed: $model,
            promptTokens: $inTokens,
            completionTokens: $outTokens,
            totalTokens: $total,
            durationMs: $resp['duration_ms'],
            integrationId: $config->id,
            wasTruncated: $wasTruncated
        );
    }

    public function listModels(
        AiIntegrationConfig $config,
        int $connectTimeoutSeconds = 4,
        int $requestTimeoutSeconds = 10,
    ): array {
        $resp = $this->transport->requestJson(
            'GET',
            $this->resolveModelsRoot($config->apiUrl),
            $this->buildRequestHeaders($config),
            null,
            $config->allowPrivateNetwork,
            $connectTimeoutSeconds,
            $requestTimeoutSeconds
        );
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['decoded'])) {
            throw AiCopilotException::upstreamFailed(
                $this->formatUpstreamError('Gemini models endpoint', $resp['status'], $resp['decoded'])
            );
        }

        $models = [];
        foreach (($resp['decoded']['models'] ?? []) as $item) {
            if (!is_array($item) || !is_string($item['name'] ?? null)) {
                continue;
            }
            $clean = preg_replace('#^models/#', '', trim($item['name'])) ?? '';
            if ($clean !== '' && $this->isConversationalModel($item, $clean)) {
                $models[] = $clean;
            }
        }

        return array_values(array_unique($models));
    }

    /**
     * @return array<string, string>
     */
    private function buildRequestHeaders(AiIntegrationConfig $config): array
    {
        $headers = ['x-goog-api-key' => trim($config->decryptedApiKey)];
        $sendProject = ($config->extraParameters['send_user_project_header'] ?? false) === true;
        $rawProject = $config->extraParameters['project_number'] ?? ($config->extraParameters['user_project'] ?? '');
        if ($sendProject && is_scalar($rawProject) && trim((string) $rawProject) !== '') {
            $headers['x-goog-user-project'] = trim((string) $rawProject);
        }

        return $headers;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function isConversationalModel(array $item, string $cleanModel): bool
    {
        $methods = $item['supportedGenerationMethods'] ?? null;
        if (is_array($methods) && !in_array('generateContent', $methods, true)) {
            return false;
        }

        return preg_match('/(?:embedding|-tts|-image|imagen|veo|^aqa$|transcribe|robotics|lyria)/i', $cleanModel) !== 1;
    }

    private function formatUpstreamError(string $label, int $status, mixed $decoded): string
    {
        $rawDetail = is_array($decoded) && is_array($decoded['error'] ?? null)
            ? trim((string) ($decoded['error']['message'] ?? ''))
            : '';
        if ($rawDetail === '') {
            return sprintf('%s returned HTTP %d.', $label, $status);
        }

        $scrubbed = preg_replace('/(?:AIza[\w\-]+|AQ\.[\w.\-]+|sk-[\w\-]+|Bearer\s+\S+)/i', '[REDACTED]', $rawDetail);
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $scrubbed) ?? '';

        return sprintf('%s returned HTTP %d: %s', $label, $status, substr(trim($clean), 0, 200));
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param list<LlmChatAttachment>                    $attachments
     * @return list<array<string, mixed>>
     */
    private function buildContents(array $messages, array $attachments = []): array
    {
        $contents = [];
        foreach ($messages as $msg) {
            $role = $msg['role'] === 'assistant' ? 'model' : 'user';
            $contents[] = ['role' => $role, 'parts' => [['text' => $msg['content']]]];
        }
        if ($contents === []) {
            $contents[] = ['role' => 'user', 'parts' => [['text' => 'Hello']]];
        }
        $targetIdx = $this->resolveAttachmentTurnIndex($contents);
        foreach ($attachments as $att) {
            if ($att->isBinary()) {
                $contents[$targetIdx]['parts'][] = [
                    'inlineData' => ['mimeType' => $att->mimeType, 'data' => $att->base64Data],
                ];
            }
        }

        return $contents;
    }

    /** @param list<array<string, mixed>> $contents */
    private function resolveAttachmentTurnIndex(array $contents): int
    {
        $last = count($contents) - 1;
        if ($last >= 1 && $contents[$last]['role'] === 'user' && $contents[$last - 1]['role'] === 'user') {
            return $last - 1;
        }

        return max(0, $last);
    }

    private function supportsThinkingConfig(string $model): bool
    {
        $norm = strtolower($model);

        return str_contains($norm, 'gemini-2.5')
            || str_contains($norm, 'gemini-3')
            || str_contains($norm, '-latest')
            || str_contains($norm, 'flash-lite')
            || str_contains($norm, '2.5-');
    }

    private function resolveGenerateEndpoint(string $rawUrl, string $model): string
    {
        $clean = rtrim(trim($rawUrl), '/');
        if (str_contains($clean, ':generateContent')) {
            return $clean;
        }
        $safeModel = rawurlencode((string) preg_replace('#^models/#', '', $model));

        return $this->resolveModelsRoot($clean) . '/' . $safeModel . ':generateContent';
    }

    private function resolveModelsRoot(string $rawUrl): string
    {
        $clean = rtrim(trim($rawUrl), '/');
        if (str_ends_with($clean, '/models')) {
            return $clean;
        }
        if (preg_match('#/v1(?:beta)?$#i', $clean) === 1) {
            return $clean . '/models';
        }

        return $clean . '/v1beta/models';
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: string, 1: bool}
     */
    private function extractTextAndFinishState(array $body): array
    {
        $cand = is_array($body['candidates'][0] ?? null) ? $body['candidates'][0] : [];
        $finishReason = strtoupper(trim((string) ($cand['finishReason'] ?? '')));
        $wasTruncated = in_array($finishReason, ['MAX_TOKENS', 'LENGTH'], true);
        $parts = is_array($cand['content']['parts'] ?? null) ? $cand['content']['parts'] : [];
        $texts = [];
        foreach ($parts as $part) {
            if (is_array($part) && empty($part['thought']) && is_string($part['text'] ?? null)) {
                $texts[] = $part['text'];
            }
        }

        return [implode("\n", $texts), $wasTruncated];
    }
}
