<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportParameterDefinition;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use PDO;
use PDOException;

/**
 * Resolves dynamic parameter dropdown options (entities/companies, locations, statuses, picklists)
 * from the active workload tier tables with strict `SqlIdentifierValidator` checks.
 *
 * @package App\Core\AnalyticalReports\Infrastructure\Repository
 */
final readonly class SqlReportParameterOptionsResolver
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Resolves static + database-backed option maps for all parameters of a report.
     *
     * @param array{column: ?string, company_id: ?int, deny_all: bool}|null $tenantScope
     * @return array<string, array<string|int, string>>
     */
    public function resolveAll(
        AnalyticalReportDefinition $report,
        string $tablePrefix,
        ?int $ownerUserId = null,
        ?array $tenantScope = null,
        ?PermissionContext $context = null,
    ): array {
        $safePrefix = $tablePrefix !== ''
            ? SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix')
            : '';

        $resolved = [];
        foreach ($report->parameters as $param) {
            $options = $this->resolveSingle($param, $safePrefix, $ownerUserId, $tenantScope, $context);
            if ($options !== []) {
                $resolved[$param->name] = $options;
            }
        }

        return $resolved;
    }

    /**
     * @param array{column: ?string, company_id: ?int, deny_all: bool}|null $tenantScope
     * @return array<string|int, string>
     */
    private function resolveSingle(
        ReportParameterDefinition $param,
        string $safePrefix,
        ?int $ownerUserId,
        ?array $tenantScope,
        ?PermissionContext $context,
    ): array {
        if ($param->options !== [] || $param->optionsSource === null) {
            return $param->options;
        }
        $source = $param->optionsSource;
        $picklistName = $source['picklist'] ?? '';
        $tableName = $source['table'] ?? '';

        return match (true) {
            $picklistName !== '' => $this->loadPicklistOptions($safePrefix, $picklistName),
            $tableName !== '' => $this->loadTableOptions(
                $safePrefix,
                $tableName,
                $source['id_column'] ?? 'id',
                $source['label_column'] ?? 'name',
                $ownerUserId,
                $tenantScope,
                $context,
            ),
            default => [],
        };
    }

    /**
     * @return array<string, string>
     */
    private function loadPicklistOptions(string $safePrefix, string $picklistName): array
    {
        $recTable = SqlIdentifierValidator::quote($safePrefix . 'core_picklist_records');
        $valTable = SqlIdentifierValidator::quote($safePrefix . 'core_picklist_value_records');
        try {
            $sql = "SELECT v.`value`, v.`label` FROM {$valTable} AS v "
                . "INNER JOIN {$recTable} AS r ON r.`id` = v.`picklist_id` "
                . 'WHERE r.`name` = :name AND v.`is_active` = 1 ORDER BY v.`sort_order` ASC, v.`id` ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':name' => $picklistName]);
            $options = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $val = (string) ($row['value'] ?? '');
                if ($val !== '') {
                    $options[$val] = (string) ($row['label'] ?? $val);
                }
            }

            return $options;
        } catch (PDOException $e) {
            error_log('[SqlReportParameterOptionsResolver] loadPicklistOptions failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array{column: ?string, company_id: ?int, deny_all: bool}|null $tenantScope
     * @return array<string|int, string>
     */
    private function loadTableOptions(
        string $safePrefix,
        string $rawTable,
        string $idCol,
        string $labelCol,
        ?int $ownerUserId = null,
        ?array $tenantScope = null,
        ?PermissionContext $context = null,
    ): array {
        $tableName = str_replace('{prefix}', $safePrefix, $rawTable);
        if (!str_contains($rawTable, '{prefix}') && $safePrefix !== '' && !str_starts_with($tableName, $safePrefix)) {
            $tableName = $safePrefix . $tableName;
        }
        SqlIdentifierValidator::assertIdentifier($tableName, 'options_table');
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safeId = SqlIdentifierValidator::quote($idCol);
        $safeLabel = SqlIdentifierValidator::quote($labelCol);

        try {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
            [$whereSql, $params] = $this->buildTableOptionsSecurityClause(
                $tableName,
                $cols,
                $ownerUserId,
                $tenantScope,
                $context
            );
            if ($whereSql === null) {
                return [];
            }
            $sql = "SELECT {$safeId} AS `opt_id`, {$safeLabel} AS `opt_label` "
                . "FROM {$safeTable}{$whereSql} ORDER BY {$safeLabel} ASC LIMIT 500";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $options = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $key = $row['opt_id'] ?? null;
                if ($key !== null && (is_string($key) || is_int($key))) {
                    $options[$key] = (string) ($row['opt_label'] ?? $key);
                }
            }

            return $options;
        } catch (PDOException $e) {
            error_log('[SqlReportParameterOptionsResolver] loadTableOptions failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @param array{column: ?string, company_id: ?int, deny_all: bool}|null $tenantScope
     * @return array{0: ?string, 1: array<string, int>}
     */
    private function buildTableOptionsSecurityClause(
        string $tableName,
        array $cols,
        ?int $ownerUserId,
        ?array $tenantScope,
        ?PermissionContext $context,
    ): array {
        if ($tenantScope !== null && ($tenantScope['deny_all'] ?? false)) {
            return [null, []];
        }
        $clauses = isset($cols['special_access']) ? ['`special_access` = 1'] : [];
        $params = [];
        if (!$this->appendCompanyIsolationClause($tableName, $cols, $tenantScope, $context, $clauses, $params)) {
            return [null, []];
        }
        if ($ownerUserId !== null && $ownerUserId > 0 && isset($cols['owner'])) {
            $clauses[] = '`owner` = :opt_owner';
            $params[':opt_owner'] = $ownerUserId;
        }

        return [$clauses !== [] ? (' WHERE ' . implode(' AND ', $clauses)) : '', $params];
    }

    /**
     * @param array<string, mixed> $cols
     * @param array{column: ?string, company_id: ?int, deny_all: bool}|null $tenantScope
     * @param list<string> $clauses
     * @param array<string, int> $params
     */
    private function appendCompanyIsolationClause(
        string $tableName,
        array $cols,
        ?array $tenantScope,
        ?PermissionContext $context,
        array &$clauses,
        array &$params,
    ): bool {
        $effectiveCompanyId = $tenantScope['company_id'] ?? $context?->actorCompanyId;
        $needsIsolation = ($tenantScope !== null && $effectiveCompanyId !== null)
            || TierAccessPolicy::hasCompanyIsolationForTable($tableName)
            || ($context !== null && TierAccessPolicy::hasCompanyIsolationForContext($context));
        $tenantCol = $needsIsolation ? $this->resolveOptionsTenantColumn($tableName, $cols) : null;
        if ($tenantCol === null) {
            return true;
        }
        if ($effectiveCompanyId === null || $effectiveCompanyId <= 0) {
            return false;
        }
        $clauses[] = SqlIdentifierValidator::quote($tenantCol) . ' = :opt_cid';
        $params[':opt_cid'] = $effectiveCompanyId;

        return true;
    }

    /** @param array<string, mixed> $cols */
    private function resolveOptionsTenantColumn(string $tableName, array $cols): ?string
    {
        $isCompanies = str_ends_with($tableName, '_mod_companies_records') || $tableName === 'mod_companies_records';
        if ($isCompanies && isset($cols['id'])) {
            return 'id';
        }

        return isset($cols['company_id']) ? 'company_id' : null;
    }
}
