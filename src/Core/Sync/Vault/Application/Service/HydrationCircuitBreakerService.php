<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlHydrationCircuitBreakerRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Control-Plane (`panel`) Circuit Breaker & Cooldown Guard for On-Demand Vault Hydrations.
 *
 * Enforces per-principal re-hydration cooldown (`sync.on_demand_principal_cooldown_seconds`)
 * and per-tier global sliding-minute rate ceiling (`sync.on_demand_circuit_breaker_per_min`),
 * recording anomaly alerts in `p_mod_sync_monitor_records` (`http_status = 429`) when tripped.
 *
 * @package App\Core\Sync\Vault\Application\Service
 */
final class HydrationCircuitBreakerService
{
    public const string SETTING_GLOBAL_PER_MIN = 'sync.on_demand_circuit_breaker_per_min';
    public const string SETTING_PRINCIPAL_COOLDOWN = 'sync.on_demand_principal_cooldown_seconds';
    private const int DEFAULT_GLOBAL_PER_MIN = 30;
    private const int DEFAULT_PRINCIPAL_COOLDOWN = 15;

    /** @var array<string, list<int>> Sliding 60s Unix timestamps keyed by On-Demand tier slug. */
    private array $tierHitsBySlug = [];

    /** @var array<string, int> Last successful hydration Unix timestamp keyed by `{tier}:{principalKey}`. */
    private array $principalLastHydratedAt = [];

    private readonly SqlHydrationCircuitBreakerRepository $sharedRepository;

    public function __construct(
        private readonly ?PDO $panelPdo = null,
        private readonly ?SyncAuditRepositoryInterface $auditRepo = null,
        ?SqlHydrationCircuitBreakerRepository $sharedRepository = null,
    ) {
        $this->sharedRepository = $sharedRepository ?? new SqlHydrationCircuitBreakerRepository($this->panelPdo);
    }

    /**
     * Checks whether a hydration request from `$onDemandTier` for `$principalKey` is permitted.
     *
     * @return array{allowed: bool, reason: ?string}
     */
    public function evaluateAndRecord(
        AppTier $onDemandTier,
        AppTier $persistentTier,
        string $principalKey,
        ?int $profilePerMinOverride = null,
        ?int $nowUnix = null,
    ): array {
        $now = $nowUnix ?? time();
        $perMinCap = $this->resolvePerMinuteCeiling($profilePerMinOverride);
        $cooldownSec = $this->resolvePrincipalCooldownSeconds();

        $denial = $this->sharedRepository->isPersistentStoreAvailable()
            ? $this->sharedRepository->evaluateAndRecordShared(
                $onDemandTier,
                $principalKey,
                $cooldownSec,
                $perMinCap,
                $now
            )
            : $this->evaluateInMemory($onDemandTier, $principalKey, $cooldownSec, $perMinCap, $now);

        if ($denial !== null) {
            $this->logCircuitBreakerAlert($onDemandTier, $persistentTier, $principalKey, $denial);

            return ['allowed' => false, 'reason' => $denial];
        }

        return ['allowed' => true, 'reason' => null];
    }

    private function evaluateInMemory(
        AppTier $onDemandTier,
        string $principalKey,
        int $cooldownSec,
        int $perMinCap,
        int $now,
    ): ?string {
        $compKey = $onDemandTier->value . ':' . strtolower(trim($principalKey));
        $lastTs = $this->principalLastHydratedAt[$compKey] ?? null;
        if ($lastTs !== null && $cooldownSec > 0 && ($now - $lastTs) < $cooldownSec) {
            return 'principal_cooldown';
        }

        $windowStart = $now - 60;
        $recentHits = array_values(array_filter(
            $this->tierHitsBySlug[$onDemandTier->value] ?? [],
            static fn(int $ts): bool => $ts > $windowStart
        ));
        if (count($recentHits) >= $perMinCap) {
            $this->tierHitsBySlug[$onDemandTier->value] = $recentHits;

            return 'circuit_breaker_open';
        }

        $recentHits[] = $now;
        $this->tierHitsBySlug[$onDemandTier->value] = $recentHits;
        $this->principalLastHydratedAt[$compKey] = $now;

        return null;
    }

    private function resolvePerMinuteCeiling(?int $profileOverride): int
    {
        if ($profileOverride !== null && $profileOverride > 0) {
            return min(5000, max(1, $profileOverride));
        }

        return min(5000, max(1, (int) RuntimeSettingResolver::getFloat(
            self::SETTING_GLOBAL_PER_MIN,
            $this->panelPdo,
            AppTier::controlPlane()->prefix(),
            (float) self::DEFAULT_GLOBAL_PER_MIN
        )));
    }

    private function resolvePrincipalCooldownSeconds(): int
    {
        return min(3600, max(0, (int) RuntimeSettingResolver::getFloat(
            self::SETTING_PRINCIPAL_COOLDOWN,
            $this->panelPdo,
            AppTier::controlPlane()->prefix(),
            (float) self::DEFAULT_PRINCIPAL_COOLDOWN
        )));
    }

    private function logCircuitBreakerAlert(
        AppTier $onDemandTier,
        AppTier $persistentTier,
        string $principalKey,
        string $reason,
    ): void {
        $this->auditRepo?->log([
            'profile_id'       => 2,
            'direction'        => 'on_demand_hydration',
            'source_tier'      => $persistentTier->value,
            'target_tier'      => $onDemandTier->value,
            'module_name'      => 'ephemeral_hydration_request',
            'source_record_id' => 0,
            'target_record_id' => 0,
            'http_method'      => 'POST',
            'endpoint_url'     => '/api/v1/' . $persistentTier->value . '/system/vault/query',
            'http_status'      => 429,
            'duration_ms'      => 0,
            'request_payload'  => [
                'principal_hash' => substr(hash('sha256', $principalKey), 0, 16),
                'reason'         => $reason,
            ],
            'error_message'    => 'On-Demand hydration throttled: ' . $reason,
            'status'           => 'rate_limited',
        ]);
    }
}
