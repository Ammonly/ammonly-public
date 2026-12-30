<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Identity;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Portal\Account\Domain\Repository\CmsCustomerEmailVerificationRepositoryInterface;
use App\Core\Tier\Application\Service\ActiveTierContext;
use DateTimeImmutable;
use PDO;

/**
 * Centralized multi-tier e-mail ownership verification inspector & pending token store
 * (`{prefix}mod_user_email_verifications` + `{prefix}mod_users_records.email_verified_at`).
 *
 * Fails closed (`false` / `0`) whenever verification metadata is unavailable on any tier (`t1_..tN_`).
 */
final readonly class ActorEmailVerificationInspector implements CmsCustomerEmailVerificationRepositoryInterface
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s.u';
    private const string SELECT_ONE_FROM = 'SELECT 1 FROM `';
    private const string WHERE_USER_ID_LIMIT_ONE = '` WHERE `user_id` = :uid LIMIT 1';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
    }

    public static function tableName(?string $tablePrefix = null): string
    {
        return ($tablePrefix ?? ActiveTierContext::prefix()) . 'mod_user_email_verifications';
    }

    public static function usersTableName(?string $tablePrefix = null): string
    {
        return ($tablePrefix ?? ActiveTierContext::prefix()) . 'mod_users_records';
    }

    public static function projectVerifiedColumn(PDO $pdo, ?string $tablePrefix = null): string
    {
        $prefix = $tablePrefix ?? ActiveTierContext::prefix();
        $usersTable = self::usersTableName($prefix);
        $verTable = self::tableName($prefix);
        $hasVerCol = isset(SqlTableSchemaHelper::getTableColumns($pdo, $usersTable)['email_verified_at']);
        $hasVerTable = SqlTableSchemaHelper::getTableColumns($pdo, $verTable) !== [];
        if (!$hasVerCol && !$hasVerTable) {
            return '0 AS `email_verified`';
        }
        $parts = [];
        if ($hasVerCol) {
            $parts[] = "`{$usersTable}`.`email_verified_at` IS NOT NULL";
        }
        if ($hasVerTable) {
            $parts[] = "NOT EXISTS (SELECT 1 FROM `{$verTable}` `ev` WHERE `ev`.`user_id` = `{$usersTable}`.`id`)";
        }

        return '(' . implode(' AND ', $parts) . ') AS `email_verified`';
    }

    public static function buildVerifiedUserSqlPredicate(
        PDO $pdo,
        string $userAlias = 'u',
        ?string $tablePrefix = null,
    ): string {
        $prefix = $tablePrefix ?? ActiveTierContext::prefix();
        $usersTable = self::usersTableName($prefix);
        $verTable = self::tableName($prefix);
        $hasVerCol = isset(SqlTableSchemaHelper::getTableColumns($pdo, $usersTable)['email_verified_at']);
        $hasVerTable = SqlTableSchemaHelper::getTableColumns($pdo, $verTable) !== [];
        if (!$hasVerCol && !$hasVerTable) {
            return ' AND 1 = 0';
        }
        $sql = $hasVerCol ? " AND {$userAlias}.`email_verified_at` IS NOT NULL" : '';
        if ($hasVerTable) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM `{$verTable}` `ev` WHERE `ev`.`user_id` = {$userAlias}.`id`)";
        }

        return $sql;
    }

    public static function isEmailVerified(PDO $pdo, int $userId, ?string $tablePrefix = null): bool
    {
        $prefix = $tablePrefix ?? ActiveTierContext::prefix();
        $usersTable = self::usersTableName($prefix);
        $verTable = self::tableName($prefix);
        $hasVerCol = isset(SqlTableSchemaHelper::getTableColumns($pdo, $usersTable)['email_verified_at']);
        $hasVerTable = SqlTableSchemaHelper::getTableColumns($pdo, $verTable) !== [];
        if ($userId <= 0 || (!$hasVerCol && !$hasVerTable)) {
            return false;
        }
        $verified = true;
        if ($hasVerCol) {
            $uStmt = $pdo->prepare(
                self::SELECT_ONE_FROM . "{$usersTable}` WHERE `id` = :uid AND `email_verified_at` IS NOT NULL LIMIT 1"
            );
            $uStmt->execute([':uid' => $userId]);
            $verified = $uStmt->fetchColumn() !== false;
        }
        if ($verified && $hasVerTable) {
            $stmt = $pdo->prepare(self::SELECT_ONE_FROM . $verTable . self::WHERE_USER_ID_LIMIT_ONE);
            $stmt->execute([':uid' => $userId]);
            $verified = $stmt->fetchColumn() === false;
        }

        return $verified;
    }

    public function isPending(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $table = $this->table();
        $hasPendingRow = false;
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== []) {
            $stmt = $this->pdo->prepare(self::SELECT_ONE_FROM . $table . self::WHERE_USER_ID_LIMIT_ONE);
            $stmt->execute([':uid' => $userId]);
            $hasPendingRow = $stmt->fetchColumn() !== false;
        }
        $usersTable = self::usersTableName($this->tablePrefix);
        $hasVerCol = isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable)['email_verified_at']);
        if ($hasPendingRow || !$hasVerCol) {
            return true;
        }
        $uStmt = $this->pdo->prepare(
            self::SELECT_ONE_FROM . "{$usersTable}` WHERE `id` = :uid AND `email_verified_at` IS NULL LIMIT 1"
        );
        $uStmt->execute([':uid' => $userId]);

        return $uStmt->fetchColumn() !== false;
    }

    public function markPending(int $userId, string $email): void
    {
        $usersTable = self::usersTableName($this->tablePrefix);
        if (isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable)['email_verified_at'])) {
            $this->pdo->prepare("UPDATE `{$usersTable}` SET `email_verified_at` = NULL WHERE `id` = :uid")
                ->execute([':uid' => $userId]);
        }
        $table = $this->table();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return;
        }
        $chk = $this->pdo->prepare(self::SELECT_ONE_FROM . $table . self::WHERE_USER_ID_LIMIT_ONE);
        $chk->execute([':uid' => $userId]);
        if ($chk->fetchColumn() === false) {
            $this->pdo->prepare("INSERT INTO `{$table}` (`user_id`, `email`) VALUES (:uid, :email)")
                ->execute([':uid' => $userId, ':email' => strtolower(trim($email))]);
        }
    }

    public function storeToken(
        int $userId,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $sentAt,
    ): void {
        $this->pdo->prepare(
            'UPDATE `' . $this->table() . '` SET `token_hash` = :hash, `expires_at` = :expires, `sent_at` = :sent '
            . 'WHERE `user_id` = :uid'
        )->execute([
            ':hash'    => $tokenHash,
            ':expires' => $expiresAt->format(self::DATE_FORMAT),
            ':sent'    => $sentAt->format(self::DATE_FORMAT),
            ':uid'     => $userId,
        ]);
    }

    public static function isCustomerEmailVerified(PDO $pdo, int $userId, ?string $tablePrefix = null): bool
    {
        return self::isEmailVerified($pdo, $userId, $tablePrefix);
    }

    public function findCustomerIdByTokenHash(string $tokenHash, DateTimeImmutable $now): ?int
    {
        return $this->findUserIdByTokenHash($tokenHash, $now);
    }

    public function findUserIdByTokenHash(string $tokenHash, DateTimeImmutable $now): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT `user_id` FROM `' . $this->table() . '` '
            . 'WHERE `token_hash` = :hash AND `expires_at` >= :now LIMIT 1'
        );
        $stmt->execute([':hash' => $tokenHash, ':now' => $now->format(self::DATE_FORMAT)]);
        $userId = $stmt->fetchColumn();

        return $userId === false ? null : (int) $userId;
    }

    public function findLastSentAt(int $userId): ?DateTimeImmutable
    {
        $stmt = $this->pdo->prepare('SELECT `sent_at` FROM `' . $this->table() . self::WHERE_USER_ID_LIMIT_ONE);
        $stmt->execute([':uid' => $userId]);
        $sentAt = $stmt->fetchColumn();

        return is_string($sentAt) && $sentAt !== '' ? new DateTimeImmutable($sentAt) : null;
    }

    public function clear(int $userId): bool
    {
        $changed = false;
        $table = $this->table();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== []) {
            $stmt = $this->pdo->prepare("DELETE FROM `{$table}` WHERE `user_id` = :uid");
            $stmt->execute([':uid' => $userId]);
            $changed = $stmt->rowCount() > 0;
        }
        $usersTable = self::usersTableName($this->tablePrefix);
        if (isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable)['email_verified_at'])) {
            $upd = $this->pdo->prepare(
                "UPDATE `{$usersTable}` SET `email_verified_at` = :now "
                . 'WHERE `id` = :uid AND `email_verified_at` IS NULL'
            );
            $upd->execute([':now' => (new DateTimeImmutable())->format(self::DATE_FORMAT), ':uid' => $userId]);
            $changed = $changed || $upd->rowCount() > 0;
        }

        return $changed;
    }

    private function table(): string
    {
        return self::tableName($this->tablePrefix);
    }
}
