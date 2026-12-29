<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureReassignmentRepositoryInterface;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * SQL implementation of StructureReassignmentRepositoryInterface.
 *
 * @package App\Modules\Panel\Identity\Structure\Infrastructure\Repository
 */
final readonly class SqlStructureReassignmentRepository implements StructureReassignmentRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (AppTier::tryFromPrefix($resolved) === null) {
            throw new InvalidArgumentException("Invalid tier prefix: {$resolved}");
        }
        $this->tablePrefix = $resolved;
    }

    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix);
    }

    public function executeInTransaction(callable $operation): void
    {
        $ownsTransaction = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $ownsTransaction = true;
        }
        try {
            $operation();
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function reparentChildStructures(int $sourceStructureId, int $targetStructureId): void
    {
        $structTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_structure_records');
        $stmt = $this->pdo->prepare("UPDATE {$structTable} SET `parent_id` = :target WHERE `parent_id` = :source");
        $stmt->execute([':target' => $targetStructureId, ':source' => $sourceStructureId]);
    }

    public function reassignStructureCoOwners(int $sourceStructureId, int $targetStructureId): void
    {
        $coOwnersTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_record_co_owners');
        $ignoreClause = $this->getUpdateIgnoreClause();
        $stmtCo = $this->pdo->prepare(
            "{$ignoreClause} {$coOwnersTable} SET `structure_id` = :target "
            . "WHERE `owner_type` = 'structure' AND `structure_id` = :source"
        );
        $stmtCo->execute([':target' => $targetStructureId, ':source' => $sourceStructureId]);

        $stmtClean = $this->pdo->prepare(
            "DELETE FROM {$coOwnersTable} WHERE `owner_type` = 'structure' AND `structure_id` = :source"
        );
        $stmtClean->execute([':source' => $sourceStructureId]);
    }

    public function reassignModuleRecordsFromStructure(int $sourceStructureId, int $targetStructureId): void
    {
        foreach ($this->fetchActiveModuleTables() as $tableName) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner_type')) {
                $safeTable = SqlIdentifierValidator::quote($tableName);
                $stmt = $this->pdo->prepare(
                    "UPDATE {$safeTable} SET `owner` = :target WHERE `owner_type` = 'structure' AND `owner` = :source"
                );
                $stmt->execute([':target' => $targetStructureId, ':source' => $sourceStructureId]);
            }
        }
    }

    public function isTargetUserAvailable(int $targetUserId): bool
    {
        $usersTableRaw = $this->tablePrefix . 'mod_users_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $usersTableRaw, 'special_access')) {
            return true;
        }

        $usersTableQuoted = SqlIdentifierValidator::quote($usersTableRaw);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$usersTableQuoted} WHERE `id` = :tid AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':tid' => $targetUserId]);

        return $stmt->fetchColumn() !== false;
    }

    public function countUserOwnedRecords(int $userId): int
    {
        $count = 0;
        foreach ($this->fetchActiveModuleTables() as $tableName) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner')) {
                $hasOwnerType = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner_type');
                $ownerTypeClause = $hasOwnerType ? " AND (`owner_type` = 'user' OR `owner_type` IS NULL)" : '';
                $safeTable = SqlIdentifierValidator::quote($tableName);
                $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$safeTable} WHERE `owner` = :uid{$ownerTypeClause}");
                $stmt->execute([':uid' => $userId]);
                $count += (int) $stmt->fetchColumn();
            }
        }

        return $count;
    }

    public function reassignUserOwnedModuleRecords(int $sourceUserId, int $targetUserId): void
    {
        foreach ($this->fetchActiveModuleTables() as $tableName) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner')) {
                $hasOwnerType = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner_type');
                $ownerTypeClause = $hasOwnerType ? " AND (`owner_type` = 'user' OR `owner_type` IS NULL)" : '';
                $safeTable = SqlIdentifierValidator::quote($tableName);
                $stmt = $this->pdo->prepare(
                    "UPDATE {$safeTable} SET `owner` = :target WHERE `owner` = :source{$ownerTypeClause}"
                );
                $stmt->execute([':target' => $targetUserId, ':source' => $sourceUserId]);
            }
        }
    }

    public function reassignUserCoOwners(int $sourceUserId, int $targetUserId): void
    {
        $coOwnersTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_record_co_owners');
        $ignoreClause = $this->getUpdateIgnoreClause();
        $stmtCo = $this->pdo->prepare(
            "{$ignoreClause} {$coOwnersTable} SET `user_id` = :target "
            . "WHERE (`owner_type` = 'user' OR `owner_type` IS NULL) AND `user_id` = :source"
        );
        $stmtCo->execute([':target' => $targetUserId, ':source' => $sourceUserId]);

        $stmtClean = $this->pdo->prepare(
            "DELETE FROM {$coOwnersTable} WHERE (`owner_type` = 'user' OR `owner_type` IS NULL) "
            . 'AND `user_id` = :source'
        );
        $stmtClean->execute([':source' => $sourceUserId]);
    }

    public function markUserDeleted(int $sourceUserId): void
    {
        $usersTable = $this->tablePrefix . 'mod_users_records';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, 'special_access')) {
            $quoted = SqlIdentifierValidator::quote($usersTable);
            $stmt = $this->pdo->prepare(
                "UPDATE {$quoted} SET `special_access` = 3, `status` = 'inactive' WHERE `id` = :source"
            );
            $stmt->execute([':source' => $sourceUserId]);
        }
    }

    /** @return list<string> */
    private function fetchActiveModuleTables(): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $stmt = $this->pdo->query(
            "SELECT `table_name` FROM {$table} WHERE `is_active` = 1 AND `table_name` IS NOT NULL"
        );
        if ($stmt === false) {
            return [];
        }

        $tables = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $name = trim((string) ($row['table_name'] ?? ''));
            if ($name !== '') {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    private function getUpdateIgnoreClause(): string
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return str_contains(strtolower($driver), 'sqlite') ? 'UPDATE OR IGNORE' : 'UPDATE IGNORE';
    }
}
