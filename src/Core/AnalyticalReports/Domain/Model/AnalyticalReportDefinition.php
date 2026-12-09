<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportException;

/**
 * Immutable declarative definition of a parameterized analytical report.
 *
 * Supports both structured table/join definitions and read-only parameterized `SELECT` templates
 * with `{prefix}` tier prefix substitution and automatic `WHERE` parameter bindings.
 *
 * @package App\Core\AnalyticalReports\Domain\Model
 */
final readonly class AnalyticalReportDefinition
{
    /**
     * @param string                          $key               Unique machine-readable report slug.
     * @param string                          $title             Human-readable report title.
     * @param list<ReportColumnDefinition>    $columns           Ordered output column definitions.
     * @param list<ReportParameterDefinition> $parameters        Declarative input filter parameters.
     * @param string                          $description       Optional report description.
     * @param string                          $category          Logical report group/category.
     * @param string                          $sourceModule      Module name checked via `PermissionGuard::canView()`.
     * @param list<string>                    $allowedTiers      Allowed tier names (`[]` or `['all']` for all tiers).
     * @param string|null                     $sourceTable       Base table name (supports `{prefix}` placeholder).
     * @param string                          $tableAlias        SQL alias for `$sourceTable`.
     * @param list<array<string, string>>     $joins             Optional declarative `JOIN` specifications.
     * @param list<string>                    $baseConditions    Static baseline `WHERE` predicates.
     * @param string|null                     $sqlTemplate       Optional read-only `SELECT` template.
     * @param list<string>                    $groupBy           Optional `GROUP BY` columns.
     * @param string|null                     $defaultSort       Optional default `ORDER BY` column or alias.
     * @param string                          $defaultOrder      Default sort direction (`ASC` or `DESC`).
     * @param int                             $maxRows           Maximum rows returned per execution.
     * @param bool                            $respectOwnerScope Whether module owner scope applies automatically.
     * @param string|null                     $ownerColumn       Owner column expression (e.g. `t.owner`).
     */
    public function __construct(
        public string $key,
        public string $title,
        public array $columns,
        public array $parameters = [],
        public string $description = '',
        public string $category = 'General',
        public string $sourceModule = '',
        public array $allowedTiers = [],
        public ?string $sourceTable = null,
        public string $tableAlias = 't',
        public array $joins = [],
        public array $baseConditions = [],
        public ?string $sqlTemplate = null,
        public array $groupBy = [],
        public ?string $defaultSort = null,
        public string $defaultOrder = 'DESC',
        public int $maxRows = 5000,
        public bool $respectOwnerScope = true,
        public ?string $ownerColumn = 't.owner',
        public string $requiredTool = '',
    ) {
        if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $this->key) !== 1) {
            throw new AnalyticalReportException(sprintf('Invalid analytical report key "%s".', $this->key));
        }
        if ($this->columns === []) {
            throw new AnalyticalReportException(
                sprintf('Analytical report "%s" must declare at least one column.', $this->key)
            );
        }
        if ($this->sourceTable === null && $this->sqlTemplate === null) {
            throw new AnalyticalReportException(
                sprintf('Analytical report "%s" must define either sourceTable or sqlTemplate.', $this->key)
            );
        }
    }

    /**
     * Checks whether this report is available for the given tier profile name.
     */
    public function isAvailableForTier(string $tierName): bool
    {
        $isWildcard = $this->allowedTiers === []
            || in_array('all', $this->allowedTiers, true)
            || in_array('*', $this->allowedTiers, true);
        if ($isWildcard) {
            return true;
        }

        return in_array(strtolower(trim($tierName)), array_map('strtolower', $this->allowedTiers), true);
    }

    /**
     * Hydrates a report definition from a declarative PHP array manifest.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $columns = self::hydrateColumns((array) ($data['columns'] ?? []));
        $parameters = self::hydrateParameters((array) ($data['parameters'] ?? []));
        $rawOrder = strtoupper(trim((string) ($data['default_order'] ?? 'DESC')));
        $rawTable = isset($data['source_table']) ? trim((string) $data['source_table']) : '';
        $rawSql = isset($data['sql_template']) ? trim((string) $data['sql_template']) : '';
        $rawSort = isset($data['default_sort']) ? trim((string) $data['default_sort']) : '';
        $ownerCol = self::resolveOwnerColumn($data);

        return new self(
            key: trim((string) ($data['key'] ?? '')),
            title: trim((string) ($data['title'] ?? $data['label'] ?? $data['key'] ?? '')),
            columns: $columns,
            parameters: $parameters,
            description: trim((string) ($data['description'] ?? '')),
            category: trim((string) ($data['category'] ?? 'General')),
            sourceModule: trim((string) ($data['source_module'] ?? '')),
            allowedTiers: self::toStringList($data['allowed_tiers'] ?? []),
            sourceTable: $rawTable !== '' ? $rawTable : null,
            tableAlias: trim((string) ($data['table_alias'] ?? 't')) ?: 't',
            joins: self::hydrateJoins((array) ($data['joins'] ?? [])),
            baseConditions: self::toStringList($data['base_conditions'] ?? []),
            sqlTemplate: $rawSql !== '' ? $rawSql : null,
            groupBy: self::toStringList($data['group_by'] ?? []),
            defaultSort: $rawSort !== '' ? $rawSort : null,
            defaultOrder: in_array($rawOrder, ['ASC', 'DESC'], true) ? $rawOrder : 'DESC',
            maxRows: max(1, min(50000, (int) ($data['max_rows'] ?? 5000))),
            respectOwnerScope: (bool) ($data['respect_owner_scope'] ?? true),
            ownerColumn: $ownerCol,
            requiredTool: trim((string) ($data['required_tool'] ?? '')),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function resolveOwnerColumn(array $data): ?string
    {
        if (!array_key_exists('owner_column', $data)) {
            return 't.owner';
        }
        $trimmed = $data['owner_column'] !== null ? trim((string) $data['owner_column']) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param array<mixed> $items
     * @return list<ReportColumnDefinition>
     */
    private static function hydrateColumns(array $items): array
    {
        $cols = [];
        foreach ($items as $col) {
            if ($col instanceof ReportColumnDefinition) {
                $cols[] = $col;
            } elseif (is_array($col)) {
                $cols[] = ReportColumnDefinition::fromArray($col);
            }
        }

        return $cols;
    }

    /**
     * @param array<mixed> $items
     * @return list<ReportParameterDefinition>
     */
    private static function hydrateParameters(array $items): array
    {
        $params = [];
        foreach ($items as $param) {
            if ($param instanceof ReportParameterDefinition) {
                $params[] = $param;
            } elseif (is_array($param)) {
                $params[] = ReportParameterDefinition::fromArray($param);
            }
        }

        return $params;
    }

    /**
     * @param array<mixed> $items
     * @return list<array<string, string>>
     */
    private static function hydrateJoins(array $items): array
    {
        $joins = [];
        foreach ($items as $join) {
            if (!is_array($join)) {
                continue;
            }
            $normalized = [];
            foreach ($join as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $normalized[$k] = $v;
                }
            }
            if ($normalized !== []) {
                $joins[] = $normalized;
            }
        }

        return $joins;
    }

    /**
     * @return list<string>
     */
    private static function toStringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $list = [];
        foreach ($raw as $val) {
            if (is_string($val) && trim($val) !== '') {
                $list[] = trim($val);
            }
        }

        return $list;
    }
}
