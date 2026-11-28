<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Transformer\SharedEmailsTransformer;
use App\Core\Engine\Domain\Repository\RecordSharedEmailRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;
use PDOException;
use PDOStatement;

/**
 * SQL repository managing `{prefix}core_record_shared_emails` rows for UIType 7009 (`shared_with`)
 * strictly isolated to the active tier prefix and guarded by atomic transactions.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final class SqlRecordSharedEmailRepository implements RecordSharedEmailRepositoryInterface, ResettableCacheInterface
{
    private const string TIER_PREFIX_PATTERN = '/^[phcs]_$/';

    /** @var array<int, array<string, bool>> */
    private static array $tableExistsCache = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function clearTableCache(): void
    {
        self::$tableExistsCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearTableCache();
    }

    /** {@inheritdoc} */
    public function findSharedEmails(string $moduleName, int $recordId): array
    {
        $table = $this->resolveTable($moduleName);
        if ($table === null || $recordId <= 0) {
            return [];
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(sprintf(
            'SELECT `first_name`, `last_name`, `email` FROM %s '
            . 'WHERE `module_name` = :mod AND `record_id` = :rid ORDER BY `id` ASC',
            $safeTable
        ));
        $stmt->execute([':mod' => $moduleName, ':rid' => $recordId]);

        $entries = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row) && isset($row['email']) && (string) $row['email'] !== '') {
                $entries[] = [
                    'first_name' => (string) ($row['first_name'] ?? ''),
                    'last_name'  => (string) ($row['last_name'] ?? ''),
                    'email'      => strtolower((string) $row['email']),
                ];
            }
        }

        return $entries;
    }

    /** {@inheritdoc} */
    public function syncSharedEmails(string $moduleName, int $recordId, array $entries): void
    {
        $table = $this->resolveTable($moduleName);
        if ($table === null || $recordId <= 0 || trim($moduleName) === '') {
            return;
        }

        $normalized = SharedEmailsTransformer::parseEntries($entries);
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $this->deleteForRecordOnTable($table, $moduleName, $recordId);
            if ($normalized !== []) {
                $this->insertSharedEmails($table, $moduleName, $recordId, $normalized);
            }
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function hasSharedEmail(string $moduleName, int $recordId, string $email): bool
    {
        $cleanEmail = strtolower(trim($email));
        $table = $this->resolveTable($moduleName);
        if ($table === null || $recordId <= 0 || $cleanEmail === '') {
            return false;
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(sprintf(
            'SELECT 1 FROM %s WHERE `email` = :email AND `module_name` = :mod AND `record_id` = :rid LIMIT 1',
            $safeTable
        ));
        $stmt->execute([
            ':email' => $cleanEmail,
            ':mod'   => $moduleName,
            ':rid'   => $recordId,
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /** {@inheritdoc} */
    public function deleteForRecord(string $moduleName, int $recordId): void
    {
        $table = $this->resolveTable($moduleName);
        if ($table === null || $recordId <= 0) {
            return;
        }

        $this->deleteForRecordOnTable($table, $moduleName, $recordId);
    }

    /**
     * Resolves the physical `{prefix}core_record_shared_emails` table strictly within the active tier prefix.
     */
    public function resolveTable(?string $moduleName = null, ?string $explicitPrefix = null): ?string
    {
        $fallbackPrefix = $this->tablePrefix !== ''
            ? $this->tablePrefix
            : (new TierPrefixResolver())->resolvePrefix($moduleName);
        $prefix = $explicitPrefix ?? $fallbackPrefix;
        if (preg_match(self::TIER_PREFIX_PATTERN, $prefix) !== 1) {
            return null;
        }

        $table = $prefix . 'core_record_shared_emails';

        return $this->isTablePresent($table) ? $table : null;
    }

    /**
     * @param list<array{first_name: string, last_name: string, email: string}> $entries
     */
    private function insertSharedEmails(string $table, string $moduleName, int $recordId, array $entries): void
    {
        $safeTable = SqlIdentifierValidator::quote($table);
        $ins = $this->pdo->prepare(sprintf(
            'INSERT INTO %s (`module_name`, `record_id`, `email`, `first_name`, `last_name`) '
            . 'VALUES (:mod, :rid, :email, :fname, :lname)',
            $safeTable
        ));
        foreach ($entries as $entry) {
            $ins->execute([
                ':mod'   => $moduleName,
                ':rid'   => $recordId,
                ':email' => $entry['email'],
                ':fname' => $entry['first_name'],
                ':lname' => $entry['last_name'],
            ]);
        }
    }

    private function deleteForRecordOnTable(string $table, string $moduleName, int $recordId): void
    {
        $safeTable = SqlIdentifierValidator::quote($table);
        $del = $this->pdo->prepare(sprintf(
            'DELETE FROM %s WHERE `module_name` = :mod AND `record_id` = :rid',
            $safeTable
        ));
        $del->execute([':mod' => $moduleName, ':rid' => $recordId]);
    }

    private function isTablePresent(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        $pdoKey = spl_object_id($this->pdo);
        if (!isset(self::$tableExistsCache[$pdoKey][$tableName])) {
            if (count(self::$tableExistsCache) >= 16 && !isset(self::$tableExistsCache[$pdoKey])) {
                array_shift(self::$tableExistsCache);
            }
            self::$tableExistsCache[$pdoKey][$tableName] = $this->probeTable($tableName);
            RuntimeMemoryRegistry::register(self::class);
        }

        return self::$tableExistsCache[$pdoKey][$tableName];
    }

    private function probeTable(string $tableName): bool
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === '') {
            return false;
        }
        $sql = $driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :tbl LIMIT 1"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
                . 'AND TABLE_NAME = :tbl LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);

            return $stmt instanceof PDOStatement
                && $stmt->execute([':tbl' => $tableName])
                && $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return false;
        }
    }
}
