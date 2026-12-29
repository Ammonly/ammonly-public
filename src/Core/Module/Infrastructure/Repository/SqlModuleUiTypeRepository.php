<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use DomainException;
use PDO;

/**
 * Infrastructure SQL repository managing `*_core_uitype_records` ownership and lifecycle.
 *
 * @package App\Core\Module\Infrastructure\Repository
 */
final readonly class SqlModuleUiTypeRepository
{
    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
    }

    /**
     * Inserts or updates a module-owned UiType record keyed by unique machine `name`.
     *
     * @param array{
     *     label: string,
     *     category: string,
     *     db_type: string,
     *     form_render_path: string|null,
     *     search_render_path: string|null,
     *     icon_class: string|null,
     *     example: string|null,
     *     description: string|null,
     *     is_searchable_type: int,
     *     supports_placeholder: int
     * } $data
     * @throws DomainException When the UiType name is already owned by core or another module.
     */
    public function upsert(string $ownerModule, string $name, array $data, int $userId): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_uitype_records');
        $existing = $this->findExistingUiType($table, $name);

        if ($existing !== null) {
            $existingOwner = $existing['owner_module'];
            if ($existingOwner !== $ownerModule) {
                $ownerLabel = ($existingOwner === null || $existingOwner === '')
                    ? 'core'
                    : $existingOwner;
                throw new DomainException("UiType name collision: '{$name}' is already owned by '{$ownerLabel}'.");
            }
            $this->updateRow($table, $existing['id'], $data);

            return;
        }

        $this->insertRow($table, $ownerModule, $name, $data, $userId);
    }

    /**
     * Removes module-owned UiTypes that are not referenced by any field; disables referenced ones in batched DML.
     */
    public function unregisterUnused(string $ownerModule): int
    {
        $uitypesTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_uitype_records');
        $fieldsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$uitypesTable} WHERE `owner_module` = :owner");
        $stmt->execute([':owner' => $ownerModule]);
        $ids = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
        if ($ids === []) {
            return 0;
        }

        $idPlaceholders = implode(',', array_fill(0, count($ids), '?'));
        $refStmt = $this->pdo->prepare(
            "SELECT DISTINCT `uitype_id` FROM {$fieldsTable} WHERE `uitype_id` IN ({$idPlaceholders})"
        );
        $refStmt->execute($ids);
        $referencedSet = array_fill_keys(array_map('intval', $refStmt->fetchAll(PDO::FETCH_COLUMN)), true);

        $toDisable = [];
        $toDelete = [];
        foreach ($ids as $id) {
            if (isset($referencedSet[$id])) {
                $toDisable[] = $id;
            } else {
                $toDelete[] = $id;
            }
        }
        if ($toDisable !== []) {
            $disablePh = implode(',', array_fill(0, count($toDisable), '?'));
            $this->pdo->prepare("UPDATE {$uitypesTable} SET `special_access` = 0 WHERE `id` IN ({$disablePh})")
                ->execute($toDisable);
        }
        if ($toDelete !== []) {
            $deletePh = implode(',', array_fill(0, count($toDelete), '?'));
            $this->pdo->prepare(
                "DELETE FROM {$uitypesTable} WHERE `owner_module` = ? AND `id` IN ({$deletePh})"
            )->execute([$ownerModule, ...$toDelete]);
        }

        return count($toDelete);
    }

    /** @param array<string, mixed> $data */
    private function updateRow(string $table, int $id, array $data): void
    {
        $upd = $this->pdo->prepare(
            "UPDATE {$table} SET `label` = :lbl, `category` = :cat, `db_type` = :db, "
            . "`form_render_path` = :form, `search_render_path` = :search, `icon_class` = :icon, "
            . "`example` = :ex, `description` = :desc, `is_searchable_type` = :srch, "
            . "`supports_placeholder` = :ph, `special_access` = 1 WHERE `id` = :id"
        );
        $upd->execute([
            ':lbl' => $data['label'], ':cat' => $data['category'], ':db' => $data['db_type'],
            ':form' => $data['form_render_path'], ':search' => $data['search_render_path'],
            ':icon' => $data['icon_class'], ':ex' => $data['example'], ':desc' => $data['description'],
            ':srch' => $data['is_searchable_type'], ':ph' => $data['supports_placeholder'], ':id' => $id,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function insertRow(string $table, string $ownerModule, string $name, array $data, int $userId): void
    {
        $isMysqlTx = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $this->pdo->inTransaction();
        $lockSuffix = $isMysqlTx ? ' FOR UPDATE' : '';
        $maxStmt = $this->pdo->query("SELECT COALESCE(MAX(`id`), 0) FROM {$table}{$lockSuffix}");
        $currentMax = $maxStmt !== false ? (int) $maxStmt->fetchColumn() : 0;
        $nextId = max(1, $currentMax + 1);
        $hasOrigin = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tablePrefix . 'core_uitype_records', 'origin');
        $originCol = $hasOrigin ? '`origin`, ' : '';
        $originVal = $hasOrigin ? "'extension', " : '';
        $ins = $this->pdo->prepare(
            "INSERT INTO {$table} (`id`, {$originCol}`category`, `name`, `label`, `form_render_path`, "
            . '`search_render_path`, `db_type`, `example`, `description`, `icon_class`, '
            . '`is_searchable_type`, `supports_placeholder`, `owner_module`, `created_by`, `owner`) '
            . "VALUES (:id, {$originVal}:cat, :name, :lbl, :form, :search, :db, :ex, :desc, :icon, "
            . ':srch, :ph, :owner_mod, :uid, :owner)'
        );
        $ins->execute([
            ':id' => $nextId, ':cat' => $data['category'], ':name' => $name, ':lbl' => $data['label'],
            ':form' => $data['form_render_path'], ':search' => $data['search_render_path'],
            ':db' => $data['db_type'], ':ex' => $data['example'], ':desc' => $data['description'],
            ':icon' => $data['icon_class'], ':srch' => $data['is_searchable_type'],
            ':ph' => $data['supports_placeholder'], ':owner_mod' => $ownerModule,
            ':uid' => $userId, ':owner' => $userId,
        ]);
    }

    /** @return array{id: int, owner_module: ?string}|null */
    private function findExistingUiType(string $quotedTable, string $name): ?array
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT `id`, `owner_module` FROM {$quotedTable} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $trimmed]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'owner_module' => isset($row['owner_module']) ? (string) $row['owner_module'] : null,
        ];
    }
}
