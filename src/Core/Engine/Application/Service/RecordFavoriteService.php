<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Manages per-user favorite record flags stored in `{prefix}core_record_favorites`.
 *
 * Uses atomic transactional DELETE-then-INSERT-IGNORE toggling to prevent TOCTOU
 * double-click races and duplicate-key exceptions.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RecordFavoriteService
{
    /** @var list<string> */
    private const array ALLOWED_PREFIXES = ['p_', 'h_', 'c_', 's_'];

    private string $tablePrefix;

    /**
     * @param PDO         $pdo         Database connection.
     * @param string|null $tablePrefix Optional canonical tier table prefix (`p_`, `h_`, `c_`, `s_`).
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!in_array($resolvedPrefix, self::ALLOWED_PREFIXES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $resolvedPrefix));
        }
        $this->tablePrefix = $resolvedPrefix;
    }

    /**
     * Atomically toggles favorite state for a given record and user.
     *
     * Executes an atomic `DELETE` first; only when zero rows were removed does it execute
     * conflict-safe `INSERT IGNORE` / `INSERT OR IGNORE` within the transaction.
     *
     * @return bool True if record is now favorite, false if removed from favorites.
     */
    public function toggleFavorite(string $moduleName, int $recordId, int $userId): bool
    {
        if (trim($moduleName) === '' || $recordId <= 0 || $userId <= 0) {
            return false;
        }

        $quotedTable = $this->resolveQuotedTable();
        $params = [
            ':module'    => $moduleName,
            ':record_id' => $recordId,
            ':user_id'   => $userId,
        ];

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $isNowFavorite = $this->executeAtomicToggle($quotedTable, $params);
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

    /** @param array<string, int|string> $params */
    private function executeAtomicToggle(string $quotedTable, array $params): bool
    {
        $deleteSql = "DELETE FROM {$quotedTable} WHERE `module_name` = :module "
            . 'AND `record_id` = :record_id AND `user_id` = :user_id';
        $deleteStmt = $this->pdo->prepare($deleteSql);
        $deleteStmt->execute($params);
        if ($deleteStmt->rowCount() > 0) {
            return false;
        }

        $insertKeyword = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE'
            : 'INSERT IGNORE';
        $insertSql = "{$insertKeyword} INTO {$quotedTable} (`module_name`, `record_id`, `user_id`) "
            . 'VALUES (:module, :record_id, :user_id)';
        $this->pdo->prepare($insertSql)->execute($params);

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

    /**
     * Checks if a record is marked as favorite by the given user.
     */
    public function isFavorite(string $moduleName, int $recordId, int $userId): bool
    {
        $quotedTable = $this->resolveQuotedTable();
        $sql = "SELECT 1 FROM {$quotedTable} WHERE `module_name` = :module "
            . 'AND `record_id` = :record_id AND `user_id` = :user_id LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':module'    => $moduleName,
            ':record_id' => $recordId,
            ':user_id'   => $userId,
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Returns list of record IDs marked as favorite by the user in this module.
     *
     * @return array<int> List of favorite record IDs.
     */
    public function getUserFavoriteRecordIds(string $moduleName, int $userId): array
    {
        $quotedTable = $this->resolveQuotedTable();
        $sql = "SELECT `record_id` FROM {$quotedTable} WHERE `module_name` = :module AND `user_id` = :user_id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':module'  => $moduleName,
            ':user_id' => $userId,
        ]);

        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn(mixed $id): int => (int) $id, $ids);
    }

    private function resolveQuotedTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . 'core_record_favorites');
    }
}
