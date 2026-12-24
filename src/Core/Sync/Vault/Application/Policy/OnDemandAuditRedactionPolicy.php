<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Protects local `{prefix}logs_audit_*` tables on `On-Demand` tiers from retaining plaintext PII
 * while preserving 100% NIST SP 800-53 AU-9 cryptographic hash-chain continuity.
 *
 * Full unredacted audit trails remain authoritative in `Control Plane` (`p_mod_sync_monitor_records`)
 * and on `Persistent` tiers (`c_logs_audit_*` / `h_logs_audit_*`).
 *
 * @package App\Core\Sync\Vault\Application\Policy
 */
final readonly class OnDemandAuditRedactionPolicy
{
    private const string REDACTED_MARKER = '[EPHEMERAL_REDACTED]';

    public static function shouldSkipAuditWrite(): bool
    {
        return SyncExecutionContext::isLocalCacheEviction();
    }

    public static function shouldRedactForModule(PDO $pdo, string $resolvedPrefix, string $moduleName): bool
    {
        if (!TierResidencyPolicy::isEphemeralBusinessModule($moduleName)) {
            return false;
        }
        $tier = AppTier::tryFromPrefix($resolvedPrefix);

        return $tier !== null && (new TierResidencyPolicy($pdo))->isOnDemandTier($tier, $pdo);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function redactSnapshotIfOnDemand(
        PDO $pdo,
        string $resolvedPrefix,
        string $moduleName,
        array $data,
    ): array {
        if (!self::shouldRedactForModule($pdo, $resolvedPrefix, $moduleName)) {
            return $data;
        }

        $envelope = [
            '_ephemeral_redacted' => true,
            'module'              => TierResidencyPolicy::normalizeModuleSlug($moduleName),
        ];
        if (isset($data['event_uuid']) && is_string($data['event_uuid']) && $data['event_uuid'] !== '') {
            $envelope['event_uuid'] = $data['event_uuid'];
        }

        return $envelope;
    }

    /**
     * @param array<string, mixed> $diff
     * @return array<string, mixed>
     */
    public static function redactUpdateDiffIfOnDemand(
        PDO $pdo,
        string $resolvedPrefix,
        string $moduleName,
        array $diff,
    ): array {
        if (!self::shouldRedactForModule($pdo, $resolvedPrefix, $moduleName)) {
            return $diff;
        }

        $redacted = [];
        foreach (array_keys($diff) as $fieldKey) {
            $redacted[$fieldKey] = [
                'old' => self::REDACTED_MARKER,
                'new' => self::REDACTED_MARKER,
            ];
        }

        return $redacted;
    }

    /**
     * @param array<string, mixed>|null $filters
     * @return array<string, mixed>|null
     */
    public static function redactReadFiltersIfOnDemand(
        PDO $pdo,
        string $resolvedPrefix,
        string $moduleName,
        ?array $filters,
    ): ?array {
        if ($filters === null || !self::shouldRedactForModule($pdo, $resolvedPrefix, $moduleName)) {
            return $filters;
        }

        return ['_ephemeral_redacted' => true];
    }
}
