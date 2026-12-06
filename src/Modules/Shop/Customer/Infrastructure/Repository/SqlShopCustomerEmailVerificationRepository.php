<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerEmailVerificationRepositoryInterface;
use DateTimeImmutable;
use PDO;

/**
 * SQL persistence of pending storefront e-mail ownership confirmations (`s_mod_user_email_verifications`).
 *
 * @package App\Modules\Shop\Customer\Infrastructure\Repository
 */
final readonly class SqlShopCustomerEmailVerificationRepository implements
    ShopCustomerEmailVerificationRepositoryInterface
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s.u';
    private const string WHERE_USER_ID_LIMIT_ONE = '` WHERE `user_id` = :uid LIMIT 1';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    public static function tableName(?string $tablePrefix = null): string
    {
        return ($tablePrefix ?? AppTier::shop()->prefix()) . 'mod_user_email_verifications';
    }

    /**
     * SQL projection of the `email_verified` flag for a query selecting from the tier users table.
     */
    public static function projectVerifiedColumn(PDO $pdo, ?string $tablePrefix = null): string
    {
        $prefix = $tablePrefix ?? AppTier::shop()->prefix();
        $table = self::tableName($prefix);
        if (SqlTableSchemaHelper::getTableColumns($pdo, $table) === []) {
            return '1 AS `email_verified`';
        }

        return 'NOT EXISTS (SELECT 1 FROM `' . $table . '` `ev` '
            . "WHERE `ev`.`user_id` = `{$prefix}mod_users_records`.`id`) AS `email_verified`";
    }

    /**
     * SQL `AND NOT EXISTS (...)` predicate ensuring a storefront user row has verified e-mail ownership.
     */
    public static function buildVerifiedUserSqlPredicate(
        PDO $pdo,
        string $userAlias = 'u',
        ?string $tablePrefix = null
    ): string {
        $table = self::tableName($tablePrefix);
        if (SqlTableSchemaHelper::getTableColumns($pdo, $table) === []) {
            return '';
        }

        return ' AND NOT EXISTS (SELECT 1 FROM `' . $table . '` `ev` '
            . 'WHERE `ev`.`user_id` = ' . $userAlias . '.`id`)';
    }

    /**
     * Checks whether the given customer ID has confirmed e-mail ownership (fail-close for invalid IDs).
     */
    public static function isCustomerEmailVerified(PDO $pdo, int $customerId, ?string $tablePrefix = null): bool
    {
        $table = self::tableName($tablePrefix);
        if ($customerId <= 0 || SqlTableSchemaHelper::getTableColumns($pdo, $table) === []) {
            return $customerId > 0;
        }
        $stmt = $pdo->prepare('SELECT 1 FROM `' . $table . self::WHERE_USER_ID_LIMIT_ONE);
        $stmt->execute([':uid' => $customerId]);

        return $stmt->fetchColumn() === false;
    }

    public function isPending(int $customerId): bool
    {
        $table = $this->table();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT 1 FROM `' . $table . self::WHERE_USER_ID_LIMIT_ONE);
        $stmt->execute([':uid' => $customerId]);

        return $stmt->fetchColumn() !== false;
    }

    public function markPending(int $customerId, string $email): void
    {
        $table = $this->table();
        if ($this->isPending($customerId) || SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return;
        }
        $this->pdo->prepare('INSERT INTO `' . $table . '` (`user_id`, `email`) VALUES (:uid, :email)')
            ->execute([':uid' => $customerId, ':email' => strtolower(trim($email))]);
    }

    public function storeToken(
        int $customerId,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $sentAt
    ): void {
        $this->pdo->prepare(
            'UPDATE `' . $this->table() . '` SET `token_hash` = :hash, `expires_at` = :expires, `sent_at` = :sent '
            . 'WHERE `user_id` = :uid'
        )->execute([
            ':hash'    => $tokenHash,
            ':expires' => $expiresAt->format(self::DATE_FORMAT),
            ':sent'    => $sentAt->format(self::DATE_FORMAT),
            ':uid'     => $customerId,
        ]);
    }

    public function findCustomerIdByTokenHash(string $tokenHash, DateTimeImmutable $now): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT `user_id` FROM `' . $this->table() . '` '
            . 'WHERE `token_hash` = :hash AND `expires_at` >= :now LIMIT 1'
        );
        $stmt->execute([':hash' => $tokenHash, ':now' => $now->format(self::DATE_FORMAT)]);
        $customerId = $stmt->fetchColumn();

        return $customerId === false ? null : (int) $customerId;
    }

    public function findLastSentAt(int $customerId): ?DateTimeImmutable
    {
        $stmt = $this->pdo->prepare('SELECT `sent_at` FROM `' . $this->table() . self::WHERE_USER_ID_LIMIT_ONE);
        $stmt->execute([':uid' => $customerId]);
        $sentAt = $stmt->fetchColumn();

        return is_string($sentAt) && $sentAt !== '' ? new DateTimeImmutable($sentAt) : null;
    }

    public function clear(int $customerId): bool
    {
        if (!$this->isPending($customerId)) {
            return false;
        }
        $stmt = $this->pdo->prepare('DELETE FROM `' . $this->table() . '` WHERE `user_id` = :uid');
        $stmt->execute([':uid' => $customerId]);

        return $stmt->rowCount() > 0;
    }

    private function table(): string
    {
        return self::tableName($this->tablePrefix);
    }
}
