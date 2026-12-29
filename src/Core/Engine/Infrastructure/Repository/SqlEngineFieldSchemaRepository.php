<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineFieldSchemaRepositoryInterface;
use InvalidArgumentException;
use PDO;

/**
 * SQL implementation of `EngineFieldSchemaRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineFieldSchemaRepository implements EngineFieldSchemaRepositoryInterface
{
    private const string WHERE_ID_AND_MODULE = 'WHERE `id` = :id AND `module_id` = :module_id';

    private string $fieldsTable;
    private string $modulesTable;
    private string $sectionsTable;

    public function __construct(
        private PDO $pdo,
        string $tablePrefix,
    ) {
        $this->fieldsTable = SqlIdentifierValidator::quote($tablePrefix . 'core_field_records');
        $this->modulesTable = SqlIdentifierValidator::quote($tablePrefix . 'core_module_records');
        $this->sectionsTable = SqlIdentifierValidator::quote($tablePrefix . 'core_section_records');
    }

    /** {@inheritdoc} */
    public function fieldKeyExists(int $moduleId, string $fieldKey): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->fieldsTable} WHERE `module_id` = :module_id AND `field_key` = :field_key LIMIT 1"
        );
        $stmt->execute([':module_id' => $moduleId, ':field_key' => $fieldKey]);

        return $stmt->fetchColumn() !== false;
    }

    /** {@inheritdoc} */
    public function deleteFieldRecord(int $moduleId, int $fieldId): void
    {
        if ($fieldId <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$this->fieldsTable} WHERE `id` = :id " . 'AND `module_id` = :module_id'
        );
        $stmt->execute([':id' => $fieldId, ':module_id' => $moduleId]);
    }

    /** {@inheritdoc} */
    public function fetchFieldCreationContext(int $moduleId, array $compositeKeys = []): array
    {
        $aliasStmt = $this->pdo->prepare("SELECT `table_alias` FROM {$this->modulesTable} WHERE `id` = :id LIMIT 1");
        $aliasStmt->execute([':id' => $moduleId]);
        $rawAlias = $aliasStmt->fetchColumn();
        $alias = ($rawAlias !== false && $rawAlias !== '') ? (string) $rawAlias : 'c';

        $sortStmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 10 FROM {$this->fieldsTable} WHERE `module_id` = :module_id"
        );
        $sortStmt->execute([':module_id' => $moduleId]);
        $sortOrder = (int) $sortStmt->fetchColumn();

        $expressions = [];
        if ($compositeKeys !== []) {
            $inClause = implode(',', array_fill(0, count($compositeKeys), '?'));
            $exprStmt = $this->pdo->prepare(
                "SELECT `field_key`, `column_expression` FROM {$this->fieldsTable} "
                . "WHERE `module_id` = ? AND `field_key` IN ({$inClause})"
            );
            $exprStmt->execute(array_merge([$moduleId], $compositeKeys));
            /** @var array<string, string> $expressions */
            $expressions = $exprStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        return [
            'alias'       => $alias,
            'sort_order'  => $sortOrder,
            'expressions' => $expressions,
        ];
    }

    /** {@inheritdoc} */
    public function insertFieldRow(array $insertParams): int
    {
        $sql = "INSERT INTO {$this->fieldsTable} ("
            . 'module_id, field_key, column_expression, label, uitype_id, section_id, picklist_id, '
            . 'relation_module, relation_table, relation_key, placeholder, default_value, hidden_views, '
            . 'validation_rules, is_mandatory, is_unique, is_quick_create, is_global_search, '
            . 'is_sortable, is_filterable, is_system, is_readonly, is_summary, '
            . 'sort_order, created_by, owner, special_access, created_at, updated_at) VALUES ('
            . ':module_id, :field_key, :column_expression, :label, :uitype_id, :section_id, :picklist_id, '
            . ':relation_module, :relation_table, :relation_key, :placeholder, :default_value, :hidden_views, '
            . ':validation_rules, :is_mandatory, :is_unique, :is_quick_create, :is_global_search, '
            . '1, 1, 0, 0, 0, :sort_order, :created_by, :owner, 1, :created_at, :updated_at)';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($insertParams);

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function resolveRelationMetadata(string $relationModule): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT `table_name`, `primary_key` FROM {$this->modulesTable} WHERE `name` = :name LIMIT 1"
        );
        $stmt->execute([':name' => $relationModule]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [null, null];
        }
        $table = !empty($row['table_name']) ? (string) $row['table_name'] : null;
        $key = !empty($row['primary_key']) ? (string) $row['primary_key'] : 'id';

        return [$table, $key];
    }

    /** {@inheritdoc} */
    public function hideSubfields(int $moduleId, array $compositeKeys, string $updatedAt): void
    {
        if ($compositeKeys === []) {
            return;
        }
        $inClause = implode(',', array_fill(0, count($compositeKeys), '?'));
        $sql = "UPDATE {$this->fieldsTable} "
            . "SET `hidden_views` = 'create,edit,detail,list', `updated_at` = ? "
            . "WHERE `module_id` = ? AND `field_key` IN ({$inClause})";
        $this->pdo->prepare($sql)->execute(array_merge([$updatedAt, $moduleId], $compositeKeys));
    }

    /** {@inheritdoc} */
    public function applyFieldReorderBatch(
        int $moduleId,
        array $referencedSectionIds,
        array $updates,
        bool $includeSectionAssignment,
        string $updatedAt,
    ): int {
        $this->assertSectionsBelongToModule($moduleId, $referencedSectionIds);
        $sql = $includeSectionAssignment
            ? "UPDATE {$this->fieldsTable} SET `sort_order` = :sort_order, "
                . '`section_id` = :section_id, `updated_at` = :updated_at ' . self::WHERE_ID_AND_MODULE
            : "UPDATE {$this->fieldsTable} SET `sort_order` = :sort_order, `updated_at` = :updated_at "
                . self::WHERE_ID_AND_MODULE;
        $stmt = $this->pdo->prepare($sql);
        $updatedCount = 0;
        foreach ($updates as $entry) {
            $binds = [
                ':sort_order' => $entry['sort_order'],
                ':updated_at' => $updatedAt,
                ':id'         => $entry['id'],
                ':module_id'  => $moduleId,
            ];
            if ($includeSectionAssignment) {
                $binds[':section_id'] = $entry['section_id'];
            }
            $stmt->execute($binds);
            $updatedCount++;
        }

        return $updatedCount;
    }

    /** @param list<int> $sectionIds */
    private function assertSectionsBelongToModule(int $moduleId, array $sectionIds): void
    {
        $uniqueIds = array_values(array_unique($sectionIds));
        if ($uniqueIds === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($uniqueIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->sectionsTable} WHERE `module_id` = ? AND `id` IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$moduleId], $uniqueIds));
        $ownedIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        foreach ($uniqueIds as $secId) {
            if (!in_array($secId, $ownedIds, true)) {
                throw new InvalidArgumentException(
                    sprintf('Section #%d does not belong to module #%d.', $secId, $moduleId)
                );
            }
        }
    }
}
