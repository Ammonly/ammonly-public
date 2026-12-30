<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCredentialRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserMfaDeviceRepositoryInterface;

/**
 * Tier-isolated SQL repository for user TOTP MFA devices with transactional locking and WebAuthn-aware sync.
 *
 * @package App\Modules\Workspace\Start\Users\Infrastructure\Repository
 */
final readonly class SqlUserMfaDeviceRepository implements UserMfaDeviceRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s.u';

    private string $tablePrefix;
    private string $tableTokens;
    private string $quotedTokens;
    private string $quotedUsers;
    private string $quotedWebAuthn;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?WebAuthnCredentialRepositoryInterface $webAuthnRepository = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Invalid MFA table prefix "%s".', $resolvedPrefix));
        }

        $this->tablePrefix = $tier->prefix();
        $this->tableTokens = $this->tablePrefix . 'mod_user_mfa_tokens';
        $this->quotedTokens = SqlIdentifierValidator::quote($this->tableTokens);
        $this->quotedUsers = SqlIdentifierValidator::quote($tier->usersTable());
        $this->quotedWebAuthn = SqlIdentifierValidator::quote(
            $this->tablePrefix . 'mod_user_webauthn_credentials'
        );
    }

    /** {@inheritdoc} */
    public function hasActiveTotpDevice(int $userId): bool
    {
        $activeCol = $this->quotedActiveColumn();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM {$this->quotedTokens} WHERE `user_id` = :uid AND {$activeCol} = 1"
            );
            $stmt->execute([':uid' => $userId]);

            return ((int) $stmt->fetchColumn()) > 0;
        } catch (PDOException $e) {
            error_log('[SqlUserMfaDeviceRepository] Failed to check MFA tokens (fail-close): ' . $e->getMessage());
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function hasAnyActiveMfaFactor(int $userId): bool
    {
        if ($this->hasActiveTotpDevice($userId)) {
            return true;
        }

        return $this->hasActiveWebAuthnCredentials($userId);
    }

    /** {@inheritdoc} */
    public function getUserDevices(int $userId): array
    {
        $activeCol = $this->quotedActiveColumn();
        $colName = $this->activeColumnName();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `device_name`, `created_at`, `last_used_at`, '
                . "{$activeCol} AS `active_state`, `is_default` "
                . "FROM {$this->quotedTokens} WHERE `user_id` = :uid "
                . "ORDER BY `is_default` DESC, {$activeCol} DESC, `id` DESC"
            );
            $stmt->execute([':uid' => $userId]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Failed to query user devices: ' . $e->getMessage());
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $activeVal = (int) ($row['active_state'] ?? ($row[$colName] ?? 1));
            $result[] = [
                'id'             => (int) ($row['id'] ?? 0),
                'device_name'    => (string) ($row['device_name'] ?? ''),
                'created_at'     => (string) ($row['created_at'] ?? date('Y-m-d H:i:s')),
                'last_used_at'   => isset($row['last_used_at']) ? (string) $row['last_used_at'] : null,
                'special_access' => $activeVal,
                'is_active'      => $activeVal,
                'is_default'     => (int) ($row['is_default'] ?? 0),
            ];
        }

        return $result;
    }

    /** {@inheritdoc} */
    public function getDefaultDevice(int $userId): ?array
    {
        $activeCol = $this->quotedActiveColumn();
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `device_name`, `created_at`, `last_used_at`, '
            . "{$activeCol} AS `active_state`, `is_default` "
            . "FROM {$this->quotedTokens} WHERE `user_id` = :uid AND {$activeCol} = 1 AND `is_default` = 1 LIMIT 1"
        );
        $stmt->execute([':uid' => $userId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $activeVal = (int) ($row['active_state'] ?? 1);

        return [
            'id'             => (int) $row['id'],
            'device_name'    => (string) ($row['device_name'] ?? ''),
            'created_at'     => (string) ($row['created_at'] ?? ''),
            'last_used_at'   => isset($row['last_used_at']) ? (string) $row['last_used_at'] : null,
            'special_access' => $activeVal,
            'is_active'      => $activeVal,
            'is_default'     => (int) ($row['is_default'] ?? 0),
        ];
    }

    /** {@inheritdoc} */
    public function enrollDevice(
        int $userId,
        string $deviceName,
        string $encryptedSecret,
        int $matchedStep
    ): void {
        $activeCol = $this->quotedActiveColumn();
        $lockClause = $this->forUpdateClause();
        $this->runInTransaction(function () use (
            $userId,
            $deviceName,
            $encryptedSecret,
            $matchedStep,
            $activeCol,
            $lockClause
        ): void {
            $countStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$this->quotedTokens} WHERE `user_id` = :uid AND {$activeCol} = 1{$lockClause}"
            );
            $countStmt->execute([':uid' => $userId]);
            $isDefault = $countStmt->fetchAll(PDO::FETCH_COLUMN) === [] ? 1 : 0;

            $insertSql = "INSERT INTO {$this->quotedTokens} "
                . "(`user_id`, `device_name`, `secret_encrypted`, `algorithm`, `digits`, `period`, "
                . "`last_used_step`, {$activeCol}, `is_default`, `last_used_at`) "
                . "VALUES (:uid, :dname, :sec, 'sha1', 6, 30, :step, 1, :is_default, :now)";

            $this->pdo->prepare($insertSql)->execute([
                ':uid'        => $userId,
                ':dname'      => $deviceName,
                ':sec'        => $encryptedSecret,
                ':step'       => $matchedStep,
                ':is_default' => $isDefault,
                ':now'        => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ]);
            $this->syncUserMfaStatus($userId);
        });
    }

    /** {@inheritdoc} */
    public function revokeDevice(int $userId, int $deviceId): bool
    {
        $activeCol = $this->quotedActiveColumn();
        $lockClause = $this->forUpdateClause();

        return (bool) $this->runInTransaction(function () use ($userId, $deviceId, $activeCol, $lockClause): bool {
            $checkStmt = $this->pdo->prepare(
                "SELECT `is_default` FROM {$this->quotedTokens} "
                . "WHERE `id` = :did AND `user_id` = :uid AND {$activeCol} = 1{$lockClause}"
            );
            $checkStmt->execute([':did' => $deviceId, ':uid' => $userId]);
            $deviceRow = $checkStmt->fetch(PDO::FETCH_ASSOC);
            if ($deviceRow === false) {
                return false;
            }

            $wasDefault = (int) ($deviceRow['is_default'] ?? 0) === 1;
            $stmt = $this->pdo->prepare(
                "UPDATE {$this->quotedTokens} SET {$activeCol} = 0, `is_default` = 0, `revoked_at` = :now "
                . "WHERE `id` = :did AND `user_id` = :uid AND {$activeCol} = 1"
            );
            $stmt->execute([
                ':now' => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
                ':did' => $deviceId,
                ':uid' => $userId,
            ]);
            $revoked = $stmt->rowCount() > 0;
            if ($revoked) {
                if ($wasDefault) {
                    $this->promoteLatestActiveDevice($userId, $activeCol);
                }
                $this->syncUserMfaStatus($userId);
            }

            return $revoked;
        });
    }

    /** {@inheritdoc} */
    public function setDefaultDevice(int $userId, int $deviceId): bool
    {
        $activeCol = $this->quotedActiveColumn();
        $lockClause = $this->forUpdateClause();

        return (bool) $this->runInTransaction(function () use ($userId, $deviceId, $activeCol, $lockClause): bool {
            $checkStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$this->quotedTokens} "
                . "WHERE `id` = :did AND `user_id` = :uid AND {$activeCol} = 1{$lockClause}"
            );
            $checkStmt->execute([':did' => $deviceId, ':uid' => $userId]);
            if ($checkStmt->fetchColumn() === false) {
                return false;
            }

            $this->pdo->prepare("UPDATE {$this->quotedTokens} SET `is_default` = 0 WHERE `user_id` = :uid")
                ->execute([':uid' => $userId]);
            $this->pdo->prepare(
                "UPDATE {$this->quotedTokens} SET `is_default` = 1 WHERE `id` = :did AND `user_id` = :uid"
            )->execute([':did' => $deviceId, ':uid' => $userId]);

            return true;
        });
    }

    /** {@inheritdoc} */
    public function findActiveDevicesForVerification(int $userId): array
    {
        $activeCol = $this->quotedActiveColumn();
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `secret_encrypted`, `last_used_step`, `algorithm`, `digits`, `period` '
            . "FROM {$this->quotedTokens} WHERE `user_id` = :uid AND {$activeCol} = 1 "
            . 'ORDER BY `is_default` DESC, `id` DESC'
        );
        $stmt->execute([':uid' => $userId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function markDeviceStepUsed(int $deviceId, int $matchedStep): bool
    {
        $upd = $this->pdo->prepare(
            "UPDATE {$this->quotedTokens} SET `last_used_step` = :step, `last_used_at` = :now "
            . 'WHERE `id` = :id AND (`last_used_step` IS NULL OR `last_used_step` < :step_check)'
        );
        $upd->execute([
            ':step'       => $matchedStep,
            ':now'        => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ':id'         => $deviceId,
            ':step_check' => $matchedStep,
        ]);

        return $upd->rowCount() > 0;
    }

    /** {@inheritdoc} */
    public function syncUserMfaStatus(int $userId): bool
    {
        $hasActive = $this->hasAnyActiveMfaFactor($userId);
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedUsers} SET `is_mfa_enabled` = :enabled, `updated_at` = :now WHERE `id` = :uid"
        );
        $stmt->execute([
            ':enabled' => $hasActive ? 1 : 0,
            ':now'     => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ':uid'     => $userId,
        ]);

        return $hasActive;
    }

    private function promoteLatestActiveDevice(int $userId, string $activeCol): void
    {
        $findStmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->quotedTokens} "
            . "WHERE `user_id` = :uid AND {$activeCol} = 1 ORDER BY `id` DESC LIMIT 1"
        );
        $findStmt->execute([':uid' => $userId]);
        $nextId = $findStmt->fetchColumn();
        if ($nextId !== false) {
            $promoteStmt = $this->pdo->prepare(
                "UPDATE {$this->quotedTokens} SET `is_default` = 1 WHERE `id` = :id AND `user_id` = :uid"
            );
            $promoteStmt->execute([':id' => (int) $nextId, ':uid' => $userId]);
        }
    }

    private function hasActiveWebAuthnCredentials(int $userId): bool
    {
        if ($this->webAuthnRepository !== null) {
            return $this->webAuthnRepository->hasActiveCredentials($userId);
        }
        $tableName = $this->tablePrefix . 'mod_user_webauthn_credentials';
        if (!\App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::tableExists($this->pdo, $tableName)) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM {$this->quotedWebAuthn} WHERE `user_id` = :uid AND `special_access` = 1"
            );
            $stmt->execute([':uid' => $userId]);

            return ((int) $stmt->fetchColumn()) > 0;
        } catch (PDOException $e) {
            error_log('[SqlUserMfaDeviceRepository] WebAuthn active check failed (fail-close): ' . $e->getMessage());
            throw $e;
        }
    }

    private function runInTransaction(callable $operation): mixed
    {
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $result;
        } catch (Exception $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function activeColumnName(): string
    {
        if (SqlUserColumnCapabilityInspector::hasColumnLive($this->pdo, $this->tableTokens, 'special_access')) {
            return 'special_access';
        }
        if (SqlUserColumnCapabilityInspector::hasColumnLive($this->pdo, $this->tableTokens, 'is_active')) {
            return 'is_active';
        }

        return 'special_access';
    }

    private function quotedActiveColumn(): string
    {
        return SqlIdentifierValidator::quote($this->activeColumnName());
    }

    private function forUpdateClause(): string
    {
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (PDOException $e) {
            error_log('[SqlUserMfaDeviceRepository] Driver lookup failed: ' . $e->getMessage());
            return '';
        }

        return $driver === 'sqlite' ? '' : ' FOR UPDATE';
    }
}
