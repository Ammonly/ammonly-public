<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\AuditDataSanitizer;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\{CoOwnerSnapshotColumn, RecordSecurityRowReader};
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Loads CBAC-authorized field update rows from `{prefix}logs_audit_update_records` and coalesces
 * multi-field edits from a single save request (or 3-second actor save window) into one 360° Timeline entry.
 */
final readonly class RecordTimelineAuditLoader
{
    private const string MOD_AUDIT = 'logs_audit_update';
    private const int RAW_ROW_FETCH_LIMIT = 300;
    private const int MAX_AUDIT_GROUPS = 60;

    private RecordTimelineSecurityFilter $securityFilter;
    private RecordTimelineEntryFormatter $formatter;
    private AuditDataSanitizer $sanitizer;

    public function __construct(
        private ?PDO $pdo = null,
        ?RecordTimelineSecurityFilter $securityFilter = null,
        ?RecordTimelineEntryFormatter $formatter = null,
        ?AuditDataSanitizer $sanitizer = null,
    ) {
        $this->securityFilter = $securityFilter ?? new RecordTimelineSecurityFilter();
        $this->formatter = $formatter ?? new RecordTimelineEntryFormatter();
        $this->sanitizer = $sanitizer ?? new AuditDataSanitizer();
    }

    /** @return list<array<string, mixed>> */
    public function loadEntries(
        string $prefix,
        string $mod,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $tier = AppTier::tryFromPrefix($prefix);
        $table = $tier !== null ? $this->findTierTable($prefix . 'logs_audit_update_records') : null;
        $cols = $this->getTableColumns($table);
        $params = $tier !== null
            ? [':mod' => $mod, ':qmod' => $tier->value . '.' . $mod, ':rid' => $recordId]
            : [];
        $hdSuffix = ($table !== null && isset($cols['module_name'], $cols['record_id']))
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix, $cols, self::MOD_AUDIT, $context, $guard, $params
            )
            : null;
        if ($table === null || $hdSuffix === null) {
            return [];
        }

        $sql = $this->buildAuditSelectQuery($prefix, $table, $mod, $cols, $context, $hdSuffix, $params);
        $authorized = $this->filterReadableAuditRows(
            $this->securityFilter->filterAuthorizedRows(
                $this->safeFetchAll($sql, $params), self::MOD_AUDIT, $context, $guard
            ),
            $mod,
            $context,
            $guard
        );
        if ($authorized === []) {
            return [];
        }

        $fieldLabels = $this->loadModuleFieldLabels($prefix, $mod);

        return $this->groupAuthorizedRows($authorized, $fieldLabels);
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     */
    private function buildAuditSelectQuery(
        string $prefix,
        string $table,
        string $mod,
        array $cols,
        PermissionContext $context,
        string $hdSuffix,
        array &$params,
    ): string {
        $fieldExpr = isset($cols['field_key']) ? '`field_key`' : 'NULL AS `field_key`';
        $actorExpr = isset($cols['actor_id']) ? '`actor_id`' : '0 AS `actor_id`';
        $optCols = array_values(array_unique([
            'request_id',
            'old_value',
            'new_value',
            ...array_diff(RecordSecurityRowReader::SECURITY_COLUMNS, ['id']),
        ]));
        $extra = $this->buildOptionalSelectList($cols, $optCols, $table);
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $profClause = $this->buildSqlProfileFieldClause($prefix, $table, $mod, $cols, $context, $params);

        return "SELECT `id`, {$fieldExpr}, {$actorExpr}, `created_at`{$extra} "
            . 'FROM ' . SqlIdentifierValidator::quote($table)
            . ' WHERE (`module_name` = :mod OR `module_name` = :qmod) AND `record_id` = :rid'
            . "{$saClause}{$profClause}{$hdSuffix} ORDER BY `id` DESC LIMIT " . self::RAW_ROW_FETCH_LIMIT;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterReadableAuditRows(
        array $rows,
        string $mod,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        return array_values(array_filter(
            $rows,
            static function (array $row) use ($mod, $context, $guard): bool {
                $fieldKey = trim((string) ($row['field_key'] ?? ''));

                return $fieldKey === '' || $guard->canField($context, $mod, $fieldKey, 'read');
            }
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, string>      $fieldLabels
     * @return list<array<string, mixed>>
     */
    private function groupAuthorizedRows(array $rows, array $fieldLabels): array
    {
        /** @var array<string, array{head: array<string, mixed>, rows: list<array<string, mixed>>}> $buckets */
        $buckets = [];
        foreach ($rows as $row) {
            $key = $this->resolveGroupKey($row);
            if (!isset($buckets[$key])) {
                $buckets[$key] = ['head' => $row, 'rows' => []];
            }
            $buckets[$key]['rows'][] = $row;
        }

        $entries = [];
        foreach ($buckets as $bucket) {
            $entry = $this->buildGroupedAuditEntry($bucket['head'], $bucket['rows'], $fieldLabels);
            if ($entry !== null) {
                $entries[] = $entry;
                if (count($entries) >= self::MAX_AUDIT_GROUPS) {
                    break;
                }
            }
        }

        return $entries;
    }

    /** @param array<string, mixed> $row */
    private function resolveGroupKey(array $row): string
    {
        $actorId = (int) ($row['actor_id'] ?? 0);
        $requestId = trim((string) ($row['request_id'] ?? ''));
        if ($requestId !== '') {
            return $actorId . ':req:' . $requestId;
        }
        $created = trim((string) ($row['created_at'] ?? ''));
        if ($created === '') {
            return $actorId . ':ts:';
        }
        $hasTz = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $created) === 1;
        $parseTarget = $hasTz ? $created : ($created . ' UTC');
        $ts = strtotime($parseTarget);
        $window = $ts !== false ? (string) intdiv($ts, 3) : substr($created, 0, 19);

        return $actorId . ':ts:' . $window;
    }

    /**
     * @param array<string, mixed>       $head
     * @param list<array<string, mixed>> $groupRows
     * @param array<string, string>      $fieldLabels
     * @return array<string, mixed>|null
     */
    private function buildGroupedAuditEntry(array $head, array $groupRows, array $fieldLabels): ?array
    {
        $mergedByField = [];
        $hasGenericUpdate = false;

        foreach (array_reverse($groupRows) as $row) {
            $fk = trim((string) ($row['field_key'] ?? ''));
            if ($fk === '') {
                $hasGenericUpdate = true;
                continue;
            }
            $this->mergeFieldChange($mergedByField, $fk, $row, $fieldLabels[$fk] ?? '');
        }

        $changes = array_values(array_filter(
            $mergedByField,
            static fn(array $ch): bool => !$ch['has_values']
                || $ch['is_sensitive']
                || (string) ($ch['old_value'] ?? '') !== (string) ($ch['new_value'] ?? '')
        ));
        if ($changes === [] && !$hasGenericUpdate) {
            return null;
        }

        return $this->formatter->formatAudit([
            'id'         => (int) ($head['id'] ?? 0),
            'actor_id'   => (int) ($head['actor_id'] ?? 0),
            'created_at' => (string) ($head['created_at'] ?? ''),
            'field_key'  => $changes[0]['field_key'] ?? '',
            'changes'    => $changes,
        ]);
    }

    /**
     * @param array<string, array{
     *     field_key: string,
     *     label: string,
     *     old_value: ?string,
     *     new_value: ?string,
     *     has_values: bool,
     *     is_sensitive: bool
     * }> $mergedByField
     * @param array<string, mixed> $row
     */
    private function mergeFieldChange(array &$mergedByField, string $fk, array $row, string $label): void
    {
        $hasValues = array_key_exists('old_value', $row) || array_key_exists('new_value', $row);
        $isSensitive = $this->sanitizer->isSensitiveKey($fk)
            || ($row['old_value'] ?? null) === AuditDataSanitizer::REDACTED_PLACEHOLDER
            || ($row['new_value'] ?? null) === AuditDataSanitizer::REDACTED_PLACEHOLDER;
        $oldVal = $this->extractAuditValue($row, 'old_value', $isSensitive);
        $newVal = $this->extractAuditValue($row, 'new_value', $isSensitive);

        if (!isset($mergedByField[$fk])) {
            $mergedByField[$fk] = [
                'field_key'    => $fk,
                'label'        => $label,
                'old_value'    => $oldVal,
                'new_value'    => $newVal,
                'has_values'   => $hasValues,
                'is_sensitive' => $isSensitive,
            ];
            return;
        }

        $mergedByField[$fk]['new_value'] = $newVal;
        $mergedByField[$fk]['has_values'] = $mergedByField[$fk]['has_values'] || $hasValues;
        $mergedByField[$fk]['is_sensitive'] = $mergedByField[$fk]['is_sensitive'] || $isSensitive;
    }

    /** @param array<string, mixed> $row */
    private function extractAuditValue(array $row, string $column, bool $isSensitive): ?string
    {
        if ($isSensitive) {
            return AuditDataSanitizer::REDACTED_PLACEHOLDER;
        }

        return isset($row[$column]) ? (string) $row[$column] : null;
    }

    /** @return array<string, string> */
    private function loadModuleFieldLabels(string $prefix, string $mod): array
    {
        $fieldTable = $this->findTierTable($prefix . 'core_field_records');
        $modTable = $this->findTierTable($prefix . 'core_module_records');
        if ($fieldTable === null || $modTable === null) {
            return [];
        }
        $qFields = SqlIdentifierValidator::quote($fieldTable);
        $qMods = SqlIdentifierValidator::quote($modTable);
        $rows = $this->safeFetchAll(
            "SELECT f.`field_key`, f.`label` FROM {$qFields} f "
            . "INNER JOIN {$qMods} m ON m.`id` = f.`module_id` WHERE m.`name` = :m",
            [':m' => $mod]
        );
        $labels = [];
        foreach ($rows as $r) {
            $fk = trim((string) ($r['field_key'] ?? ''));
            $lbl = trim((string) ($r['label'] ?? ''));
            if ($fk !== '' && $lbl !== '') {
                $labels[$fk] = $lbl;
            }
        }

        return $labels;
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $optional
     */
    private function buildOptionalSelectList(array $cols, array $optional, string $table): string
    {
        $coOwners = $this->pdo !== null
            ? (new CoOwnerSnapshotColumn())->expressionForTable(
                $this->pdo, $table, SqlIdentifierValidator::quote($table)
            )
            : null;
        $parts = [];
        foreach ($optional as $col) {
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null) {
                $parts[] = $coOwners;
            } elseif (isset($cols[$col])) {
                $parts[] = SqlIdentifierValidator::quote($col);
            }
        }

        return $parts !== [] ? (', ' . implode(', ', $parts)) : '';
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     */
    private function buildSqlProfileFieldClause(
        string $prefix,
        string $table,
        string $mod,
        array $cols,
        PermissionContext $ctx,
        array &$params,
    ): string {
        $pfTbl = $this->findTierTable($prefix . 'core_profile_fields');
        if (!isset($cols['field_key']) || $pfTbl === null || $ctx->isSuperuser || ($ctx->actorProfileId ?? 0) <= 0) {
            return '';
        }
        $params[':pf_id'] = (int) $ctx->actorProfileId;
        $params[':pf_mod'] = $mod;
        $qPf = SqlIdentifierValidator::quote($pfTbl);
        $qTbl = SqlIdentifierValidator::quote($table);

        return " AND (`field_key` IS NULL OR `field_key` = '' OR NOT EXISTS (SELECT 1 FROM {$qPf} pf "
            . "WHERE pf.`profile_id` = :pf_id AND pf.`module_name` = :pf_mod "
            . "AND pf.`field_key` = {$qTbl}.`field_key` AND pf.`permission` = 'hide'))";
    }

    /** @return array<string, mixed> */
    private function getTableColumns(?string $table): array
    {
        return ($table !== null && $this->pdo !== null)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
    }

    private function findTierTable(string $tableName): ?string
    {
        return ($this->pdo !== null
            && SqlIdentifierValidator::isValid($tableName)
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) !== [])
            ? $tableName
            : null;
    }

    /** @param array<int|string, mixed> $params @return list<array<string, mixed>> */
    private function safeFetchAll(string $sql, array $params): array
    {
        try {
            $stmt = $this->pdo?->prepare($sql);
            $stmt?->execute($params);

            return $stmt !== null ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[RecordTimelineAuditLoader] ' . $e->getMessage());

            return [];
        }
    }
}
