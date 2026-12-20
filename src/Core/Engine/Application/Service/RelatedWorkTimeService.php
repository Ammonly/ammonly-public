<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Metadata\SqlRelationCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Service for querying and aggregating work time entries related to records across modules.
 */
final readonly class RelatedWorkTimeService
{

    /**
     * Lists work time entries related to a specific record with summary metrics.
     *
     * Resolves physical work-time and user tables strictly from `$context->actorTierId` or an explicitly
     * validated `$tierPrefix` (never global `AMMONLY_APP_PROFILE`), failing closed when tier context is absent.
     *
     * @param PDO                    $pdo         Active database connection.
     * @param string                 $moduleName  Parent module machine name.
     * @param int                    $id          Parent record ID.
     * @param string|null            $extraWhere  Optional SQL security condition.
     * @param array<string, mixed>   $extraParams Optional bound parameters for security condition.
     * @param PermissionContext|null $context     Security permission context for tier & Helpdesk isolation.
     * @param string|null            $tierPrefix  Optional explicit tier prefix (validated against actor tier).
     * @return array{
     *     summary: array{total_hours: float, total_minutes: int, billable_hours: float, count: int},
     *     items: list<array<string, mixed>>
     * }
     */
    public function listRelatedWorkTimeRecords(
        PDO $pdo,
        string $moduleName,
        int $id,
        ?string $extraWhere = null,
        array $extraParams = [],
        ?PermissionContext $context = null,
        ?string $tierPrefix = null,
    ): array {
        $prefix = $this->resolveAuthorizedTierPrefix($moduleName, $context, $tierPrefix);
        if ($prefix === null) {
            return $this->emptyWorkTimeResult();
        }

        $wtTable = $prefix . 'mod_work_time_records';
        $usersTable = $prefix . 'mod_users_records';
        $safeWtTable = SqlIdentifierValidator::quote($wtTable);
        $safeUsersTable = SqlIdentifierValidator::quote($usersTable);

        $ref = $moduleName . ':' . $id;
        [$whereClause, $baseParams] = $this->buildRelatedParentWhere(
            $pdo,
            $prefix,
            'work_time',
            'wt',
            $moduleName,
            $id,
            $ref
        );
        $wtParams = array_merge($extraParams, $baseParams);
        $whereClause .= ' AND `wt`.`special_access` = 1';

        if (
            $context !== null
            && (TierAccessPolicy::hasCompanyIsolationForContext($context)
                || ($prefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($prefix)))
            && !$context->isSuperuser
        ) {
            if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
                return $this->emptyWorkTimeResult();
            }
            if (
                ($extraWhere === null || !str_contains($extraWhere, 'company_id'))
                && SqlTableSchemaHelper::hasColumn($pdo, $wtTable, 'company_id')
            ) {
                $whereClause .= ' AND `wt`.`company_id` = :_wt_hd_cid';
                $wtParams[':_wt_hd_cid'] = $context->actorCompanyId;
            }
        }

        if ($extraWhere !== null && trim($extraWhere) !== '') {
            $whereClause .= ' AND (' . trim($extraWhere) . ')';
        }

        $limit = max(1, min(5000, RuntimeSettingResolver::getInt('related_work_time_limit', $pdo, $prefix, 1000)));
        $sql = 'SELECT `wt`.`id`, `wt`.`subject`, `wt`.`start_date`, `wt`.`end_date`, '
            . '`wt`.`duration_hours`, `wt`.`duration_minutes`, `wt`.`work_time_type`, '
            . '`wt`.`status`, `wt`.`is_billable`, `wt`.`hourly_rate`, `wt`.`total_amount`, '
            . '`wt`.`description`, `u`.`username` AS `owner_name` '
            . "FROM {$safeWtTable} `wt` "
            . "LEFT JOIN {$safeUsersTable} `u` ON `u`.`id` = `wt`.`owner` "
            . "WHERE {$whereClause} "
            . "ORDER BY `wt`.`start_date` DESC LIMIT {$limit}";

        return $this->executeWorkTimeQuery($pdo, $sql, $wtParams);
    }

    /**
     * @param array<string, mixed> $wtParams
     * @return array{
     *     summary: array{total_hours: float, total_minutes: int, billable_hours: float, count: int},
     *     items: list<array<string, mixed>>
     * }
     */
    private function executeWorkTimeQuery(PDO $pdo, string $sql, array $wtParams): array
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($wtParams);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return $this->buildWorkTimeSummaryResult($rows);
        } catch (Exception $e) {
            error_log('Failed to fetch related work time records: ' . $e->getMessage());

            return $this->emptyWorkTimeResult();
        }
    }

    /**
     * Resolves parent relation WHERE clause and parameters from `*_core_relation_1m_records`
     * with declarative bootstrap polymorphic fallback (`config/engine/bootstrap_modules.php`).
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function buildRelatedParentWhere(
        PDO $pdo,
        string $prefix,
        string $targetModule,
        string $alias,
        string $parentModule,
        int $id,
        string $ref
    ): array {
        $safeAlias = SqlIdentifierValidator::quote($alias);
        $catalogFk = SqlRelationCatalogReader::resolveRelation1mParentFk(
            $pdo,
            $prefix,
            $parentModule,
            $targetModule
        );
        $boot = BootstrapModuleCatalogConfig::load();
        $fkMap = is_array($boot['related_parent_fk_map'] ?? null) ? $boot['related_parent_fk_map'] : [];
        $pair = $fkMap[$parentModule] ?? null;

        $fkCol = $catalogFk ?? (is_array($pair) && is_string($pair[0] ?? null) ? $pair[0] : null);
        $polyCol = is_array($pair) && is_string($pair[1] ?? null) ? $pair[1] : null;

        if ($fkCol !== null && SqlIdentifierValidator::isValid($fkCol)) {
            $safeFk = SqlIdentifierValidator::quote($fkCol);
            if ($polyCol !== null && SqlIdentifierValidator::isValid($polyCol)) {
                $safePoly = SqlIdentifierValidator::quote($polyCol);

                return [
                    "({$safeAlias}.{$safeFk} = :record_id OR {$safeAlias}.{$safePoly} = :ref)",
                    [':record_id' => $id, ':ref' => $ref],
                ];
            }

            return [
                "({$safeAlias}.{$safeFk} = :record_id OR {$safeAlias}.`related_party_ref` = :ref "
                . "OR {$safeAlias}.`process_ref` = :ref_proc OR {$safeAlias}.`subprocess_ref` = :ref_sub)",
                [':record_id' => $id, ':ref' => $ref, ':ref_proc' => $ref, ':ref_sub' => $ref],
            ];
        }

        return [
            "({$safeAlias}.`related_party_ref` = :ref OR {$safeAlias}.`process_ref` = :ref_proc "
            . "OR {$safeAlias}.`subprocess_ref` = :ref_sub)",
            [':ref' => $ref, ':ref_proc' => $ref, ':ref_sub' => $ref],
        ];
    }

    /**
     * Builds summary metrics from work time record rows.
     *
     * @param list<array<string, mixed>> $rows Record rows.
     * @return array{
     *     summary: array{total_hours: float, total_minutes: int, billable_hours: float, count: int},
     *     items: list<array<string, mixed>>
     * }
     */
    public function buildWorkTimeSummaryResult(array $rows): array
    {
        $totalHours = 0.0;
        $totalMins = 0;
        $billableHours = 0.0;

        foreach ($rows as $row) {
            $hrs = (float) ($row['duration_hours'] ?? 0.0);
            $totalHours += $hrs;
            $totalMins += (int) ($row['duration_minutes'] ?? 0);
            if (!empty($row['is_billable'])) {
                $billableHours += $hrs;
            }
        }

        return [
            'summary' => [
                'total_hours'    => round($totalHours, 2),
                'total_minutes'  => $totalMins,
                'billable_hours' => round($billableHours, 2),
                'count'          => count($rows),
            ],
            'items' => $rows,
        ];
    }

    private function resolveAuthorizedTierPrefix(
        string $moduleName,
        ?PermissionContext $context,
        ?string $tierPrefix
    ): ?string {
        $cleanPrefix = $tierPrefix !== null ? trim($tierPrefix) : null;
        if ($cleanPrefix !== null && !TierRegistry::isValidPrefix((string) ($cleanPrefix))) {
            return null;
        }
        if ($context === null) {
            return $cleanPrefix;
        }

        return $this->resolveAuthenticatedTierPrefix($moduleName, $context, $cleanPrefix);
    }

    private function resolveAuthenticatedTierPrefix(
        string $moduleName,
        PermissionContext $context,
        ?string $cleanPrefix
    ): ?string {
        $actorTier = $context->isAuthenticated() ? AppTier::tryFromTierId($context->actorTierId) : null;
        if ($actorTier === null || !$this->passesModuleTierBoundary($moduleName, $context)) {
            return null;
        }
        if ($actorTier->isControlPlane()) {
            return $cleanPrefix ?? $actorTier->prefix();
        }

        return ($cleanPrefix === null || $cleanPrefix === $actorTier->prefix()) ? $actorTier->prefix() : null;
    }

    private function passesModuleTierBoundary(string $moduleName, PermissionContext $context): bool
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);

            return true;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    /**
     * @return array{
     *     summary: array{total_hours: float, total_minutes: int, billable_hours: float, count: int},
     *     items: list<array<string, mixed>>
     * }
     */
    private function emptyWorkTimeResult(): array
    {
        return [
            'summary' => ['total_hours' => 0.0, 'total_minutes' => 0, 'billable_hours' => 0.0, 'count' => 0],
            'items'   => [],
        ];
    }
}
