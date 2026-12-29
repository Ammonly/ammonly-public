<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Dto\BackfillGeoIpRequestDto;
use App\Core\Audit\Application\Dto\PruneAuditLogsRequestDto;
use App\Core\Audit\Domain\Repository\SecurityAuditRepositoryInterface;
use App\Core\Audit\Infrastructure\Repository\SqlSecurityAuditRepository;
use App\Core\Cron\Application\Task\BackfillTelemetryGeoIpTask;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Application orchestration service for Audit integrity verification, security events query,
 * retention pruning, and retroactive GeoIP backfill.
 */
final readonly class AuditAdministrationApiService
{
    public const string ACTIONS_TABLE = 'logs_audit_actions_records';

    public function __construct(
        private AuditIntegrityService $integrityService,
        private SecurityAuditRepositoryInterface $securityRepository,
        private AuditRetentionService $retentionService,
        private ?ActionAuditHashChainService $actionChainService = null,
        private ?BackfillTelemetryGeoIpTask $geoBackfillTask = null,
        private ?PDO $pdo = null,
    ) {
    }

    public static function fromComponents(
        AuditIntegrityService $integrityService,
        object $securityRepoOrService,
        AuditRetentionService $retentionService,
        ?ActionAuditHashChainService $actionChainService = null,
        ?BackfillTelemetryGeoIpTask $geoBackfillTask = null,
        ?object $connection = null,
    ): self {
        if ($securityRepoOrService instanceof self) {
            return $securityRepoOrService;
        }
        $pdo = $connection instanceof PDO ? $connection : null;
        if ($securityRepoOrService instanceof SecurityAuditRepositoryInterface) {
            $repo = $securityRepoOrService;
        } elseif ($securityRepoOrService instanceof PDO) {
            $pdo ??= $securityRepoOrService;
            $repo = new SqlSecurityAuditRepository($securityRepoOrService);
        } else {
            throw new InvalidArgumentException('Expected SecurityAuditRepositoryInterface or Audit service.');
        }

        return new self(
            $integrityService,
            $repo,
            $retentionService,
            $actionChainService,
            $geoBackfillTask,
            $pdo,
        );
    }

    public function hasActionChainVerifier(): bool
    {
        return $this->actionChainService !== null;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{records: list<array<string, mixed>>, total: int, page: int, limit: int, total_pages: int}
     */
    public function listSecurityEvents(array $params): array
    {
        $limit = max(1, min(100, (int) ($params['limit'] ?? 25)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $offset = ($page - 1) * $limit;
        $criteria = [];
        foreach (['event_type', 'severity', 'request_id'] as $key) {
            if (!empty($params[$key]) && is_scalar($params[$key])) {
                $criteria[$key] = (string) $params[$key];
            }
        }

        $events = $this->securityRepository->find($criteria, $limit, $offset);
        $total = $this->securityRepository->count($criteria);

        return [
            'records'     => array_map(static fn($e): array => $e->toArray(), $events),
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int) ceil($total / $limit),
        ];
    }

    /**
     * @return array{overall_valid: bool, tables: array<string, array<string, mixed>>, verified_at: string}
     */
    public function verifyIntegrity(?string $targetTable, PermissionContext $ctx): array
    {
        $crudTables = $this->resolveCrudTablesToVerify($targetTable);
        $reports = [];
        $overallValid = true;

        foreach ($crudTables as $table) {
            $res = $this->integrityService->verifyTableChain($table);
            $reports[$table] = $res->toArray();
            if (!$res->isValid) {
                $overallValid = false;
            }
        }

        $checkActions = $this->actionChainService !== null
            && ($targetTable === null || $targetTable === self::ACTIONS_TABLE);
        if ($checkActions) {
            $tier = AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::panel();
            $actionReport = $this->actionChainService->verifyChainIntegrity($tier);
            $reports[self::ACTIONS_TABLE] = $actionReport;
            if ($actionReport['valid'] !== true) {
                $overallValid = false;
            }
        }

        return [
            'overall_valid' => $overallValid,
            'tables'        => $reports,
            'verified_at'   => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
        ];
    }

    /** @return list<string> */
    private function resolveCrudTablesToVerify(?string $targetTable): array
    {
        if ($targetTable === self::ACTIONS_TABLE) {
            return [];
        }

        return $targetTable !== null ? [$targetTable] : AuditIntegrityService::ALLOWED_TABLES;
    }

    /**
     * @return array{pruned: array<string, int>, total: int, audit_days: int, sec_days: int, auth_days: int}
     */
    public function pruneLogs(PruneAuditLogsRequestDto $dto): array
    {
        $pruned = $this->retentionService->pruneExpiredLogs(
            $dto->auditRetentionDays,
            $dto->securityRetentionDays,
            $dto->authRetentionDays
        );

        return [
            'pruned'     => $pruned,
            'total'      => array_sum($pruned),
            'audit_days' => $dto->auditRetentionDays,
            'sec_days'   => $dto->securityRetentionDays,
            'auth_days'  => $dto->authRetentionDays,
        ];
    }

    /**
     * @return array{
     *     tiers_scanned: list<string>,
     *     distinct_ips_checked: int,
     *     ips_resolved: int,
     *     rows_updated: int,
     *     by_table: array<string, int>
     * }|null
     */
    public function backfillGeoIp(BackfillGeoIpRequestDto $dto): ?array
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$pdo instanceof PDO) {
            return null;
        }
        $task = $this->geoBackfillTask ?? new BackfillTelemetryGeoIpTask($pdo);

        return $task->executeBackfill($pdo, $dto->tier, $dto->limit);
    }
}
