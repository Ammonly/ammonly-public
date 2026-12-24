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
 * Native Anthropic Claude Messages API (`/v1/messages` & `/v1/models`) REST adapter.
 *
 * @package App\Core\Assistant\Infrastructure\Llm
 */
final readonly class AnthropicMessagesAdapter implements LlmRestAdapterInterface
{
    private const string ANTHROPIC_VERSION = '2023-06-01';
    private const string MESSAGES_SUFFIX = '/messages';

    public function __construct(
        private PinnedCurlJsonTransport $transport = new PinnedCurlJsonTransport(),
    ) {
    }

    public function supports(string $driver): bool
    {
        return $driver === 'anthropic';
    }

    public function complete(AiIntegrationConfig $config, LlmCompletionRequest $request): LlmCompletionResult
    {
        $messages = $this->buildAnthropicMessages($request->messages, $request->attachments);

        $payload = [
            'model'       => $config->effectiveModel(),
            'max_tokens'  => $request->maxOutputTokens,
            'temperature' => $request->temperature,
            'system'      => $request->systemPrompt,
            'messages'    => $messages,
        ];
        if ($request->jsonSchema !== null && $request->protocolMode === 'openai_tools_strict') {
            $payload['tools'] = [[
                'name'         => 'ammonly_copilot_turn',
                'description'  => 'Structured Ammonly Copilot response envelope',
                'input_schema' => $request->jsonSchema,
            ]];
            $payload['tool_choice'] = ['type' => 'tool', 'name' => 'ammonly_copilot_turn'];
        }

        $resp = $this->transport->requestJson(
            'POST',
            $this->resolveMessagesEndpoint($config->apiUrl),
            $this->buildHeaders($config),
            $payload,
            $config->allowPrivateNetwork,
            $request->connectTimeoutSeconds,
            $request->requestTimeoutSeconds
        );
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['decoded'])) {
            throw AiCopilotException::upstreamFailed(
                sprintf('Anthropic API returned HTTP %d.', $resp['status'])
            );
        }

        $body = $resp['decoded'];
        [$rawText, $parsedTool] = $this->extractContent($body);
        $wasTruncated = strtolower(trim((string) ($body['stop_reason'] ?? ''))) === 'max_tokens';
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : [];
        $inTokens = max(0, (int) ($usage['input_tokens'] ?? 0));
        $outTokens = max(0, (int) ($usage['output_tokens'] ?? 0));

        return new LlmCompletionResult(
            rawText: $rawText,
            parsedEnvelope: $parsedTool ?? PinnedCurlJsonTransport::extractJsonObject($rawText),
            modelUsed: is_string($body['model'] ?? null) ? $body['model'] : $config->effectiveModel(),
            promptTokens: $inTokens,
            completionTokens: $outTokens,
            totalTokens: $inTokens + $outTokens,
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
            $this->buildHeaders($config),
            null,
            $config->allowPrivateNetwork,
            $connectTimeoutSeconds,
            $requestTimeoutSeconds
        );
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['decoded'])) {
            throw AiCopilotException::upstreamFailed(
                sprintf('Anthropic models endpoint returned HTTP %d.', $resp['status'])
            );
        }

        $models = [];
        foreach (($resp['decoded']['data'] ?? []) as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && trim($item['id']) !== '') {
                $models[] = trim($item['id']);
            }
        }

        return array_values(array_unique($models));
    }

    /**
     * @param list<array{role: string, content: string}> $rawMessages
     * @param list<LlmChatAttachment>                    $attachments
     * @return list<array<string, mixed>>
     */
    private function buildAnthropicMessages(array $rawMessages, array $attachments): array
    {
        $messages = [];
        foreach ($rawMessages as $msg) {
            $role = $msg['role'] === 'assistant' ? 'assistant' : 'user';
            $messages[] = ['role' => $role, 'content' => $msg['content']];
        }
        if ($messages === []) {
            $messages[] = ['role' => 'user', 'content' => 'Hello'];
        }
        $blocks = [];
        foreach ($attachments as $att) {
            if ($att->isImage() || $att->isPdf()) {
                $blocks[] = [
                    'type'   => $att->isPdf() ? 'document' : 'image',
                    'source' => ['type' => 'base64', 'media_type' => $att->mimeType, 'data' => $att->base64Data],
                ];
            }
        }
        if ($blocks !== []) {
            $last = count($messages) - 1;
            $idx = ($last >= 1 && $messages[$last]['role'] === 'user' && $messages[$last - 1]['role'] === 'user')
                ? $last - 1
                : max(0, $last);
            $blocks[] = ['type' => 'text', 'text' => (string) $messages[$idx]['content']];
            $messages[$idx]['content'] = $blocks;
        }

        return $messages;
    }

    /** @return array<string, string> */
    private function buildHeaders(AiIntegrationConfig $config): array
    {
        return [
            'x-api-key'         => trim($config->decryptedApiKey),
            'anthropic-version' => self::ANTHROPIC_VERSION,
        ];
    }

    private function resolveMessagesEndpoint(string $rawUrl): string
    {
        $clean = rtrim(trim($rawUrl), '/');
        if (str_ends_with($clean, self::MESSAGES_SUFFIX)) {
            return $clean;
        }
        $prefix = preg_match('#/v\d+$#i', $clean) === 1 ? $clean : $clean . '/v1';

        return $prefix . self::MESSAGES_SUFFIX;
    }

    private function resolveModelsEndpoint(string $rawUrl): string
    {
        $clean = rtrim(trim($rawUrl), '/');
        if (str_ends_with($clean, self::MESSAGES_SUFFIX)) {
            return substr($clean, 0, -strlen(self::MESSAGES_SUFFIX)) . '/models';
        }
        $prefix = preg_match('#/v\d+$#i', $clean) === 1 ? $clean : $clean . '/v1';

        return $prefix . '/models';
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function extractContent(array $body): array
    {
        $texts = [];
        $toolInput = null;
        foreach (($body['content'] ?? []) as $block) {
            if (!is_array($block) || ($block['type'] ?? '') === 'thinking') {
                continue;
            }
            if (($block['type'] ?? '') === 'tool_use' && is_array($block['input'] ?? null)) {
                $toolInput = $block['input'];
                unset($toolInput['thought'], $toolInput['reasoning']);
                $texts[] = (string) json_encode($toolInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif (is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            }
        }

        return [implode("\n", $texts), $toolInput];
    }
}
