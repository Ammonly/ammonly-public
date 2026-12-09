<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Session\Infrastructure\Handler\SessionLifecycleArchiver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Domain\Model\User;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;
use UnexpectedValueException;

/**
 * Tier-isolated SQL repository for password reset tokens and atomic credential resets.
 *
 * @package App\Modules\User\Infrastructure\Repository
 */
final readonly class SqlPasswordResetRepository
{
    private const string DATETIME_FORMAT_WITH_MICROS = 'Y-m-d H:i:s.u';

    private AppTier $tier;
    private string $tablePrefix;
    private string $quotedTableResets;
    private string $tableUsers;
    private string $quotedTableUsers;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Invalid password reset table prefix "%s".', $resolvedPrefix));
        }

        $this->tier = $tier;
        $this->tablePrefix = $tier->prefix();
        $this->quotedTableResets = SqlIdentifierValidator::quote(
            $this->tablePrefix . 'mod_user_password_resets_records'
        );
        $this->tableUsers = $tier->usersTable();
        $this->quotedTableUsers = SqlIdentifierValidator::quote($this->tableUsers);
    }

    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix);
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
    }

    /**
     * Persists a new hashed reset token record scoped strictly to the active tier.
     */
    public function insertResetToken(
        int $userId,
        string $tokenHash,
        DateTimeInterface $expiresAt,
        string $ipAddress,
        string $userAgent,
        string $userType = 'administrator',
        ?int $actorTierId = null
    ): void {
        $createdAt = new DateTimeImmutable();
        $resolvedTierId = $this->tier->tierId();
        if ($actorTierId !== null && $actorTierId !== $resolvedTierId) {
            throw new InvalidArgumentException(sprintf(
                'Password reset actor_tier_id %d does not match active tier %d.',
                $actorTierId,
                $resolvedTierId
            ));
        }

        $this->invalidateOpenTokensForUser($userId, $createdAt);
        $sql = "INSERT INTO {$this->quotedTableResets} "
            . '(`actor_tier_id`, `user_type`, `user_id`, `token_hash`, `expires_at`, `ip_address`, `user_agent`, '
            . '`special_access`, `created_at`, `updated_at`, `created_by`, `owner`) '
            . 'VALUES (:actor_tier_id, :user_type, :user_id, :token_hash, :expires_at, :ip_address, :user_agent, '
            . '1, :created_at, :updated_at, :created_by, :owner)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':actor_tier_id' => $resolvedTierId,
            ':user_type'     => $userType,
            ':user_id'       => $userId,
            ':token_hash'    => $tokenHash,
            ':expires_at'    => $expiresAt->format(self::DATETIME_FORMAT_WITH_MICROS),
            ':ip_address'    => $ipAddress,
            ':user_agent'    => $userAgent,
            ':created_at'    => $createdAt->format(self::DATETIME_FORMAT_WITH_MICROS),
            ':updated_at'    => $createdAt->format(self::DATETIME_FORMAT_WITH_MICROS),
            ':created_by'    => $userId,
            ':owner'         => $userId,
        ]);
    }

    /**
     * Counts password reset tokens created for `$userId` since `$since` on the active tier (`#219`).
     */
    public function countRecentRequestsForUser(int $userId, DateTimeInterface $since): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->quotedTableResets} "
            . 'WHERE `user_id` = :uid AND `actor_tier_id` = :tier_id AND `created_at` >= :since'
        );
        $stmt->execute([
            ':uid'     => $userId,
            ':tier_id' => $this->tier->tierId(),
            ':since'   => $since->format(self::DATETIME_FORMAT_WITH_MICROS),
        ]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Marks all open (unused) reset tokens for `$userId` on the active tier as consumed (`#219`).
     */
    public function invalidateOpenTokensForUser(int $userId, DateTimeInterface $invalidatedAt): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedTableResets} SET `used_at` = :ts "
            . 'WHERE `user_id` = :uid AND `actor_tier_id` = :tier_id AND `used_at` IS NULL'
        );
        $stmt->execute([
            ':ts'      => $invalidatedAt->format(self::DATETIME_FORMAT_WITH_MICROS),
            ':uid'     => $userId,
            ':tier_id' => $this->tier->tierId(),
        ]);
    }

    /**
     * Looks up an active tier-scoped token record joined with active user identity fields.
     *
     * @param string $tokenHash SHA-256 hash.
     * @return array<string, mixed>|null Record row or null.
     */
    public function findTokenRecord(string $tokenHash): ?array
    {
        $sql = 'SELECT `id`, `actor_tier_id`, `user_type`, `user_id`, `token_hash`, `expires_at`, `used_at` '
            . "FROM {$this->quotedTableResets} "
            . 'WHERE `token_hash` = :hash AND `actor_tier_id` = :tier_id AND `special_access` = 1 LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':hash'    => $tokenHash,
            ':tier_id' => $this->tier->tierId(),
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        $userId = (int) $row['user_id'];
        try {
            $userStmt = $this->pdo->prepare(
                "SELECT `username`, `email` FROM {$this->quotedTableUsers} "
                . 'WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
            );
            $userStmt->execute([':id' => $userId]);
            $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($userRow)) {
                $row['username'] = $userRow['username'];
                $row['email'] = $userRow['email'];
            }
        } catch (Exception $e) {
            error_log('Failed to fetch user for password reset token: ' . $e->getMessage());
        }

        return $row;
    }

    /**
     * Atomically consumes the tier-scoped reset token, updates password hash, and revokes tier sessions.
     */
    public function updateUserPasswordAndInvalidate(
        int $userId,
        string $newPassword,
        string $tokenHash,
        DateTimeInterface $consumedAt,
        string $userType = 'administrator'
    ): void {
        unset($userType);
        $argonSupported = defined('PASSWORD_ARGON2ID');
        $algo = $argonSupported ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $hashed = password_hash($newPassword, $algo);

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $updToken = $this->pdo->prepare(
                "UPDATE {$this->quotedTableResets} SET `used_at` = :consumed "
                . 'WHERE `token_hash` = :th AND `user_id` = :uid '
                . 'AND `actor_tier_id` = :tier_id AND `special_access` = 1 AND `used_at` IS NULL'
            );
            $updToken->execute([
                ':consumed' => $consumedAt->format(self::DATETIME_FORMAT_WITH_MICROS),
                ':th'       => $tokenHash,
                ':uid'      => $userId,
                ':tier_id'  => $this->tier->tierId(),
            ]);
            if ($updToken->rowCount() !== 1) {
                throw new UnexpectedValueException('Password reset token has already been consumed or is invalid.');
            }
            $this->invalidateOpenTokensForUser($userId, $consumedAt);

            $hasStatusCol = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, 'status');
            $hasEmailVerCol = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, 'email_verified_at');
            $statusClause = $hasStatusCol
                ? ", `status` = CASE WHEN `status` IN ('virtual', 'unverified_guest') THEN 'active' ELSE `status` END"
                : '';
            $emailVerClause = $hasEmailVerCol
                ? ', `email_verified_at` = COALESCE(`email_verified_at`, :verified_at)'
                : '';
            $updUser = $this->pdo->prepare(
                "UPDATE {$this->quotedTableUsers} SET `password_hash` = :hash{$statusClause}{$emailVerClause} "
                . "WHERE `id` = :id AND LOWER(`username`) != 'system' AND `special_access` = 1"
            );
            $userParams = [':hash' => $hashed, ':id' => $userId];
            if ($hasEmailVerCol) {
                $userParams[':verified_at'] = $consumedAt->format(self::DATETIME_FORMAT_WITH_MICROS);
            }
            $updUser->execute($userParams);
            if ($updUser->rowCount() !== 1) {
                throw new UnexpectedValueException('Target user account is unavailable for password reset.');
            }

            $verTable = $this->tier->prefix() . 'mod_user_email_verifications';
            if (SqlTableSchemaHelper::tableExists($this->pdo, $verTable)) {
                $quotedVer = SqlIdentifierValidator::quote($verTable);
                $this->pdo->prepare("DELETE FROM {$quotedVer} WHERE `user_id` = :uid")->execute([':uid' => $userId]);
            }
            $sessionTable = $this->tier->sessionsTable();
            if (SqlTableSchemaHelper::tableExists($this->pdo, $sessionTable)) {
                SessionLifecycleArchiver::archiveUserSessions($this->pdo, $sessionTable, $userId, 'password_changed');
            }

            SqlUserRepository::clearCache();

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

    /**
     * Resolves configured application display name for the given tier from core settings.
     */
    public function resolveTierAppName(AppTier $activeTier): string
    {
        try {
            $quotedTable = SqlIdentifierValidator::quote($activeTier->prefix() . 'core_settings_records');
            $stmt = $this->pdo->prepare(
                "SELECT `setting_value` FROM {$quotedTable} WHERE `setting_key` = 'app_name' LIMIT 1"
            );
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        } catch (Exception $e) {
            error_log('[SqlPasswordResetRepository] resolveTierAppName failed: ' . $e->getMessage());
        }

        return 'Ammonly';
    }

    /**
     * Loads a `virtual` / `unverified_guest` user eligible for token-verified account activation.
     */
    public function findVirtualUserForActivation(int $userId): ?User
    {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, 'status')) {
            return null;
        }
        $authCol = SqlUserColumnCapabilityInspector::projectAuthModeColumn($this->pdo, $this->tableUsers);
        $aiCol = SqlUserColumnCapabilityInspector::projectAiAgentColumn($this->pdo, $this->tableUsers);
        $localeCol = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, 'locale')
            ? '`locale`'
            : "'en' AS `locale`";
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `username`, `email`, `password_hash`, {$localeCol}, `status`, `special_access`, "
            . "{$authCol}, {$aiCol} FROM {$this->quotedTableUsers} "
            . "WHERE `id` = :id AND `status` IN ('virtual', 'unverified_guest') AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $userId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (new UserEntityHydrator())->mapRowToUser($row) : null;
    }

    /**
     * Checks whether the given table exists in the active database.
     */
    public function tableExists(string $tableName): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $tableName);
    }
}
