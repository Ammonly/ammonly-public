<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Domain\Repository\ActionAuditChainRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Exception\SystemLoggingException;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use PDOException;

/**
 * SQL implementation of {@see ActionAuditChainRepositoryInterface}.
 *
 * Uses transactional `FOR UPDATE` + MariaDB advisory locks to prevent concurrent hash-chain forks
 * and fails loudly on DB read/write errors so audit entries are never silently discarded.
 *
 * @package App\Core\Audit\Infrastructure\Repository
 */
final readonly class SqlActionAuditChainRepository implements ActionAuditChainRepositoryInterface
{
    private const string ACTIONS_TABLE_SUFFIX = 'logs_audit_actions_records';
    private const int ADVISORY_LOCK_TIMEOUT_SECONDS = 5;

    public function __construct(private PDO $pdo)
    {
    }

    public function findLatestRecordHash(AppTier $tier): ?string
    {
        $table = SqlIdentifierValidator::assertIdentifier($tier->prefix() . self::ACTIONS_TABLE_SUFFIX);

        return $this->queryLatestRecordHash($table, false);
    }

    public function insertAuditRecord(AppTier $tier, array $entry): void
    {
        $table = SqlIdentifierValidator::assertIdentifier($tier->prefix() . self::ACTIONS_TABLE_SUFFIX);
        $this->executeInsert($table, $entry);
    }

    public function appendChainedRecord(AppTier $tier, callable $entryBuilder): string
    {
        $table = SqlIdentifierValidator::assertIdentifier($tier->prefix() . self::ACTIONS_TABLE_SUFFIX);
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $lockName = 'ammonly_audit_chain_' . $table;
        $lockAcquired = !$isSqlite && $this->acquireAdvisoryLock($lockName);
        $startedTx = !$this->pdo->inTransaction();

        try {
            if ($startedTx) {
                $this->pdo->beginTransaction();
            }

            $latestHash = $this->queryLatestRecordHash($table, !$isSqlite);
            $entry = $entryBuilder($latestHash);
            $this->executeInsert($table, $entry);

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return (string) ($entry[':rec_hash'] ?? '');
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[SqlActionAuditChainRepository] Atomic chain append failed: ' . $e->getMessage());

            throw $e;
        } finally {
            if ($lockAcquired) {
                $this->releaseAdvisoryLock($lockName);
            }
        }
    }

    public function fetchChainedRecords(AppTier $tier, int $limit): ?array
    {
        $quoted = SqlIdentifierValidator::quote($tier->prefix() . self::ACTIONS_TABLE_SUFFIX);
        $safeLimit = max(1, min(10000, $limit));

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `actor_id`, `actor_tier_id`, `api_plane`, `module_name`, `record_ids_json`, "
                . "`action_name`, `payload_json`, `prev_hash`, `record_hash`, `created_at` "
                . "FROM {$quoted} WHERE `record_hash` IS NOT NULL ORDER BY `id` ASC LIMIT {$safeLimit}"
            );
            $stmt->execute([]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (PDOException $e) {
            error_log('[SqlActionAuditChainRepository] Integrity query failed: ' . $e->getMessage());

            return null;
        }
    }

    private function queryLatestRecordHash(string $table, bool $forUpdate): ?string
    {
        $quoted = SqlIdentifierValidator::quote($table);
        $lockClause = $forUpdate ? ' FOR UPDATE' : '';

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `record_hash` FROM {$quoted} WHERE `record_hash` IS NOT NULL "
                . "ORDER BY `id` DESC LIMIT 1{$lockClause}"
            );
            $stmt->execute([]);
            $hash = $stmt->fetchColumn();
            $stmt->closeCursor();

            return is_string($hash) && strlen($hash) === 64 ? $hash : null;
        } catch (PDOException $e) {
            error_log('[SqlActionAuditChainRepository] Latest hash lookup failed: ' . $e->getMessage());

            throw $e;
        }
    }

    /** @param array<string, int|string|null> $entry */
    private function executeInsert(string $table, array $entry): void
    {
        $quoted = SqlIdentifierValidator::quote($table);

        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$quoted} "
                . '(`api_plane`, `module_name`, `action_name`, `record_ids_json`, `payload_json`, '
                . '`actor_id`, `actor_tier_id`, `ip_address`, `request_id`, '
                . '`prev_hash`, `record_hash`, `special_access`, `created_at`) '
                . 'VALUES (:plane, :mod, :act, :rids, :payload, '
                . ':uid, :tid, :ip, :req_id, :prev_hash, :rec_hash, 1, :created_at)'
            );
            $stmt->execute($entry);
        } catch (PDOException $e) {
            error_log('[SqlActionAuditChainRepository] Audit insert failed: ' . $e->getMessage());

            throw $e;
        }
    }

    private function acquireAdvisoryLock(string $lockName): bool
    {
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout)');
        $stmt->bindValue(':lock_name', $lockName, PDO::PARAM_STR);
        $stmt->bindValue(':timeout', self::ADVISORY_LOCK_TIMEOUT_SECONDS, PDO::PARAM_INT);
        $stmt->execute();
        $acquired = $stmt->fetchColumn();
        $stmt->closeCursor();

        if ((int) $acquired !== 1) {
            throw new SystemLoggingException(
                sprintf('Failed to acquire action audit hash-chain lock "%s".', $lockName)
            );
        }

        return true;
    }

    private function releaseAdvisoryLock(string $lockName): void
    {
        try {
            $stmt = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $stmt->execute([':lock_name' => $lockName]);
            $stmt->closeCursor();
        } catch (PDOException $e) {
            error_log('[SqlActionAuditChainRepository] Advisory lock release notice: ' . $e->getMessage());
        }
    }
}
