<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Enriches Kanban card items with priority badges, relation labels, due date status, and summary badges.
 */
final readonly class KanbanCardEnricher
{
    private const array VALID_PREFIXES = ['p_', 'h_', 'c_', 's_'];

    private string $tablePrefix;

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
        $resolved = $tablePrefix !== null && in_array(trim($tablePrefix), self::VALID_PREFIXES, true)
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->tablePrefix = in_array($resolved, self::VALID_PREFIXES, true) ? $resolved : 'p_';
    }

    public function detectPriorityPicklistId(int $moduleId): int
    {
        if ($moduleId <= 0) {
            return 0;
        }
        $result = 0;
        try {
            $table = $this->resolveTable('core_field_records');
            if (SqlIdentifierValidator::isValid($table)) {
                $safeTable = SqlIdentifierValidator::quote($table);
                $sql = "SELECT `picklist_id` FROM {$safeTable} "
                    . "WHERE `module_id` = :mid AND `field_key` = 'priority' AND `special_access` = 1 LIMIT 1";
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':mid' => $moduleId]);
                $val = $stmt->fetchColumn();
                $result = is_numeric($val) ? (int) $val : 0;
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $result;
    }

    /**
     * @param list<int> $picklistIds
     * @return array<int, array<string, array{label: string, color: string, icon_class: string}>>
     */
    public function loadPicklistValuesMap(array $picklistIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter($picklistIds, static fn(int $id): bool => $id > 0)));
        if ($uniqueIds === []) {
            return [];
        }
        $inClause = implode(',', array_fill(0, count($uniqueIds), '?'));
        $map = [];
        try {
            $table = $this->resolveTable('core_picklist_value_records');
            if (!SqlIdentifierValidator::isValid($table)) {
                return [];
            }
            $safeTable = SqlIdentifierValidator::quote($table);
            $sql = "SELECT `picklist_id`, `value`, `label`, COALESCE(`color`, 'secondary') AS `color`, "
                . "COALESCE(`icon_class`, 'bi bi-tag') AS `icon_class` FROM {$safeTable} "
                . "WHERE `picklist_id` IN ({$inClause}) AND `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($uniqueIds);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int) $row['picklist_id']][(string) $row['value']] = [
                    'label' => (string) $row['label'], 'color' => (string) $row['color'],
                    'icon_class' => (string) $row['icon_class'],
                ];
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $map;
    }

    /**
     * @param list<array<string, mixed>> $summaryFields
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, string>>
     */
    public function loadRelationLabelsMap(
        array $summaryFields, array $rows, ?PermissionContext $context = null, ?PermissionGuard $guard = null,
    ): array {
        if ($rows === []) {
            return [];
        }
        $map = [];
        foreach ($summaryFields as $field) {
            $table = (string) ($field['relation_table'] ?? '');
            $labels = $this->fetchFieldRelationLabels($field, $rows, $context, $guard);
            if ($labels !== [] && $table !== '') {
                $map[$table] = array_replace($map[$table] ?? [], $labels);
            }
        }

        return $map;
    }

    /** @param array<string, mixed> $field @param list<array<string, mixed>> $rows @return array<string, string> */
    public function fetchFieldRelationLabels(
        array $field, array $rows, ?PermissionContext $context = null, ?PermissionGuard $guard = null,
    ): array {
        $table = (string) ($field['relation_table'] ?? '');
        $keyCol = (string) ($field['relation_key'] ?? 'id');
        $labelCol = (string) ($field['relation_label'] ?? 'name');
        $fieldKey = (string) ($field['field_key'] ?? '');
        $uniqueIds = ($fieldKey !== '' && $this->areValidRelationIdentifiers($table, $keyCol, $labelCol))
            ? $this->collectUniqueFieldValues($rows, $fieldKey)
            : [];
        if ($uniqueIds === []) {
            return [];
        }
        $params = $uniqueIds;
        $inList = implode(',', array_fill(0, count($uniqueIds), '?'));
        $where = [SqlIdentifierValidator::quote($keyCol) . " IN ({$inList})"];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')) {
            $where[] = '`special_access` = 1';
        }
        if (!$this->appendHelpdeskRelationFilter($table, $field, $context, $guard, $where, $params)) {
            return [];
        }
        $sql = 'SELECT ' . SqlIdentifierValidator::quote($keyCol) . ' AS `rel_id`, '
            . SqlIdentifierValidator::quote($labelCol) . ' AS `rel_label` FROM '
            . SqlIdentifierValidator::quote($table) . ' WHERE ' . implode(' AND ', $where);

        return $this->queryRelationLabelMap($sql, $params);
    }

    private function areValidRelationIdentifiers(string $table, string $keyCol, string $labelCol): bool
    {
        return SqlIdentifierValidator::isValid($table)
            && SqlIdentifierValidator::isValid($keyCol)
            && SqlIdentifierValidator::isValid($labelCol);
    }

    /** @param list<array<string, mixed>> $rows @return list<mixed> */
    private function collectUniqueFieldValues(array $rows, string $fieldKey): array
    {
        $rawIds = [];
        foreach ($rows as $r) {
            if (isset($r[$fieldKey]) && $r[$fieldKey] !== '') {
                $rawIds[] = $r[$fieldKey];
            }
        }

        return array_values(array_unique($rawIds));
    }

    /** @param array<string, mixed> $field @param list<string> $where @param list<mixed> $params */
    private function appendHelpdeskRelationFilter(
        string $table, array $field, ?PermissionContext $context, ?PermissionGuard $guard,
        array &$where, array &$params,
    ): bool {
        $isHd = str_starts_with($table, 'h_') || $context?->actorTierId === AppTier::Helpdesk->tierId();
        if (!$isHd || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'company_id')) {
            return true;
        }
        if ($context === null || !$context->isAuthenticated()) {
            return false;
        }
        $relMod = (string) ($field['relation_module'] ?? '');
        $hasAllCompanies = $guard !== null
            && $guard->canView($context, 'all_companies', $relMod !== '' ? $relMod : null);
        $allowed = true;
        if (!$hasAllCompanies) {
            $allowed = $context->actorCompanyId !== null && $context->actorCompanyId > 0;
            if ($allowed) {
                $where[] = '`company_id` = ?';
                $params[] = $context->actorCompanyId;
            }
        }

        return $allowed;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, string>
     */
    private function queryRelationLabelMap(string $sql, array $params): array
    {
        $labels = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $labels[(string) $row['rel_id']] = (string) $row['rel_label'];
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $labels;
    }

    /**
     * @param array<string, array{label: string, color: string, icon_class: string}> $picklist
     * @return array{label: string, color: string}
     */
    public function resolvePriorityMeta(?string $priority, array $picklist): array
    {
        if ($priority === null || $priority === '') {
            return ['label' => 'Normal', 'color' => 'secondary'];
        }
        if (isset($picklist[$priority])) {
            return [
                'label' => (string) $picklist[$priority]['label'],
                'color' => (string) ($picklist[$priority]['color'] ?? 'secondary'),
            ];
        }
        $map = [
            'p1_critical' => ['label' => 'Critical (P1)', 'color' => 'danger'],
            'p2_high'     => ['label' => 'High (P2)',     'color' => 'orange'],
            'p3_medium'   => ['label' => 'Medium (P3)',   'color' => 'yellow'],
            'p4_low'      => ['label' => 'Low (P4)',      'color' => 'azure'],
            'critical'    => ['label' => 'Critical',      'color' => 'danger'],
            'urgent'      => ['label' => 'Urgent',        'color' => 'danger'],
            'high'        => ['label' => 'High',          'color' => 'orange'],
            'normal'      => ['label' => 'Normal',        'color' => 'azure'],
            'medium'      => ['label' => 'Medium',        'color' => 'yellow'],
            'low'         => ['label' => 'Low',           'color' => 'secondary'],
        ];

        return $map[strtolower($priority)] ?? [
            'label' => ucfirst(str_replace('_', ' ', $priority)),
            'color' => 'secondary',
        ];
    }

    public function resolveRelationIcon(string $module): string
    {
        return match ($module) {
            'companies', 'accounts'             => 'bi bi-building',
            'contacts', 'users', 'system_users' => 'bi bi-person',
            'system_administrators'             => 'bi bi-shield-lock',
            'tickets'                           => 'bi bi-ticket-detailed',
            'contracts'                         => 'bi bi-file-earmark-text',
            'projects'                          => 'bi bi-kanban',
            'tasks', 'project_tasks'            => 'bi bi-check2-square',
            'products'                          => 'bi bi-box-seam',
            'services'                          => 'bi bi-tools',
            'documents'                         => 'bi bi-file-earmark-arrow-down',
            default                             => 'bi bi-link-45deg',
        };
    }

    /** @param array<string, mixed> $row */
    public function extractCardNumber(
        array $row,
        string $codeField = '',
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
        string $module = ''
    ): string {
        $candidates = array_values(array_unique(array_filter([
            trim($codeField),
            'ticket_no', 'project_no', 'order_number', 'quote_number', 'inquiry_number',
            'cart_number', 'invoice_number', 'contract_no', 'rma_number', 'code',
        ])));
        foreach ($candidates as $col) {
            $raw = isset($row[$col]) && is_scalar($row[$col]) ? trim((string) $row[$col]) : '';
            if ($raw !== '' && $this->canReadField($context, $guard, $module, $col)) {
                return $raw;
            }
        }

        return '#' . (int) ($row['id'] ?? 0);
    }

    /** @param array<string, mixed> $row */
    public function extractDueDate(
        array $row,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
        string $module = ''
    ): ?string {
        foreach (['resolution_due', 'target_end_date', 'end_date', 'due_date'] as $col) {
            if (
                isset($row[$col])
                && is_string($row[$col])
                && $row[$col] !== ''
                && $this->canReadField($context, $guard, $module, $col)
            ) {
                return $row[$col];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>                                                                $row
     * @param list<array<string, mixed>>                                                          $summaryFields
     * @param array<int, array<string, array{label: string, color: string, icon_class: string}>>  $picklistMap
     * @param array<string, array<string, string>>                                                $relationMap
     * @return list<array<string, string>>
     */
    public function buildSummaryBadges(
        array $row,
        array $summaryFields,
        array $picklistMap,
        array $relationMap,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
        string $module = ''
    ): array {
        $badges = [];
        foreach ($summaryFields as $field) {
            $key = (string) $field['field_key'];
            if (
                !array_key_exists($key, $row)
                || $row[$key] === null
                || $row[$key] === ''
                || !$this->canReadField($context, $guard, $module, $key)
            ) {
                continue;
            }
            $badges[] = $this->formatSingleBadge($field, $key, (string) $row[$key], $picklistMap, $relationMap);
        }

        return $badges;
    }

    /**
     * @param array<string, mixed>                                                               $field
     * @param array<int, array<string, array{label: string, color: string, icon_class: string}>> $picklistMap
     * @param array<string, array<string, string>>                                               $relationMap
     * @return array<string, string>
     */
    private function formatSingleBadge(
        array $field,
        string $key,
        string $val,
        array $picklistMap,
        array $relationMap
    ): array {
        $uitype = (string) ($field['uitype_name'] ?? 'string_input');
        $pid = (int) ($field['picklist_id'] ?? 0);
        $relTable = (string) ($field['relation_table'] ?? '');
        $displayVal = $val;
        $color = 'secondary';
        $icon = 'bi bi-tag';
        if ($pid > 0 && isset($picklistMap[$pid][$val])) {
            $pMeta = $picklistMap[$pid][$val];
            $displayVal = (string) $pMeta['label'];
            $color = (string) ($pMeta['color'] ?? 'secondary');
            $icon = (string) ($pMeta['icon_class'] ?? 'bi bi-tag');
        } elseif ($relTable !== '' && isset($relationMap[$relTable][$val])) {
            $displayVal = (string) $relationMap[$relTable][$val];
            $icon = $this->resolveRelationIcon((string) ($field['relation_module'] ?? ''));
            $color = 'azure';
        } elseif (in_array($uitype, ['date_picker', 'datetime_picker'], true)) {
            $displayVal = substr($val, 0, 10);
            $icon = 'bi bi-calendar3';
        }

        return [
            'key' => $key, 'label' => (string) $field['label'], 'value' => $displayVal,
            'raw_value' => $val, 'icon' => $icon, 'color' => $color, 'uitype' => $uitype,
        ];
    }

    private function canReadField(
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        string $module,
        string $fieldKey
    ): bool {
        return $context === null || $guard === null || $module === ''
            || $guard->canField($context, $module, $fieldKey, 'read');
    }

    private function resolveTable(string $suffix): string
    {
        return $this->tablePrefix . $suffix;
    }
}
