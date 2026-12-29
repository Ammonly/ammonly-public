<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EnginePicklistSchemaRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * SQL implementation of `EnginePicklistSchemaRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEnginePicklistSchemaRepository implements EnginePicklistSchemaRepositoryInterface
{
    private string $rawPicklistsTable;
    private string $rawValuesTable;
    private string $picklistsTable;
    private string $valuesTable;

    public function __construct(
        private PDO $pdo,
        string $tablePrefix,
    ) {
        $this->rawPicklistsTable = $tablePrefix . 'core_picklist_records';
        $this->rawValuesTable = $tablePrefix . 'core_picklist_value_records';
        $this->picklistsTable = SqlIdentifierValidator::quote($this->rawPicklistsTable);
        $this->valuesTable = SqlIdentifierValidator::quote($this->rawValuesTable);
    }

    /** {@inheritdoc} */
    public function resolveUniquePicklistName(int $moduleId, string $baseName): string
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->picklistsTable} WHERE `module_id` = :mod AND `name` = :name LIMIT 1"
        );
        $candidate = $baseName;
        $counter = 1;
        while (true) {
            $stmt->execute([':mod' => $moduleId, ':name' => $candidate]);
            if ($stmt->fetchColumn() === false) {
                return $candidate;
            }
            $counter++;
            $candidate = "{$baseName}_{$counter}";
        }
    }

    /** {@inheritdoc} */
    public function insertInlinePicklistHeader(
        int $moduleId,
        string $name,
        string $label,
        int $actorUserId,
    ): int {
        $hasOrigin = $this->hasOriginColumn($this->rawPicklistsTable);
        $oCol = $hasOrigin ? 'origin, ' : '';
        $oVal = $hasOrigin ? "'custom', " : '';
        $sql = "INSERT INTO {$this->picklistsTable} ("
            . "{$oCol}module_id, name, label, description, is_active, is_system, special_access, created_by, owner"
            . ") VALUES ("
            . "{$oVal}:module_id, :name, :label, :description, 1, 0, 1, :created_by, :owner"
            . ')';
        $effectiveOwner = $actorUserId > 0 ? $actorUserId : 1;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':module_id'   => $moduleId,
            ':name'        => $name,
            ':label'       => $label,
            ':description' => "Auto-created dictionary for field {$label}",
            ':created_by'  => $effectiveOwner,
            ':owner'       => $effectiveOwner,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function insertInlinePicklistValues(int $picklistId, array $preparedItems, int $actorUserId): void
    {
        $hasOrigin = $this->hasOriginColumn($this->rawValuesTable);
        $oCol = $hasOrigin ? 'origin, ' : '';
        $oVal = $hasOrigin ? "'custom', " : '';
        $sql = "INSERT INTO {$this->valuesTable} ("
            . "{$oCol}picklist_id, value, label, color, icon_class, sort_order, is_default, is_editable, is_active, "
            . 'created_by, owner) VALUES ('
            . "{$oVal}:picklist_id, :value, :label, :color, :icon_class, :sort_order, :is_default, 1, 1, "
            . ':created_by, :owner)';
        $stmt = $this->pdo->prepare($sql);
        $effectiveOwner = $actorUserId > 0 ? $actorUserId : 1;
        foreach ($preparedItems as $item) {
            $stmt->execute([
                ':picklist_id' => $picklistId,
                ':value'       => $item['code'],
                ':label'       => $item['label'],
                ':color'       => $item['color'],
                ':icon_class'  => $item['icon_class'],
                ':sort_order'  => $item['sort_order'],
                ':is_default'  => $item['is_default'],
                ':created_by'  => $effectiveOwner,
                ':owner'       => $effectiveOwner,
            ]);
        }
    }

    /** {@inheritdoc} */
    public function picklistValueCodeExists(int $picklistId, string $value, ?int $excludeId = null): bool
    {
        $sql = "SELECT `id` FROM {$this->valuesTable} WHERE `picklist_id` = :pid AND `value` = :val";
        $params = [':pid' => $picklistId, ':val' => $value];
        if ($excludeId !== null) {
            $sql .= ' AND `id` != :id';
            $params[':id'] = $excludeId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetch() !== false;
    }

    /** {@inheritdoc} */
    public function resetDefaultPicklistValues(int $picklistId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->valuesTable} SET `is_default` = 0 WHERE `picklist_id` = :pid"
        );
        $stmt->execute([':pid' => $picklistId]);
    }

    /** {@inheritdoc} */
    public function fetchNextPicklistSortOrder(int $picklistId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 10 FROM {$this->valuesTable} WHERE `picklist_id` = :pid"
        );
        $stmt->execute([':pid' => $picklistId]);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function isSystemPicklist(int $picklistId): bool
    {
        $stmt = $this->pdo->prepare("SELECT `is_system` FROM {$this->picklistsTable} WHERE `id` = :id");
        $stmt->execute([':id' => $picklistId]);

        return (int) $stmt->fetchColumn() === 1;
    }

    private function hasOriginColumn(string $rawTable): bool
    {
        $driver = strtolower((string) ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?? ''));

        return $driver !== ''
            && !str_contains($this->pdo::class, 'MockObject')
            && SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'origin');
    }
}
