<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Provider-agnostic structured completion request dispatched to an `LlmRestAdapterInterface`.
 *
 * @package App\Core\Assistant\Domain\Model
 */
final readonly class LlmCompletionRequest
{
    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed>|null                  $jsonSchema
     * @param list<LlmChatAttachment>                    $attachments
     */
    public function __construct(
        public string $systemPrompt,
        public array $messages,
        public ?array $jsonSchema = null,
        public string $protocolMode = 'openai_tools_strict',
        public int $maxOutputTokens = 1024,
        public float $temperature = 0.1,
        public int $connectTimeoutSeconds = 4,
        public int $requestTimeoutSeconds = 30,
        public ?int $thinkingBudgetTokens = 0,
        public array $attachments = [],
    ) {
    }
}
