<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Privacy\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Read/update privacy observability repository scoped strictly to Tier 4 (`s_*`) records.
 *
 * @package App\Modules\Shop\Privacy\Infrastructure\Repository
 */
final readonly class SqlShopPrivacyRepository
{
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    /**
     * Fetches bounded recent authentication log entries belonging strictly to the authenticated customer (BOLA-safe).
     *
     * @return list<array{status: int, failure_reason: int, ip_address: string, created_at: string}>
     */
    public function fetchRecentCustomerAuthLogs(int $customerId, int $limit = 8): array
    {
        if ($customerId <= 0) {
            return [];
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_user_auth_records');
        $boundedLimit = max(1, min(20, $limit));

        try {
            $sql = "SELECT `status`, `failure_reason`, `ip_address`, `created_at`
                    FROM {$table}
                    WHERE `user_id` = :uid AND `actor_tier_id` = :tier AND `user_type` = :utype
                    ORDER BY `id` DESC
                    LIMIT :lim";
            $tierId = (AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::shop())->tierId();
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':uid', $customerId, PDO::PARAM_INT);
            $stmt->bindValue(':tier', $tierId, PDO::PARAM_INT);
            $stmt->bindValue(':utype', 'customer');
            $stmt->bindValue(':lim', $boundedLimit, PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return array_map(static fn(array $r): array => [
                'status'         => (int) ($r['status'] ?? 0),
                'failure_reason' => (int) ($r['failure_reason'] ?? 0),
                'ip_address'     => (string) ($r['ip_address'] ?? ''),
                'created_at'     => (string) ($r['created_at'] ?? ''),
            ], $rows);
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] fetchRecentCustomerAuthLogs error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetches safe read-only session metadata (never serialized payload) for Guest or Customer display.
     *
     * @return array{ip_address: string, last_activity: int, created_at: string}|null
     */
    public function fetchSessionMetadata(string $sessionId, ?int $customerId = null): ?array
    {
        $cleanSid = trim($sessionId);
        if ($cleanSid === '') {
            return null;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_user_sessions');

        try {
            if ($customerId !== null && $customerId > 0) {
                $sql = "SELECT `ip_address`, `last_activity`, `created_at`
                        FROM {$table}
                        WHERE `session` = :sid AND `user_id` = :uid AND `user_type` = 'customer'
                        LIMIT 1";
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':sid' => $cleanSid, ':uid' => $customerId]);
            } else {
                $sql = "SELECT `ip_address`, `last_activity`, `created_at`
                        FROM {$table}
                        WHERE `session` = :sid AND `user_id` IS NULL AND `user_type` = 'guest'
                        LIMIT 1";
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':sid' => $cleanSid]);
            }

            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? [
                'ip_address'    => (string) ($row['ip_address'] ?? ''),
                'last_activity' => (int) ($row['last_activity'] ?? 0),
                'created_at'    => (string) ($row['created_at'] ?? ''),
            ] : null;
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] fetchSessionMetadata error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Syncs authenticated customer's preferred storefront locale into `s_mod_users_records`.
     */
    public function updateCustomerLocale(int $customerId, string $locale): void
    {
        if ($customerId <= 0) {
            return;
        }

        $dbLocale = match (strtolower(substr(trim($locale), 0, 2))) {
            'pl'    => 'pl-PL',
            default => 'en-US',
        };
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');

        try {
            $stmt = $this->pdo->prepare("UPDATE {$table} SET `locale` = :locale WHERE `id` = :id");
            $stmt->execute([':locale' => $dbLocale, ':id' => $customerId]);
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] updateCustomerLocale error: ' . $e->getMessage());
        }
    }

    /**
     * Fetches bounded customer product inquiry threads belonging strictly to the authenticated customer (BOLA-safe).
     *
     * @return list<array{
     *     id: int, inquiry_number: string, product_id: ?int, subject: string,
     *     status: string, last_message_at: string, created_at: string
     * }>
     */
    public function fetchCustomerProductInquiries(int $customerId, int $limit = 10): array
    {
        if ($customerId <= 0) {
            return [];
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_product_chats_records');
        $boundedLimit = max(1, min(25, $limit));

        try {
            $sql = "SELECT `id`, `inquiry_number`, `product_id`, `subject`, `status`,
                           `last_message_at`, `created_at`
                    FROM {$table}
                    WHERE `customer_id` = :cid AND `special_access` = 1
                    ORDER BY `last_message_at` DESC, `id` DESC
                    LIMIT :lim";
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':cid', $customerId, PDO::PARAM_INT);
            $stmt->bindValue(':lim', $boundedLimit, PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return array_map(static fn(array $r): array => [
                'id'              => (int) ($r['id'] ?? 0),
                'inquiry_number'  => (string) ($r['inquiry_number'] ?? ''),
                'product_id'      => isset($r['product_id']) ? (int) $r['product_id'] : null,
                'subject'         => (string) ($r['subject'] ?? ''),
                'status'          => (string) ($r['status'] ?? 'open'),
                'last_message_at' => (string) ($r['last_message_at'] ?? ''),
                'created_at'      => (string) ($r['created_at'] ?? ''),
            ], $rows);
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] fetchCustomerProductInquiries error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Deletes expired retention rows from the given Tier 4 table in bounded batches.
     *
     * @param array<string, int|string> $params
     */
    public function pruneByCutoff(
        string $tableSuffix,
        string $whereClause,
        array $params,
        int $batchSize = 1000,
        int $maxBatches = 50,
    ): int {
        $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . $tableSuffix);
        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $sql = $isSqlite
            ? "DELETE FROM {$quotedTable} {$whereClause}"
            : "DELETE FROM {$quotedTable} {$whereClause} LIMIT " . max(1, $batchSize);

        $totalDeleted = 0;
        $batch = 0;

        try {
            $stmt = $this->pdo->prepare($sql);
            do {
                $stmt->execute($params);
                $deleted = $stmt->rowCount();
                $stmt->closeCursor();
                $totalDeleted += $deleted;
                $batch++;
            } while (!$isSqlite && $deleted === $batchSize && $batch < $maxBatches);
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] prune failed for ' . $quotedTable . ': ' . $e->getMessage());
        }

        return $totalDeleted;
    }

    /**
     * Clears expired abandoned-cart recovery tokens.
     */
    public function clearExpiredCartRecoveryTokens(int $nowTimestamp): int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_cart_records');
        $nowStr = gmdate(self::SQL_DATETIME_FORMAT, $nowTimestamp);
        $tokenCutoff = gmdate(self::SQL_DATETIME_FORMAT, $nowTimestamp - (7 * 86400));

        try {
            $sql = "UPDATE {$table}
                    SET `recovery_token` = NULL
                    WHERE `recovery_token` IS NOT NULL
                      AND (`expires_at` < :now_ts OR (`recovery_sent_at` IS NOT NULL AND `recovery_sent_at` < :cut))";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':now_ts' => $nowStr, ':cut' => $tokenCutoff]);

            return $stmt->rowCount();
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] recovery token cleanup skipped: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Fetches candidate unverified guest account IDs eligible for retention cleanup.
     *
     * @return list<int>
     */
    public function fetchUnverifiedGuestCandidateIds(string $cutoffDatetime, int $batchSize = 1000): array
    {
        $usersTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');
        $limit = max(1, $batchSize);

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`
                 FROM {$usersTable}
                 WHERE `status` = 'unverified_guest' AND `last_login_at` IS NULL AND `created_at` < :cutoff
                 LIMIT {$limit}"
            );
            $stmt->execute([':cutoff' => $cutoffDatetime]);
            /** @var list<int|string> $rawIds */
            $rawIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_filter(array_map('intval', $rawIds), static fn(int $id): bool => $id > 0));
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] guest account scan skipped: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetches distinct user IDs still referenced by the given table/column filter.
     *
     * @param list<int> $userIds
     * @return list<int>
     */
    public function fetchExistingUserRefs(
        string $tableSuffix,
        string $columnName,
        array $userIds,
        string $extraFilterSql = '',
    ): array {
        if ($userIds === []) {
            return [];
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . $tableSuffix);
        $col = SqlIdentifierValidator::quote($columnName);
        $placeholders = implode(', ', array_fill(0, count($userIds), '?'));

        try {
            $stmt = $this->pdo->prepare(
                "SELECT DISTINCT {$col} FROM {$table} WHERE {$col} IN ({$placeholders}){$extraFilterSql}"
            );
            $stmt->execute($userIds);

            return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] ref check failed for ' . $table . ': ' . $e->getMessage());
            throw new \UnexpectedValueException(
                'Aborting guest retention cleanup: failed to verify references in ' . $table . '.',
                0,
                $e
            );
        }
    }

    /**
     * Atomically prunes unverified guest shell accounts without orders or open product chats.
     *
     * Fails closed (deletes 0 rows) on any database/schema error to prevent data loss.
     */
    public function pruneUnverifiedGuestsAtomically(
        string $cutoffDatetime, int $batchSize = 1000, int $maxBatches = 50
    ): int {
        $uTbl = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');
        $oTbl = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_orders_records');
        $cTbl = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_product_chats_records');
        $limit = max(1, $batchSize);
        $totalDeleted = 0;
        try {
            $stmt = $this->pdo->prepare(
                "DELETE FROM {$uTbl} WHERE `id` IN (SELECT `id` FROM ("
                . "SELECT u.`id` FROM {$uTbl} u WHERE u.`status` = 'unverified_guest' "
                . 'AND u.`last_login_at` IS NULL AND u.`created_at` < :cutoff '
                . "AND NOT EXISTS (SELECT 1 FROM {$oTbl} o WHERE o.`user_id` = u.`id`) "
                . "AND NOT EXISTS (SELECT 1 FROM {$cTbl} c WHERE c.`customer_id` = u.`id` AND c.`status` = 'open') "
                . "ORDER BY u.`id` ASC LIMIT {$limit}) AS candidate_ids)"
            );
            for ($batch = 0; $batch < max(1, $maxBatches); $batch++) {
                $stmt->execute([':cutoff' => $cutoffDatetime]);
                $deleted = $stmt->rowCount();
                $totalDeleted += $deleted;
                if ($deleted < $limit) {
                    break;
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] Fail-closed atomic guest cleanup aborted: ' . $e->getMessage());
        }

        return $totalDeleted;
    }

    /**
     * Deletes unverified guest shell accounts matching the given IDs.
     *
     * @param list<int> $userIds
     */
    public function deleteUnverifiedGuestsByIds(array $userIds): int
    {
        if ($userIds === []) {
            return 0;
        }

        $quotedUsersTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');
        $placeholders = implode(', ', array_fill(0, count($userIds), '?'));

        try {
            $stmt = $this->pdo->prepare(
                "DELETE FROM {$quotedUsersTable} WHERE `id` IN ({$placeholders}) AND `status` = 'unverified_guest'"
            );
            $stmt->execute($userIds);

            return $stmt->rowCount();
        } catch (PDOException $e) {
            error_log('[SqlShopPrivacyRepository] unverified guest delete failed: ' . $e->getMessage());
            return 0;
        }
    }
}
