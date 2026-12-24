<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL Repository for `{prefix}core_ephemeral_share_grants` on `Persistent` Tiers.
 *
 * Encapsulates grant creation, revocation, `SELECT ... FOR UPDATE` verification locks,
 * Argon2id brute-force attempt counters, target record reads, and public inquiry message reads.
 *
 * @package App\Core\Sync\Vault\Infrastructure\Repository
 */
final readonly class SqlPersistentShareGrantRepository
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private const string GRANT_SELECT_COLS =
        '`id`, `grant_uuid`, `grant_selector`, `token_verifier_hash`, `requires_password`, '
        . '`password_argon2_hash`, `failed_password_attempts`, `locked_until`, `grant_kind`, '
        . '`target_tier`, `target_module`, `target_record_id`, `resource_payload_json`, `allowed_actions_json`, '
        . '`max_uses`, `used_count`, `lease_ttl_seconds`, `expires_at`, `revoked_at`, `special_access`';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function grantsTableExists(AppTier $persistentTier): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $persistentTier->coreTable('ephemeral_share_grants'));
    }

    /** @param array<string, mixed> $params */
    public function insertShareGrant(AppTier $persistentTier, array $params): void
    {
        $table = $persistentTier->coreTable('ephemeral_share_grants');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $quoted = SqlIdentifierValidator::quote($table);
        $hasPayloadCol = isset($cols['resource_payload_json']);
        $payloadColSql = $hasPayloadCol ? '`resource_payload_json`, ' : '';
        $payloadValSql = $hasPayloadCol ? ':rpj, ' : '';
        if (!$hasPayloadCol) {
            unset($params[':rpj']);
        }
        if (!isset($params[':cb']) || (int) $params[':cb'] <= 0) {
            $params[':cb'] = $this->resolveDefaultUserId($persistentTier);
        }

        $this->pdo->prepare(
            "INSERT INTO {$quoted} "
            . '(`grant_uuid`, `grant_selector`, `token_verifier_hash`, `requires_password`, `password_argon2_hash`, '
            . "`grant_kind`, `target_tier`, `target_module`, `target_record_id`, {$payloadColSql}"
            . '`allowed_actions_json`, `max_uses`, `used_count`, `lease_ttl_seconds`, `expires_at`, `created_by`, '
            . '`special_access`, `created_at`, `updated_at`) '
            . "VALUES (:gu, :gs, :vh, :rpw, :pwh, :gk, :tt, :tm, :trid, {$payloadValSql}:act, :mu, 0, :ttl, :exp, "
            . ':cb, 1, :cat, :uat)'
        )->execute($params);
    }

    public function revokeBySelector(AppTier $persistentTier, string $grantSelector): bool
    {
        $table = $persistentTier->coreTable('ephemeral_share_grants');
        if (trim($grantSelector) === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $table)) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $now = gmdate(self::TS_MICRO);
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `revoked_at` = :rev, `special_access` = 0, `updated_at` = :uat "
            . 'WHERE `grant_selector` = :gs'
        );
        $stmt->execute([':rev' => $now, ':uat' => $now, ':gs' => trim($grantSelector)]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $outcome = $callback();
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $outcome;
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    public function fetchGrantForUpdate(AppTier $persistentTier, string $grantSelector): ?array
    {
        $table = $persistentTier->coreTable('ephemeral_share_grants');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $selectCols = isset($cols['resource_payload_json'])
            ? self::GRANT_SELECT_COLS
            : str_replace('`resource_payload_json`, ', '', self::GRANT_SELECT_COLS);
        $quoted = SqlIdentifierValidator::quote($table);
        $lockSql = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            ? ' FOR UPDATE'
            : '';
        $stmt = $this->pdo->prepare(
            'SELECT ' . $selectCols . " FROM {$quoted} WHERE `grant_selector` = :gs LIMIT 1{$lockSql}"
        );
        $stmt->execute([':gs' => trim($grantSelector)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    public function resetFailedPasswordAttempts(AppTier $persistentTier, int $grantId): void
    {
        $quoted = SqlIdentifierValidator::quote($persistentTier->coreTable('ephemeral_share_grants'));
        $this->pdo->prepare(
            "UPDATE {$quoted} SET `failed_password_attempts` = 0, `locked_until` = NULL, "
            . '`updated_at` = :uat WHERE `id` = :id'
        )->execute([':uat' => gmdate(self::TS_MICRO), ':id' => $grantId]);
    }

    public function recordFailedPasswordAttempt(
        AppTier $persistentTier,
        int $grantId,
        int $attempts,
        ?string $lockUntil,
    ): void {
        $quoted = SqlIdentifierValidator::quote($persistentTier->coreTable('ephemeral_share_grants'));
        $this->pdo->prepare(
            "UPDATE {$quoted} SET `failed_password_attempts` = :att, `locked_until` = :lu, "
            . '`updated_at` = :uat WHERE `id` = :id'
        )->execute([':att' => $attempts, ':lu' => $lockUntil, ':uat' => gmdate(self::TS_MICRO), ':id' => $grantId]);
    }

    /** @return array<string, mixed>|null */
    public function fetchActiveTargetRecord(AppTier $persistentTier, string $targetMod, int $targetId): ?array
    {
        $targetTable = $persistentTier->moduleTable($targetMod);
        $targetCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $targetTable);
        if ($targetMod === '' || $targetId <= 0 || $targetCols === []) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($targetTable);
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($targetCols)));
        $stmt = $this->pdo->prepare(
            "SELECT {$colList} FROM {$quoted} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $targetId]);
        $targetRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($targetRow) ? $targetRow : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchPublicInquiryMessages(AppTier $persistentTier, int $inquiryId): array
    {
        $msgTable = $persistentTier->moduleTable('inquiry_messages');
        $cols = $inquiryId > 0 ? SqlTableSchemaHelper::getTableColumns($this->pdo, $msgTable) : [];
        if (!isset($cols['inquiry_id'], $cols['message'])) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($msgTable);
        $internalFilter = isset($cols['is_internal']) ? ' AND COALESCE(`is_internal`, 0) = 0' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `sender_type`, `sender_name`, `message`, `created_at` FROM {$quoted} "
            . "WHERE `inquiry_id` = :iid{$internalFilter} ORDER BY `id` ASC LIMIT 200"
        );
        $stmt->execute([':iid' => $inquiryId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function resolveDefaultUserId(AppTier $tier): int
    {
        $usersTable = $tier->moduleTable('users');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $usersTable)) {
            return 1;
        }
        $quoted = SqlIdentifierValidator::quote($usersTable);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quoted} ORDER BY `id` ASC LIMIT 1");
        $stmt->execute();
        $id = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $id > 0 ? $id : 1;
    }
}
