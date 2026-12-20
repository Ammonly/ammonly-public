<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use DomainException;
use PDO;

/**
 * Infrastructure SQL repository managing `*_core_uitype_records` ownership and lifecycle.
 *
 * @package App\Core\Module\Infrastructure\Repository
 */
final readonly class SqlModuleUiTypeRepository
{
    private const int SURROGATE_ID_FLOOR = 10_000;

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
        $existingId = $this->resolveExistingUiTypeId($table, $name);

        if ($existingId !== null) {
            $ownerStmt = $this->pdo->prepare("SELECT `owner_module` FROM {$table} WHERE `id` = :id LIMIT 1");
            $ownerStmt->execute([':id' => $existingId]);
            $existingOwner = $ownerStmt->fetchColumn();
            if ($existingOwner !== $ownerModule) {
                $ownerLabel = ($existingOwner === false || $existingOwner === null || $existingOwner === '')
                    ? 'core'
                    : (string) $existingOwner;
                throw new DomainException("UiType name collision: '{$name}' is already owned by '{$ownerLabel}'.");
            }
            $this->updateRow($table, $existingId, $data);

            return;
        }

        $this->insertRow($table, $ownerModule, $name, $data, $userId);
    }

    /**
     * Removes module-owned UiTypes that are not referenced by any field; disables referenced ones.
     */
    public function unregisterUnused(string $ownerModule): int
    {
        $uitypesTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_uitype_records');
        $fieldsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$uitypesTable} WHERE `owner_module` = :owner");
        $stmt->execute([':owner' => $ownerModule]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $removed = 0;
        foreach ($ids as $rawId) {
            $id = (int) $rawId;
            $refStmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$fieldsTable} WHERE `uitype_id` = :id");
            $refStmt->execute([':id' => $id]);
            if ((int) $refStmt->fetchColumn() > 0) {
                $this->pdo->prepare("UPDATE {$uitypesTable} SET `special_access` = 0 WHERE `id` = :id")
                    ->execute([':id' => $id]);
                continue;
            }
            $this->pdo->prepare("DELETE FROM {$uitypesTable} WHERE `id` = :id AND `owner_module` = :owner")
                ->execute([':id' => $id, ':owner' => $ownerModule]);
            $removed++;
        }

        return $removed;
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
        $nextId = max(self::SURROGATE_ID_FLOOR, $currentMax + 1);
        $ins = $this->pdo->prepare(
            "INSERT INTO {$table} (`id`, `category`, `name`, `label`, `form_render_path`, "
            . "`search_render_path`, `db_type`, `example`, `description`, `icon_class`, "
            . "`is_searchable_type`, `supports_placeholder`, `owner_module`, `created_by`, `owner`) "
            . "VALUES (:id, :cat, :name, :lbl, :form, :search, :db, :ex, :desc, :icon, "
            . ":srch, :ph, :owner_mod, :uid, :owner)"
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

    private function resolveExistingUiTypeId(string $quotedTable, string $name): ?int
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $trimmed]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }
}
