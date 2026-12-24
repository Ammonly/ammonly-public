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
 * Universal OpenAI-compatible `/v1/chat/completions` & `/v1/models` REST adapter.
 *
 * Supports local inference servers (LM Studio, Ollama, vLLM, llama.cpp, LocalAI) with optional
 * keyless private-LAN authentication, as well as OpenAI, Azure/OpenRouter, Mistral, and DeepSeek.
 *
 * @package App\Core\Assistant\Infrastructure\Llm
 */
final readonly class OpenAiCompatibleRestAdapter implements LlmRestAdapterInterface
{
    private const string CHAT_SUFFIX = '/chat/completions';
    private const string MODELS_SUFFIX = '/models';

    public function __construct(
        private PinnedCurlJsonTransport $transport = new PinnedCurlJsonTransport(),
    ) {
    }

    public function supports(string $driver): bool
    {
        return in_array($driver, ['openai_compatible', 'openai'], true);
    }

    public function complete(AiIntegrationConfig $config, LlmCompletionRequest $request): LlmCompletionResult
    {
        $endpoint = $this->resolveChatEndpoint($config->apiUrl);
        $headers = $this->buildAuthHeaders($config);
        $messages = $this->buildChatMessages($request->systemPrompt, $request->messages, $request->attachments);
        $payload = [
            'model'       => $config->effectiveModel(),
            'messages'    => $messages,
            'max_tokens'  => $request->maxOutputTokens,
            'temperature' => $request->temperature,
        ];

        $useStrictSchema = $request->jsonSchema !== null && $request->protocolMode === 'openai_tools_strict';
        if ($useStrictSchema) {
            $payload['response_format'] = [
                'type'        => 'json_schema',
                'json_schema' => [
                    'name'   => 'ammonly_copilot_turn',
                    'strict' => true,
                    'schema' => $request->jsonSchema,
                ],
            ];
        } elseif ($request->jsonSchema !== null) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $resp = $this->executeWithFormatFallback($endpoint, $headers, $payload, $useStrictSchema, $config, $request);
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['decoded'])) {
            throw AiCopilotException::upstreamFailed(
                $this->extractUpstreamError($resp['decoded'], $resp['status']),
                $resp['status'] >= 400 && $resp['status'] < 600 ? 502 : 503
            );
        }

        $body = $resp['decoded'];
        [$rawContent, $wasTruncated] = $this->extractAssistantContentAndFinish($body);
        $cleanContent = PinnedCurlJsonTransport::stripThinkingBlocks($rawContent);
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : [];
        $promptTokens = max(0, (int) ($usage['prompt_tokens'] ?? 0));
        $completionTokens = max(0, (int) ($usage['completion_tokens'] ?? 0));
        $totalTokens = max($promptTokens + $completionTokens, (int) ($usage['total_tokens'] ?? 0));
        $modelUsed = is_string($body['model'] ?? null) && $body['model'] !== ''
            ? $body['model']
            : $config->effectiveModel();

        return new LlmCompletionResult(
            rawText: $cleanContent,
            parsedEnvelope: PinnedCurlJsonTransport::extractJsonObject($cleanContent),
            modelUsed: $modelUsed,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $totalTokens,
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
            $this->resolveModelsEndpoint($config->apiUrl),
            $this->buildAuthHeaders($config),
            null,
            $config->allowPrivateNetwork,
            $connectTimeoutSeconds,
            $requestTimeoutSeconds
        );
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['decoded'])) {
            throw AiCopilotException::upstreamFailed(
                $this->extractUpstreamError($resp['decoded'], $resp['status'])
            );
        }

        $models = [];
        $items = $resp['decoded']['data'] ?? $resp['decoded']['models'] ?? [];
        if (is_array($items)) {
            foreach ($items as $item) {
                $id = is_array($item) ? ($item['id'] ?? $item['name'] ?? null) : null;
                if (is_string($id) && trim($id) !== '') {
                    $models[] = trim($id);
                }
            }
        }

        return array_values(array_unique($models));
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $payload
     * @return array{status: int, decoded: array<string, mixed>|null, raw: string, duration_ms: int}
     */
    private function executeWithFormatFallback(
        string $endpoint,
        array $headers,
        array $payload,
        bool $useStrictSchema,
        AiIntegrationConfig $config,
        LlmCompletionRequest $request,
    ): array {
        $resp = $this->transport->requestJson(
            'POST',
            $endpoint,
            $headers,
            $payload,
            $config->allowPrivateNetwork,
            $request->connectTimeoutSeconds,
            $request->requestTimeoutSeconds
        );
        if ($resp['status'] === 400 && $useStrictSchema) {
            $payload['response_format'] = ['type' => 'json_object'];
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
        if ($resp['status'] === 400 && isset($payload['response_format'])) {
            unset($payload['response_format']);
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

        return $resp;
    }

    /**
     * @param list<array{role: string, content: string}> $turns
     * @param list<LlmChatAttachment>                    $attachments
     * @return list<array<string, mixed>>
     */
    private function buildChatMessages(string $systemPrompt, array $turns, array $attachments): array
    {
        $messages = [['role' => 'system', 'content' => $systemPrompt], ...$turns];
        $imageParts = [];
        foreach ($attachments as $att) {
            if ($att->isImage()) {
                $imageParts[] = [
                    'type'      => 'image_url',
                    'image_url' => ['url' => sprintf('data:%s;base64,%s', $att->mimeType, $att->base64Data)],
                ];
            }
        }
        if ($imageParts === [] || count($messages) < 2) {
            return $messages;
        }
        $last = count($messages) - 1;
        $idx = ($last >= 2 && $messages[$last]['role'] === 'user' && $messages[$last - 1]['role'] === 'user')
            ? $last - 1
            : $last;
        $messages[$idx]['content'] = [
            ['type' => 'text', 'text' => (string) $messages[$idx]['content']],
            ...$imageParts,
        ];

        return $messages;
    }

    /** @return array<string, string> */
    private function buildAuthHeaders(AiIntegrationConfig $config): array
    {
        $headers = [];
        if (trim($config->decryptedApiKey) !== '') {
            $headers['Authorization'] = 'Bearer ' . trim($config->decryptedApiKey);
        }

        return $headers;
    }

    private function resolveChatEndpoint(string $rawUrl): string
    {
        $clean = rtrim(trim($rawUrl), '/');
        if (str_ends_with($clean, self::CHAT_SUFFIX)) {
            return $clean;
        }
        $prefix = preg_match('#/v\d+$#i', $clean) === 1 ? $clean : $clean . '/v1';

        return $prefix . self::CHAT_SUFFIX;
    }

    private function resolveModelsEndpoint(string $rawUrl): string
    {
        $clean = rtrim(trim($rawUrl), '/');
        if (str_ends_with($clean, self::CHAT_SUFFIX)) {
            return substr($clean, 0, -strlen(self::CHAT_SUFFIX)) . self::MODELS_SUFFIX;
        }
        if (str_ends_with($clean, self::MODELS_SUFFIX)) {
            return $clean;
        }
        $prefix = preg_match('#/v\d+$#i', $clean) === 1 ? $clean : $clean . '/v1';

        return $prefix . self::MODELS_SUFFIX;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: string, 1: bool}
     */
    private function extractAssistantContentAndFinish(array $body): array
    {
        $choice = is_array($body['choices'][0] ?? null) ? $body['choices'][0] : [];
        $finish = strtolower(trim((string) ($choice['finish_reason'] ?? '')));
        $wasTruncated = $finish === 'length';
        $msg = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $content = $msg['content'] ?? '';
        if (is_string($content)) {
            return [$content, $wasTruncated];
        }
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_array($part) && ($part['type'] ?? 'text') !== 'thinking' && is_string($part['text'] ?? null)) {
                    $parts[] = $part['text'];
                }
            }

            return [implode("\n", $parts), $wasTruncated];
        }

        return ['', $wasTruncated];
    }

    /** @param array<string, mixed>|null $decoded */
    private function extractUpstreamError(?array $decoded, int $status): string
    {
        $err = $decoded['error'] ?? null;
        $msg = null;
        if (is_array($err) && is_string($err['message'] ?? null)) {
            $msg = $err['message'];
        } elseif (is_string($err)) {
            $msg = $err;
        }
        if ($msg !== null && trim($msg) !== '') {
            return sprintf('LLM endpoint returned HTTP %d: %s', $status, substr(trim($msg), 0, 240));
        }

        return sprintf('LLM endpoint returned unexpected HTTP status %d.', $status);
    }
}
