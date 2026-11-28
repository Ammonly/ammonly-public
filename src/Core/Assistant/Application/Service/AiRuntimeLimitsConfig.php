<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves and clamps all administrator-editable AI Copilot operational limits and safety quotas
 * from `#8 settings_parameters` (`{prefix}core_settings_records`) per active `$currentTier`.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiRuntimeLimitsConfig
{
    public const string KEY_CHAT_ENABLED = 'ai.chat_enabled';
    public const string KEY_MAX_CONCURRENT = 'ai.max_concurrent_requests';
    public const string KEY_REQUEST_TIMEOUT = 'ai.request_timeout_seconds';
    public const string KEY_CONNECT_TIMEOUT = 'ai.connect_timeout_seconds';
    public const string KEY_CB_FAILURES = 'ai.circuit_breaker_failures';
    public const string KEY_CB_COOLDOWN = 'ai.circuit_breaker_cooldown_seconds';
    public const string KEY_HOURLY_INTEGRATION = 'ai.hourly_requests_per_integration';
    public const string KEY_HOURLY_USER = 'ai.hourly_requests_per_user';
    public const string KEY_DAILY_TOKENS = 'ai.daily_tokens_limit';
    public const string KEY_MAX_PROMPT_CHARS = 'ai.max_prompt_chars';
    public const string KEY_MAX_OUTPUT_TOKENS = 'ai.max_output_tokens';
    public const string KEY_MAX_CONTEXT_TURNS = 'ai.max_context_turns';
    public const string KEY_MAX_SAMPLE_ROWS = 'ai.max_api_sample_rows';
    public const string KEY_PROPOSAL_TTL_MIN = 'ai.proposal_ttl_minutes';
    public const string KEY_LOG_RETENTION_DAYS = 'ai.log_retention_days';

    public function __construct(
        private ?PDO $pdo = null,
    ) {
    }

    public function isChatEnabled(AppTier $currentTier): bool
    {
        $raw = RuntimeSettingResolver::getString(self::KEY_CHAT_ENABLED, $this->pdo, $currentTier->prefix(), '1');
        $norm = strtolower(trim($raw));

        return in_array($norm, ['1', 'true', 'yes', 'on'], true);
    }

    public function maxConcurrentRequests(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_MAX_CONCURRENT, 8, 1, 64);
    }

    public function requestTimeoutSeconds(AppTier $currentTier, ?int $integrationOverride = null): int
    {
        $ceiling = $this->clampedInt($currentTier, self::KEY_REQUEST_TIMEOUT, 30, 5, 180);
        if ($integrationOverride !== null && $integrationOverride > 0) {
            return max(5, min($ceiling, $integrationOverride));
        }

        return $ceiling;
    }

    public function connectTimeoutSeconds(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_CONNECT_TIMEOUT, 4, 1, 30);
    }

    public function circuitBreakerFailureThreshold(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_CB_FAILURES, 3, 1, 20);
    }

    public function circuitBreakerCooldownSeconds(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_CB_COOLDOWN, 60, 10, 3600);
    }

    public function hourlyRequestsPerIntegration(AppTier $currentTier, ?int $integrationOverride = null): int
    {
        $ceiling = $this->clampedInt($currentTier, self::KEY_HOURLY_INTEGRATION, 300, 1, 100000);
        if ($integrationOverride !== null && $integrationOverride > 0) {
            return max(1, min($ceiling, $integrationOverride));
        }

        return $ceiling;
    }

    public function hourlyRequestsPerUser(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_HOURLY_USER, 60, 1, 5000);
    }

    public function dailyTokensLimit(AppTier $currentTier, ?int $integrationOverride = null): int
    {
        $ceiling = $this->clampedInt($currentTier, self::KEY_DAILY_TOKENS, 500000, 1000, 100000000);
        if ($integrationOverride !== null && $integrationOverride > 0) {
            return max(1000, min($ceiling, $integrationOverride));
        }

        return $ceiling;
    }

    public function maxPromptChars(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_MAX_PROMPT_CHARS, 4000, 200, 32000);
    }

    public function maxOutputTokens(AppTier $currentTier, ?int $integrationOverride = null): int
    {
        $ceiling = $this->clampedInt($currentTier, self::KEY_MAX_OUTPUT_TOKENS, 1024, 128, 16384);
        if ($integrationOverride !== null && $integrationOverride > 0) {
            return max(128, min($ceiling, $integrationOverride));
        }

        return $ceiling;
    }

    public function maxContextTurns(AppTier $currentTier, ?int $integrationOverride = null): int
    {
        $ceiling = $this->clampedInt($currentTier, self::KEY_MAX_CONTEXT_TURNS, 8, 1, 50);
        if ($integrationOverride !== null && $integrationOverride > 0) {
            return max(1, min($ceiling, $integrationOverride));
        }

        return $ceiling;
    }

    public function maxApiSampleRows(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_MAX_SAMPLE_ROWS, 25, 1, 200);
    }

    public function proposalTtlMinutes(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_PROPOSAL_TTL_MIN, 15, 1, 1440);
    }

    public function logRetentionDays(AppTier $currentTier): int
    {
        return $this->clampedInt($currentTier, self::KEY_LOG_RETENTION_DAYS, 180, 7, 3650);
    }

    /**
     * Exports a structured snapshot of all active limits for UI diagnostics and tests.
     *
     * @return array<string, int|bool>
     */
    public function snapshot(AppTier $currentTier): array
    {
        return [
            self::KEY_CHAT_ENABLED           => $this->isChatEnabled($currentTier),
            self::KEY_MAX_CONCURRENT         => $this->maxConcurrentRequests($currentTier),
            self::KEY_REQUEST_TIMEOUT        => $this->requestTimeoutSeconds($currentTier),
            self::KEY_CONNECT_TIMEOUT        => $this->connectTimeoutSeconds($currentTier),
            self::KEY_CB_FAILURES            => $this->circuitBreakerFailureThreshold($currentTier),
            self::KEY_CB_COOLDOWN            => $this->circuitBreakerCooldownSeconds($currentTier),
            self::KEY_HOURLY_INTEGRATION     => $this->hourlyRequestsPerIntegration($currentTier),
            self::KEY_HOURLY_USER            => $this->hourlyRequestsPerUser($currentTier),
            self::KEY_DAILY_TOKENS           => $this->dailyTokensLimit($currentTier),
            self::KEY_MAX_PROMPT_CHARS       => $this->maxPromptChars($currentTier),
            self::KEY_MAX_OUTPUT_TOKENS      => $this->maxOutputTokens($currentTier),
            self::KEY_MAX_CONTEXT_TURNS      => $this->maxContextTurns($currentTier),
            self::KEY_MAX_SAMPLE_ROWS        => $this->maxApiSampleRows($currentTier),
            self::KEY_PROPOSAL_TTL_MIN       => $this->proposalTtlMinutes($currentTier),
            self::KEY_LOG_RETENTION_DAYS     => $this->logRetentionDays($currentTier),
        ];
    }

    private function clampedInt(AppTier $tier, string $key, int $default, int $min, int $max): int
    {
        $resolved = RuntimeSettingResolver::getInt($key, $this->pdo, $tier->prefix(), $max);
        if ($resolved <= 0) {
            $resolved = $default;
        }

        return max($min, min($max, $resolved));
    }
}
