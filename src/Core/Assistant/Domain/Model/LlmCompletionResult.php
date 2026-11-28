<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Normalized structured response returned from an LLM REST provider.
 *
 * @package App\Core\Assistant\Domain\Model
 */
final readonly class LlmCompletionResult
{
    /**
     * @param array<string, mixed>|null $parsedEnvelope
     */
    public function __construct(
        public string $rawText,
        public ?array $parsedEnvelope,
        public string $modelUsed,
        public int $promptTokens,
        public int $completionTokens,
        public int $totalTokens,
        public int $durationMs,
        public int $integrationId = 0,
        public bool $usedFallback = false,
        public bool $wasTruncated = false,
    ) {
    }

    public function withRoutingContext(int $integrationId, bool $usedFallback): self
    {
        return new self(
            rawText: $this->rawText,
            parsedEnvelope: $this->parsedEnvelope,
            modelUsed: $this->modelUsed,
            promptTokens: $this->promptTokens,
            completionTokens: $this->completionTokens,
            totalTokens: $this->totalTokens,
            durationMs: $this->durationMs,
            integrationId: $integrationId,
            usedFallback: $usedFallback,
            wasTruncated: $this->wasTruncated
        );
    }
}
