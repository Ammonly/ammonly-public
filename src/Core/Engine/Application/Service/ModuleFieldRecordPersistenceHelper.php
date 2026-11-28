<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use PDO;

/**
 * Persists and manages module field metadata records, composite expressions, and compensating rollbacks.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class ModuleFieldRecordPersistenceHelper
{
    private const string TABLE_FIELDS = 'core_field_records';
    private const string TABLE_MODULES = 'core_module_records';
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $fieldsTable;
    private string $modulesTable;

    public function __construct(
        private PDO $pdo,
        string $tablePrefix
    ) {
        $this->fieldsTable = SqlIdentifierValidator::quote($tablePrefix . self::TABLE_FIELDS);
        $this->modulesTable = SqlIdentifierValidator::quote($tablePrefix . self::TABLE_MODULES);
    }

    /** Checks if a field key already exists within the target module. */
    public function fieldKeyExists(int $moduleId, string $fieldKey): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->fieldsTable} WHERE `module_id` = :module_id AND `field_key` = :field_key LIMIT 1"
        );
        $stmt->execute([':module_id' => $moduleId, ':field_key' => $fieldKey]);

        return $stmt->fetchColumn() !== false;
    }

    /** Deletes a newly inserted field metadata row when physical column synchronization fails. */
    public function deleteFieldRecord(int $moduleId, int $fieldId): void
    {
        if ($fieldId <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$this->fieldsTable} WHERE `id` = :id AND `module_id` = :module_id"
        );
        $stmt->execute([':id' => $fieldId, ':module_id' => $moduleId]);
    }

    /**
     * Inserts the field metadata record into the database and returns its primary ID.
     *
     * @param array<string, mixed> $body
     */
    public function insertFieldRecord(
        int $moduleId,
        string $fieldKey,
        string $label,
        int $uitypeId,
        array $body,
        PermissionContext $context
    ): int {
        $tableAlias = $this->resolveTargetModuleAlias($moduleId);
        $columnExpression = $tableAlias . '.' . $fieldKey;
        $sortOrder = $this->resolveNextSortOrder($moduleId);
        $validationRules = $this->resolveCompositeFieldConfig(
            $moduleId,
            $tableAlias,
            $uitypeId,
            $body,
            $columnExpression
        );

        $fieldMeta = [
            'module_id'         => $moduleId,
            'field_key'         => $fieldKey,
            'label'             => $label,
            'uitype_id'         => $uitypeId,
            'column_expression' => $columnExpression,
            'validation_rules'  => $validationRules,
            'sort_order'        => $sortOrder,
        ];

        $stmt = $this->pdo->prepare($this->getFieldInsertSql());
        $stmt->execute($this->buildFieldInsertParams($fieldMeta, $body, $context));

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array{0: string|null, 1: string|null} */
    public function resolveRelationMetadata(?string $relationModule): array
    {
        if ($relationModule === null || $relationModule === '') {
            return [null, null];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `table_name`, `primary_key` FROM {$this->modulesTable} WHERE `name` = :name LIMIT 1"
        );
        $stmt->execute([':name' => $relationModule]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $table = !empty($row['table_name']) ? (string) $row['table_name'] : null;
            $key = !empty($row['primary_key']) ? (string) $row['primary_key'] : 'id';

            return [$table, $key];
        }

        return [null, null];
    }

    /** @param array<int, string> $compositeKeys */
    public function hideSubfields(int $moduleId, array $compositeKeys): void
    {
        if ($compositeKeys === []) {
            return;
        }
        $inClause = implode(',', array_fill(0, count($compositeKeys), '?'));
        $sql = "UPDATE {$this->fieldsTable} "
            . "SET `hidden_views` = 'create,edit,detail,list', `updated_at` = ? "
            . "WHERE `module_id` = ? AND `field_key` IN ({$inClause})";
        $this->pdo->prepare($sql)->execute(
            array_merge([date(self::SQL_DATETIME_FORMAT), $moduleId], $compositeKeys)
        );
    }

    /** @param array<string, mixed> $body */
    private function resolveCompositeFieldConfig(
        int $moduleId,
        string $tableAlias,
        int $uitypeId,
        array $body,
        string &$columnExpression
    ): ?string {
        if ($uitypeId !== 1010 && empty($body['composite_fields'])) {
            return null;
        }

        $compositeKeys = $this->resolveCompositeKeys($body['composite_fields'] ?? []);
        if ($compositeKeys === []) {
            return null;
        }

        $columnExpression = $this->buildCompositeColumnExpression($moduleId, $tableAlias, $compositeKeys);
        if (!empty($body['hide_subfields'])) {
            $this->hideSubfields($moduleId, $compositeKeys);
        }

        $rules = ['composite_fields' => $compositeKeys, 'separator' => ' '];
        $hasPostalOrCity = in_array('address_postal_code', $compositeKeys, true)
            || in_array('address_city', $compositeKeys, true);
        if (in_array('address_building_number', $compositeKeys, true) && $hasPostalOrCity) {
            $rules['format'] = 'address';
        }

        return json_encode($rules, JSON_UNESCAPED_UNICODE) ?: null;
    }

    /**
     * @param array<string, mixed> $fieldMeta
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function buildFieldInsertParams(array $fieldMeta, array $body, PermissionContext $context): array
    {
        [$relModule, $relTable, $relKey] = $this->resolveRelationParams($body);
        $now = date(self::SQL_DATETIME_FORMAT);

        return [
            ':module_id'         => (int) $fieldMeta['module_id'],
            ':field_key'         => (string) $fieldMeta['field_key'],
            ':column_expression' => (string) $fieldMeta['column_expression'],
            ':label'             => (string) $fieldMeta['label'],
            ':uitype_id'         => (int) $fieldMeta['uitype_id'],
            ':section_id'        => !empty($body['section_id']) && (int) $body['section_id'] > 0
                ? (int) $body['section_id'] : null,
            ':picklist_id'       => !empty($body['picklist_id']) && (int) $body['picklist_id'] > 0
                ? (int) $body['picklist_id'] : null,
            ':relation_module'   => $relModule,
            ':relation_table'    => $relTable,
            ':relation_key'      => $relKey,
            ':placeholder'       => $this->cleanOptionalString($body['placeholder'] ?? null),
            ':default_value'     => $this->cleanOptionalString($body['default_value'] ?? null),
            ':hidden_views'      => $this->resolveHiddenViews($body['hidden_views'] ?? null),
            ':validation_rules'  => $fieldMeta['validation_rules'] ?? null,
            ':is_mandatory'      => empty($body['is_mandatory']) ? 0 : 1,
            ':is_unique'         => empty($body['is_unique']) ? 0 : 1,
            ':is_quick_create'   => empty($body['is_quick_create']) ? 0 : 1,
            ':is_global_search'  => empty($body['is_global_search']) ? 0 : 1,
            ':sort_order'        => (int) $fieldMeta['sort_order'],
            ':created_by'        => $context->actorUserId,
            ':owner'             => $context->actorUserId,
            ':created_at'        => $now,
            ':updated_at'        => $now,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private function resolveRelationParams(array $body): array
    {
        $relModule = !empty($body['relation_module']) ? trim((string) $body['relation_module']) : null;
        $relTable = !empty($body['relation_table']) ? (string) $body['relation_table'] : null;
        $relKey = !empty($body['relation_key']) ? (string) $body['relation_key'] : null;
        if ($relModule !== null && ($relTable === null || $relKey === null)) {
            [$relTable, $relKey] = $this->resolveRelationMetadata($relModule);
        }

        return [
            $relModule !== null ? SqlIdentifierValidator::assertIdentifier($relModule) : null,
            $relTable !== null ? SqlIdentifierValidator::assertIdentifier($relTable) : null,
            $relKey !== null ? SqlIdentifierValidator::assertIdentifier($relKey) : null,
        ];
    }

    private function cleanOptionalString(mixed $val): ?string
    {
        $trimmed = trim((string) ($val ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }

    private function getFieldInsertSql(): string
    {
        return "INSERT INTO {$this->fieldsTable} ("
            . 'module_id, field_key, column_expression, label, uitype_id, section_id, picklist_id, '
            . 'relation_module, relation_table, relation_key, placeholder, default_value, hidden_views, '
            . 'validation_rules, is_mandatory, is_unique, is_quick_create, is_global_search, '
            . 'is_sortable, is_filterable, is_system, is_readonly, is_summary, '
            . 'sort_order, created_by, owner, special_access, created_at, updated_at) VALUES ('
            . ':module_id, :field_key, :column_expression, :label, :uitype_id, :section_id, :picklist_id, '
            . ':relation_module, :relation_table, :relation_key, :placeholder, :default_value, :hidden_views, '
            . ':validation_rules, :is_mandatory, :is_unique, :is_quick_create, :is_global_search, '
            . '1, 1, 0, 0, 0, :sort_order, :created_by, :owner, 1, :created_at, :updated_at)';
    }

    private function resolveTargetModuleAlias(int $moduleId): string
    {
        $stmt = $this->pdo->prepare("SELECT `table_alias` FROM {$this->modulesTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $moduleId]);
        $alias = $stmt->fetchColumn();

        return ($alias !== false && $alias !== '') ? (string) $alias : 'c';
    }

    private function resolveNextSortOrder(int $moduleId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 10 FROM {$this->fieldsTable} WHERE `module_id` = :module_id"
        );
        $stmt->execute([':module_id' => $moduleId]);

        return (int) $stmt->fetchColumn();
    }

    private function resolveHiddenViews(mixed $hiddenViews): ?string
    {
        if (is_array($hiddenViews)) {
            $filtered = array_filter(array_map('trim', array_map('strval', $hiddenViews)));

            return $filtered !== [] ? implode(',', $filtered) : null;
        }

        return (is_string($hiddenViews) && trim($hiddenViews) !== '') ? trim($hiddenViews) : null;
    }

    /** @return array<int, string> */
    private function resolveCompositeKeys(mixed $compositeFields): array
    {
        if (!is_array($compositeFields)) {
            return [];
        }
        $keys = array_values(array_filter(array_map('trim', array_map('strval', $compositeFields))));
        foreach ($keys as $k) {
            SqlIdentifierValidator::assertIdentifier($k);
        }

        return $keys;
    }

    /** @param array<int, string> $compositeKeys */
    private function buildCompositeColumnExpression(int $moduleId, string $tableAlias, array $compositeKeys): string
    {
        $inClause = implode(',', array_fill(0, count($compositeKeys), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `field_key`, `column_expression` FROM {$this->fieldsTable} "
            . "WHERE `module_id` = ? AND `field_key` IN ({$inClause})"
        );
        $stmt->execute(array_merge([$moduleId], $compositeKeys));
        /** @var array<string, string> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $expressions = [];
        foreach ($compositeKeys as $key) {
            $expr = $rows[$key] ?? ($tableAlias . '.' . $key);
            $expressions[] = "NULLIF({$expr}, '')";
        }

        return "CONCAT_WS(' ', " . implode(', ', $expressions) . ')';
    }
}
