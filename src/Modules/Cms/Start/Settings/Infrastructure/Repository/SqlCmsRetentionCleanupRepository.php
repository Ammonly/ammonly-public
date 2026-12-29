<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Settings\Domain\Repository\CmsRetentionCleanupRepositoryInterface;
use PDO;
use PDOException;

/**
 * Bounded-batch PDO repository for GDPR and operational retention cleanup across CMS tier tables.
 */
final readonly class SqlCmsRetentionCleanupRepository implements CmsRetentionCleanupRepositoryInterface
{
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function pruneExpiredSessions(
        int $sessionCutoff,
        int $guestCutoff,
        int $batchSize = 1000,
        int $maxBatches = 50,
    ): int {
        $sessionsTable = $this->tablePrefix . 'mod_user_sessions';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $sessionsTable)) {
            return 0;
        }
        $hasEndedAt = SqlTableSchemaHelper::hasColumn($this->pdo, $sessionsTable, 'ended_at');
        $whereClause = $hasEndedAt
            ? 'WHERE (`ended_at` IS NULL AND `last_activity` < :session_cutoff) '
                . "OR (`user_type` = 'guest' AND `last_activity` < :guest_cutoff)"
            : "WHERE `last_activity` < :session_cutoff OR (`user_type` = 'guest' AND `last_activity` < :guest_cutoff)";

        return $this->pruneByCutoff(
            'mod_user_sessions',
            $whereClause,
            [
                ':session_cutoff' => $sessionCutoff,
                ':guest_cutoff'   => $guestCutoff,
            ],
            $batchSize,
            $maxBatches
        );
    }

    /**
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
            error_log('[SqlCmsRetentionCleanupRepository] prune failed for ' . $quotedTable . ': ' . $e->getMessage());
        }

        return $totalDeleted;
    }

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
            error_log('[SqlCmsRetentionCleanupRepository] recovery token cleanup skipped: ' . $e->getMessage());
            return 0;
        }
    }

    public function pruneUnverifiedGuestsAtomically(
        string $cutoffDatetime,
        int $batchSize = 1000,
        int $maxBatches = 50,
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
            error_log(
                '[SqlCmsRetentionCleanupRepository] Fail-closed atomic guest cleanup aborted: ' . $e->getMessage()
            );
        }

        return $totalDeleted;
    }
}
