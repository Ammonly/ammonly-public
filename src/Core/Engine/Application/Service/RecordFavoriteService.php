<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Repository\RecordCompanionTableResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Manages per-user favorite record flags stored in dedicated `{records_table}_favorites` tables
 * (with legacy `{prefix}core_record_favorites` fallback only for minimal SQLite unit-test fixtures).
 *
 * Uses atomic transactional DELETE-then-INSERT-IGNORE toggling to prevent TOCTOU double-click races.
 */
final readonly class RecordFavoriteService
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix((string) $resolvedPrefix)) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $resolvedPrefix));
        }
        $this->tablePrefix = $resolvedPrefix;
    }

    /**
     * Atomically toggles favorite state for a given record and user.
     */
    public function toggleFavorite(
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $recordsTable = null,
    ): bool {
        if (trim($moduleName) === '' || $recordId <= 0 || $userId <= 0) {
            return false;
        }

        $target = RecordCompanionTableResolver::resolveFavoritesTarget(
            $this->pdo,
            $this->tablePrefix,
            $moduleName,
            $recordsTable,
            !$this->pdo->inTransaction()
        );
        $table = $target['table'] ?? ($this->tablePrefix . 'core_record_favorites');
        $isDedicated = $target['table'] !== null && $target['isDedicated'];
        $quotedTable = SqlIdentifierValidator::quote($table);

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $isNowFavorite = $this->executeAtomicToggle($quotedTable, $isDedicated, $moduleName, $recordId, $userId);
            $this->commitIfOwned($ownTx);

            return $isNowFavorite;
        } catch (PDOException $e) {
            $this->rollBackIfOwned($ownTx);
            if ((string) $e->getCode() === '23000') {
                return true;
            }
            throw $e;
        }
    }

    /**
     * Checks if a record is marked as favorite by the given user.
     */
    public function isFavorite(
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $recordsTable = null,
    ): bool {
        $target = RecordCompanionTableResolver::resolveFavoritesTarget(
            $this->pdo,
            $this->tablePrefix,
            $moduleName,
            $recordsTable,
            false
        );
        $table = $target['table'] ?? ($this->tablePrefix . 'core_record_favorites');
        $quotedTable = SqlIdentifierValidator::quote($table);

        $isDedicated = $target['table'] !== null && $target['isDedicated'];
        $sql = $isDedicated
            ? "SELECT 1 FROM {$quotedTable} WHERE `record_id` = :record_id AND `user_id` = :user_id LIMIT 1"
            : "SELECT 1 FROM {$quotedTable} WHERE `module_name` = :module "
                . 'AND `record_id` = :record_id AND `user_id` = :user_id LIMIT 1';
        $params = $isDedicated
            ? [':record_id' => $recordId, ':user_id' => $userId]
            : [':module' => $moduleName, ':record_id' => $recordId, ':user_id' => $userId];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Returns list of record IDs marked as favorite by the user in this module.
     *
     * @return array<int>
     */
    public function getUserFavoriteRecordIds(
        string $moduleName,
        int $userId,
        ?string $recordsTable = null,
    ): array {
        $target = RecordCompanionTableResolver::resolveFavoritesTarget(
            $this->pdo,
            $this->tablePrefix,
            $moduleName,
            $recordsTable,
            false
        );
        $table = $target['table'] ?? ($this->tablePrefix . 'core_record_favorites');
        $quotedTable = SqlIdentifierValidator::quote($table);
        $isDedicated = $target['table'] !== null && $target['isDedicated'];
        $sql = $isDedicated
            ? "SELECT `record_id` FROM {$quotedTable} WHERE `user_id` = :user_id"
            : "SELECT `record_id` FROM {$quotedTable} WHERE `module_name` = :module AND `user_id` = :user_id";
        $params = $isDedicated ? [':user_id' => $userId] : [':module' => $moduleName, ':user_id' => $userId];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn(mixed $id): int => (int) $id, $ids);
    }

    private function executeAtomicToggle(
        string $quotedTable,
        bool $isDedicated,
        string $moduleName,
        int $recordId,
        int $userId,
    ): bool {
        $insertKeyword = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE'
            : 'INSERT IGNORE';
        if ($isDedicated) {
            $params = [':record_id' => $recordId, ':user_id' => $userId];
            $delSql = "DELETE FROM {$quotedTable} WHERE `record_id` = :record_id AND `user_id` = :user_id";
            $insSql = "{$insertKeyword} INTO {$quotedTable} (`record_id`, `user_id`) VALUES (:record_id, :user_id)";
        } else {
            $params = [':module' => $moduleName, ':record_id' => $recordId, ':user_id' => $userId];
            $delSql = "DELETE FROM {$quotedTable} WHERE `module_name` = :module "
                . 'AND `record_id` = :record_id AND `user_id` = :user_id';
            $insSql = "{$insertKeyword} INTO {$quotedTable} (`module_name`, `record_id`, `user_id`) "
                . 'VALUES (:module, :record_id, :user_id)';
        }
        $deleteStmt = $this->pdo->prepare($delSql);
        $deleteStmt->execute($params);
        if ($deleteStmt->rowCount() > 0) {
            return false;
        }
        $this->pdo->prepare($insSql)->execute($params);

        return true;
    }

    private function commitIfOwned(bool $ownTx): void
    {
        if ($ownTx && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    private function rollBackIfOwned(bool $ownTx): void
    {
        if ($ownTx && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
