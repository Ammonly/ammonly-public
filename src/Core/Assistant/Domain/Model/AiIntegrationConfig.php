<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable configuration snapshot of a tier-scoped AI LLM integration (`{prefix}mod_integrations_records`).
 *
 * @package App\Core\Assistant\Domain\Model
 */
final readonly class AiIntegrationConfig
{
    /**
     * @param array<string, mixed> $extraParameters
     */
    public function __construct(
        public int $id,
        public AppTier $tier,
        public string $name,
        public string $driver,
        public string $status,
        public string $apiUrl,
        public string $decryptedApiKey,
        public string $modelIdentifier,
        public string $protocolMode = 'openai_tools_strict',
        public bool $allowPrivateNetwork = false,
        public ?int $aiUserId = null,
        public ?int $fallbackIntegrationId = null,
        public ?int $hourlyRequestsLimit = null,
        public ?int $dailyTokensLimit = null,
        public ?int $maxContextTurns = null,
        public ?string $rawSchemaJson = null,
        public ?string $rawHardPolicyJson = null,
        public bool $isSchemaCustomized = false,
        public array $extraParameters = [],
    ) {
    }

    public function isActiveAndLinked(): bool
    {
        return $this->status === 'active'
            && $this->aiUserId !== null
            && $this->aiUserId > 0
            && trim($this->apiUrl) !== '';
    }

    public function timeoutOverrideSeconds(): ?int
    {
        $val = $this->extraParameters['timeout_seconds'] ?? null;

        return is_numeric($val) && (int) $val > 0 ? (int) $val : null;
    }

    public function maxOutputTokensOverride(): ?int
    {
        $val = $this->extraParameters['max_output_tokens'] ?? null;

        return is_numeric($val) && (int) $val > 0 ? (int) $val : null;
    }

    public function effectiveModel(): string
    {
        $trimmed = trim($this->modelIdentifier);
        if ($trimmed !== '') {
            return $trimmed;
        }
        $fromParams = $this->extraParameters['model'] ?? null;
        if (is_string($fromParams) && trim($fromParams) !== '') {
            return trim($fromParams);
        }

        return match ($this->driver) {
            'anthropic' => 'claude-3-5-sonnet-latest',
            'gemini'    => 'gemini-flash-latest',
            default     => 'local-model',
        };
    }

    public function schemaHash(): string
    {
        return hash(
            'sha256',
            ($this->rawSchemaJson ?? '') . '|' . ($this->rawHardPolicyJson ?? '') . '|' . $this->protocolMode
        );
    }
}
