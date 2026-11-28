<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use PDO;
use PDOException;

/**
 * Enforces tier-scoped concurrency caps, circuit breaker cooldowns, and hourly/daily AI quotas
 * using parameters from `#8 settings_parameters` (`AiRuntimeLimitsConfig`).
 *
 * Uses APCu atomic counters when available, falling back deterministically to in-process state
 * and `{prefix}logs_ai_chat_records` aggregates.
 *
 * @package App\Core\Assistant\Application\Service
 */
final class AiQuotaAndCircuitBreakerService implements ResettableCacheInterface
{
    /** @var array<string, int> */
    private static array $memoryCounters = [];

    /** @var array<string, int> */
    private static array $circuitOpenUntil = [];

    public function __construct(
        private readonly AiRuntimeLimitsConfig $limitsConfig = new AiRuntimeLimitsConfig(),
        private readonly ?PDO $pdo = null,
        private readonly bool $useApcu = true,
    ) {
    }

    public static function resetMemoryState(): void
    {
        self::$memoryCounters = [];
        self::$circuitOpenUntil = [];
    }

    /**
     * Acquires a bounded concurrency slot for `$currentTier` and returns an idempotent release closure.
     *
     * @return Closure(): void
     */
    public function acquireConcurrencySlot(AppTier $currentTier): Closure
    {
        $maxConcurrent = $this->limitsConfig->maxConcurrentRequests($currentTier);
        $key = 'ammonly:ai:conc:' . $currentTier->value;
        $current = $this->incrementCounter($key, 1, 120);
        if ($current > $maxConcurrent) {
            $this->decrementCounter($key);
            throw AiCopilotException::concurrencyExceeded($maxConcurrent);
        }

        $released = false;

        return function () use ($key, &$released): void {
            if (!$released) {
                $released = true;
                $this->decrementCounter($key);
            }
        };
    }

    public function assertCircuitClosed(AppTier $currentTier, int $integrationId): void
    {
        $openKey = $this->circuitOpenKey($currentTier, $integrationId);
        $openUntil = $this->readTimestamp($openKey);
        $now = time();
        if ($openUntil > $now) {
            throw AiCopilotException::circuitOpen($openUntil - $now);
        }
    }

    public function recordSuccess(AppTier $currentTier, int $integrationId): void
    {
        $this->deleteKey($this->circuitFailuresKey($currentTier, $integrationId));
        $this->deleteKey($this->circuitOpenKey($currentTier, $integrationId));
    }

    public function recordFailure(AppTier $currentTier, int $integrationId): void
    {
        $threshold = $this->limitsConfig->circuitBreakerFailureThreshold($currentTier);
        $cooldown = $this->limitsConfig->circuitBreakerCooldownSeconds($currentTier);
        $failKey = $this->circuitFailuresKey($currentTier, $integrationId);
        $failures = $this->incrementCounter($failKey, 1, max(300, $cooldown * 2));
        if ($failures >= $threshold) {
            $this->writeTimestamp($this->circuitOpenKey($currentTier, $integrationId), time() + $cooldown, $cooldown);
        }
    }

    public function assertQuotasAvailable(
        AppTier $currentTier,
        AiIntegrationConfig $config,
        int $humanUserId,
    ): void {
        $hourBucket = gmdate('YmdH');
        $dayBucket = gmdate('Ymd');

        $userLimit = $this->limitsConfig->hourlyRequestsPerUser($currentTier);
        $userCount = $this->readCounter("ammonly:ai:q:usr:{$currentTier->value}:{$humanUserId}:{$hourBucket}")
            + $this->queryDbCountIfNoApcu($currentTier, 'human_user_id', $humanUserId, 3600);
        if ($userCount >= $userLimit) {
            throw AiCopilotException::quotaExceeded('hourly user request', $userLimit);
        }

        $integLimit = $this->limitsConfig->hourlyRequestsPerIntegration($currentTier, $config->hourlyRequestsLimit);
        $integCount = $this->readCounter("ammonly:ai:q:int:{$currentTier->value}:{$config->id}:{$hourBucket}")
            + $this->queryDbCountIfNoApcu($currentTier, 'integration_id', $config->id, 3600);
        if ($integCount >= $integLimit) {
            throw AiCopilotException::quotaExceeded('hourly integration request', $integLimit);
        }

        $tokenLimit = $this->limitsConfig->dailyTokensLimit($currentTier, $config->dailyTokensLimit);
        $usedTokens = $this->readCounter("ammonly:ai:q:tok:{$currentTier->value}:{$config->id}:{$dayBucket}")
            + $this->queryDbTokensIfNoApcu($currentTier, $config->id, 86400);
        if ($usedTokens >= $tokenLimit) {
            throw AiCopilotException::quotaExceeded('daily token', $tokenLimit);
        }
    }

