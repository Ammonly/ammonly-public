<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Domain\Repository\AuditMaintenanceRepositoryInterface;
use App\Core\Audit\Infrastructure\Repository\SqlAuditMaintenanceRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Exception\SystemConfigurationException;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Audit Log Retention and Pruning Service.
 *
 * Implements NIST SP 800-53 AU-4 (Audit Storage Capacity and Retention Management)
 * by securely purging expired audit logs in non-locking batches with retention checkpoints.
 *
 * @package App\Core\Audit\Application\Service
 */
readonly class AuditRetentionService
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s';
    private const int MIN_RETENTION_DAYS = 1;
    private const int MAX_RETENTION_DAYS = 36_500;
    private const string PREFIX_CONTEXT = 'table_prefix';
    /** Delivered sync events are kept this long for diagnostics, then removed so the transport stays small. */
    public const int SYNC_TRANSPORT_RETENTION_DAYS = 30;

    /** @var list<string> Audit tables pruned under the standard audit retention window. */
    private const array AUDIT_TABLES = [
        'logs_audit_create_records',
        'logs_audit_read_records',
        'logs_audit_update_records',
        'logs_audit_delete_records',
        'logs_audit_actions_records',
    ];

    private string $prefix;
    private AuditMaintenanceRepositoryInterface $repository;
    private ?PDO $sourcePdo;
    private ?string $secretKey;

    public function __construct(
        PDO|AuditMaintenanceRepositoryInterface $repositorySource,
        ?string $prefix = null,
        ?AuditMaintenanceRepositoryInterface $repository = null,
        ?string $secretKey = null,
    ) {
        $resolvedPrefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, self::PREFIX_CONTEXT);
        $this->sourcePdo = $repositorySource instanceof PDO ? $repositorySource : null;
        $this->repository = $this->resolveRepository($repositorySource, $repository);
        $this->secretKey = $this->resolveCheckpointSigningKey($secretKey);
    }

    private function resolveCheckpointSigningKey(?string $explicitKey): ?string
    {
        try {
            return AppSecretKeyResolver::resolveDomainSigningKey(
                domainInfo: 'ammonly-audit-chain-hmac-v1',
                dedicatedEnvKeys: ['AMMONLY_AUDIT_HMAC_KEY'],
                explicitKey: $explicitKey
            );
        } catch (SystemConfigurationException) {
            return null;
        }
    }

    private function resolveRepository(
        PDO|AuditMaintenanceRepositoryInterface $source,
        ?AuditMaintenanceRepositoryInterface $override,
    ): AuditMaintenanceRepositoryInterface {
        if ($override !== null) {
            return $override;
        }
        if ($source instanceof AuditMaintenanceRepositoryInterface) {
            return $source;
        }

        return new SqlAuditMaintenanceRepository($source, $this->prefix);
    }

    /**
     * Prunes expired audit, action, security, and auth logs according to retention policies.
     *
     * @param int         $auditRetentionDays    Retention days for CRUD and action audit tables.
     * @param int         $securityRetentionDays Retention days for security alert logs.
     * @param int         $authRetentionDays     Retention days for user auth logs.
     * @param string|null $prefixOverride        Optional tier prefix override (`p_`, `h_`, `c_`, `s_`).
     * @return array<string, int> Map of unprefixed table name to number of pruned records.
     */
    public function pruneExpiredLogs(
        int $auditRetentionDays = 180,
        int $securityRetentionDays = 365,
        int $authRetentionDays = 90,
        ?string $prefixOverride = null,
        int $syncTransportRetentionDays = self::SYNC_TRANSPORT_RETENTION_DAYS
    ): array {
        $auditCutoff = $this->computeCutoff($auditRetentionDays, 'audit_retention_days');
        $transportCutoff = $this->computeCutoff($syncTransportRetentionDays, 'sync_transport_retention_days');
        $securityCutoff = $this->computeCutoff($securityRetentionDays, 'security_retention_days');
        $authCutoff = $this->computeCutoff($authRetentionDays, 'auth_retention_days');
        $effectivePrefix = $prefixOverride !== null
            ? SqlIdentifierValidator::assertIdentifier($prefixOverride, self::PREFIX_CONTEXT)
            : $this->prefix;

        $pruned = [];
        foreach (self::AUDIT_TABLES as $table) {
            $pruned[$table] = $this->pruneTable($table, $auditCutoff, $effectivePrefix);
        }
        foreach (AuditMaintenanceRepositoryInterface::SYNC_TRANSPORT_TABLES as $table) {
            $pruned[$table] = $this->pruneTable($table, $transportCutoff, $effectivePrefix);
        }

        $pruned['logs_security_records'] = $this->pruneTable(
            'logs_security_records',
            $securityCutoff,
            $effectivePrefix
        );
        $pruned['logs_user_auth_records'] = $this->pruneTable(
            'logs_user_auth_records',
            $authCutoff,
            $effectivePrefix
        );
        $pruned['logs_audit_guest_records'] = $this->pruneTable(
            'logs_audit_guest_records',
            $authCutoff,
            $effectivePrefix
        );
        $pruned['mod_user_sessions'] = $this->pruneTable(
            'mod_user_sessions',
            $authCutoff,
            $effectivePrefix
        );

        return $pruned;
    }

    /**
     * Prunes expired audit, action, security, and auth logs across all target tier prefixes.
     *
     * @param list<string>|null $prefixes Tier prefixes to prune (defaults to all 4 tiers: p_, h_, c_, s_).
     * @return array<string, int> Map of prefixed table name to number of pruned records.
     */
    public function pruneExpiredLogsAcrossTiers(
        int $auditRetentionDays = 180,
        int $securityRetentionDays = 365,
        int $authRetentionDays = 90,
        ?array $prefixes = null
    ): array {
        $targetPrefixes = $prefixes ?? array_map(
            static fn(AppTier $tier): string => $tier->prefix(),
            \App\Core\Tier\Application\Service\LocalHostingTierResolver::resolveLocallyHostedTiers(
                $this->sourcePdo,
                null,
                'logs_audit_create_records'
            )
        );

        $aggregated = [];
        foreach ($targetPrefixes as $tierPrefix) {
            $tierResults = $this->pruneExpiredLogs(
                $auditRetentionDays,
                $securityRetentionDays,
                $authRetentionDays,
                $tierPrefix
            );
            foreach ($tierResults as $table => $count) {
                $aggregated[$tierPrefix . $table] = $count;
            }
        }

        return $aggregated;
    }

    private function computeCutoff(int $retentionDays, string $label): string
    {
        if ($retentionDays < self::MIN_RETENTION_DAYS || $retentionDays > self::MAX_RETENTION_DAYS) {
            throw new InvalidArgumentException(
                sprintf(
                    '%s must be between %d and %d days.',
                    $label,
                    self::MIN_RETENTION_DAYS,
                    self::MAX_RETENTION_DAYS
                )
            );
        }

        return (new DateTimeImmutable())
            ->sub(new DateInterval("P{$retentionDays}D"))
            ->format(self::DATE_FORMAT);
    }

    private function pruneTable(string $table, string $cutoffDate, string $prefix): int
    {
        $isChainTable = in_array($table, AuditMaintenanceRepositoryInterface::ALLOWED_CHAIN_TABLES, true);
        $boundary = $isChainTable ? $this->repository->fetchPruneBoundary($table, $cutoffDate, $prefix) : null;
        $maxId = $boundary !== null ? $boundary['id'] : null;
        $deleted = $this->repository->pruneTable($table, $cutoffDate, $prefix, $maxId);

        if ($deleted > 0 && $boundary !== null && $this->secretKey !== null) {
            $hmac = AuditIntegrityService::computeCheckpointHmac(
                $this->secretKey,
                $prefix,
                $table,
                $boundary['id'],
                $boundary['record_hash']
            );
            $this->repository->saveChainCheckpoint($table, $boundary['id'], $boundary['record_hash'], $hmac, $prefix);
        }

        return $deleted;
    }
}
