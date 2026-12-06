<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportParameterDefinition;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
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
     * @return array<string, array<string|int, string>>
     */
    public function resolveAll(AnalyticalReportDefinition $report, string $tablePrefix): array
    {
        $safePrefix = $tablePrefix !== ''
            ? SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix')
            : '';

        $resolved = [];
        foreach ($report->parameters as $param) {
            $options = $this->resolveSingle($param, $safePrefix);
            if ($options !== []) {
                $resolved[$param->name] = $options;
            }
        }

        return $resolved;
    }

    /**
     * @return array<string|int, string>
     */
    private function resolveSingle(ReportParameterDefinition $param, string $safePrefix): array
    {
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
     * @return array<string|int, string>
     */
    private function loadTableOptions(
        string $safePrefix,
        string $rawTable,
        string $idCol,
        string $labelCol,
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
            $where = isset($cols['special_access']) ? ' WHERE `special_access` = 1' : '';
            $sql = "SELECT {$safeId} AS `opt_id`, {$safeLabel} AS `opt_label` "
                . "FROM {$safeTable}{$where} ORDER BY {$safeLabel} ASC LIMIT 500";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute();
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
}