    public function recordUsage(
        AppTier $currentTier,
        int $integrationId,
        int $humanUserId,
        int $totalTokens,
    ): void {
        $hourBucket = gmdate('YmdH');
        $dayBucket = gmdate('Ymd');
        $this->incrementCounter("ammonly:ai:q:usr:{$currentTier->value}:{$humanUserId}:{$hourBucket}", 1, 3700);
        $this->incrementCounter("ammonly:ai:q:int:{$currentTier->value}:{$integrationId}:{$hourBucket}", 1, 3700);
        if ($totalTokens > 0) {
            $this->incrementCounter(
                "ammonly:ai:q:tok:{$currentTier->value}:{$integrationId}:{$dayBucket}",
                $totalTokens,
                90000
            );
        }
    }

    private function isApcuActive(): bool
    {
        return $this->useApcu && function_exists('apcu_enabled') && apcu_enabled();
    }

    private function incrementCounter(string $key, int $step, int $ttl): int
    {
        if ($this->isApcuActive()) {
            if (!apcu_exists($key)) {
                apcu_add($key, 0, $ttl);
            }
            $val = apcu_inc($key, $step);
            if (is_int($val)) {
                return $val;
            }
        }
        self::$memoryCounters[$key] = (self::$memoryCounters[$key] ?? 0) + $step;

        return self::$memoryCounters[$key];
    }

    private function decrementCounter(string $key): void
    {
        if ($this->isApcuActive() && apcu_exists($key)) {
            $val = apcu_dec($key, 1);
            if (is_int($val) && $val < 0) {
                apcu_store($key, 0, 120);
            }
            return;
        }
        self::$memoryCounters[$key] = max(0, (self::$memoryCounters[$key] ?? 1) - 1);
    }

    private function readCounter(string $key): int
    {
        if ($this->isApcuActive()) {
            $ok = false;
            $val = apcu_fetch($key, $ok);
            return ($ok && is_numeric($val)) ? (int) $val : 0;
        }

        return self::$memoryCounters[$key] ?? 0;
    }

    private function readTimestamp(string $key): int
    {
        if ($this->isApcuActive()) {
            $ok = false;
            $val = apcu_fetch($key, $ok);
            return ($ok && is_numeric($val)) ? (int) $val : 0;
        }

        return self::$circuitOpenUntil[$key] ?? 0;
    }

    private function writeTimestamp(string $key, int $timestamp, int $ttl): void
    {
        if ($this->isApcuActive()) {
            apcu_store($key, $timestamp, $ttl);
            return;
        }
        self::$circuitOpenUntil[$key] = $timestamp;
    }

    private function deleteKey(string $key): void
    {
        if ($this->isApcuActive()) {
            apcu_delete($key);
        }
        unset(self::$memoryCounters[$key], self::$circuitOpenUntil[$key]);
    }

    private function circuitFailuresKey(AppTier $tier, int $integrationId): string
    {
        return "ammonly:ai:cb:fail:{$tier->value}:{$integrationId}";
    }

    private function circuitOpenKey(AppTier $tier, int $integrationId): string
    {
        return "ammonly:ai:cb:open:{$tier->value}:{$integrationId}";
    }

    private function queryDbCountIfNoApcu(AppTier $tier, string $column, int $id, int $windowSeconds): int
    {
        $table = $tier->logsTable('ai_chat');
        $canQuery = !$this->isApcuActive()
            && $this->pdo !== null
            && in_array($column, ['human_user_id', 'integration_id'], true)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $table, $column);
        if (!$canQuery) {
            return 0;
        }
        assert($this->pdo !== null);
        $count = 0;
        try {
            $quoted = SqlIdentifierValidator::quote($table);
            $col = SqlIdentifierValidator::quote($column);
            $since = gmdate('Y-m-d H:i:s', time() - $windowSeconds);
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quoted} WHERE {$col} = :id AND `created_at` >= :since");
            $stmt->execute([':id' => $id, ':since' => $since]);
            $count = (int) $stmt->fetchColumn();
        } catch (PDOException) {
            $count = 0;
        }

        return $count;
    }

    private function queryDbTokensIfNoApcu(AppTier $tier, int $integrationId, int $windowSeconds): int
    {
        $table = $tier->logsTable('ai_chat');
        $canQuery = !$this->isApcuActive()
            && $this->pdo !== null
            && SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'total_tokens');
        if (!$canQuery) {
            return 0;
        }
        assert($this->pdo !== null);
        $tokens = 0;
        try {
            $quoted = SqlIdentifierValidator::quote($table);
            $since = gmdate('Y-m-d H:i:s', time() - $windowSeconds);
            $stmt = $this->pdo->prepare(
                "SELECT COALESCE(SUM(`total_tokens`), 0) FROM {$quoted} "
                . 'WHERE `integration_id` = :id AND `created_at` >= :since'
            );
            $stmt->execute([':id' => $integrationId, ':since' => $since]);
            $tokens = (int) $stmt->fetchColumn();
        } catch (PDOException) {
            $tokens = 0;
        }

        return $tokens;
    }
}
