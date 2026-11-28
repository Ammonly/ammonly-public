<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Dav\Domain\Model\DavDevice;
use App\Modules\Dav\Domain\Repository\DavDeviceRepositoryInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * SQL Implementation of DAV Device Repository across tiers (p_, h_, c_, s_).
 *
 * Provides database persistence operations for mobile and desktop DAV paired devices.
 */
final readonly class SqlDavDeviceRepository implements DavDeviceRepositoryInterface
{
    private const int TOUCH_DEBOUNCE_SECONDS = 300;
    private const string DATE_FORMAT_SQL = 'Y-m-d H:i:s';
    private const string COL_SPECIAL_ACCESS = 'special_access';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (AppTier::tryFromPrefix($resolved) === null) {
            throw new InvalidArgumentException("Invalid tier prefix: {$resolved}");
        }
        $this->tablePrefix = $resolved;
    }

    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix);
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
    }

    /** {@inheritdoc} */
    public function listByUser(int $userId): array
    {
        $rawTable = $this->tablePrefix . 'mod_dav_devices';
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessCol = $this->resolveDeviceAccessColumn($rawTable);
        $userJoin = $this->buildActiveUserJoinSql();
        $sql = "SELECT d.id, d.user_id, d.device_name, d.device_type, d.sync_token,
                       d.last_sync_at, d.`{$accessCol}` AS is_active, d.created_at
                FROM {$quotedTable} d{$userJoin}
                WHERE d.user_id = :uid AND d.`{$accessCol}` = 1
                ORDER BY d.id DESC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':uid' => $userId]);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $devices = [];
        foreach ($rows as $row) {
            $devices[] = $this->mapRowToDevice($row);
        }

        return $devices;
    }

    /** {@inheritdoc} */
    public function create(int $userId, string $deviceName, string $deviceType): DavDevice
    {
        $rawTable = $this->tablePrefix . 'mod_dav_devices';
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessCol = $this->resolveDeviceAccessColumn($rawTable);
        $token = bin2hex(random_bytes(24));
        $cleanName = trim($deviceName);
        if ($cleanName === '') {
            $cleanName = match (strtolower($deviceType)) {
                'ios'     => 'Apple iPhone / iPad',
                'android' => 'Android Smartphone',
                'macos'   => 'Apple Mac',
                default   => 'Personal Device',
            };
        }

        $cleanType = strtolower(trim($deviceType));
        if (!in_array($cleanType, ['ios', 'android', 'macos', 'other'], true)) {
            $cleanType = 'other';
        }

        $now = new DateTimeImmutable();
        $nowSql = $now->format(self::DATE_FORMAT_SQL);
        $sql = "INSERT INTO {$quotedTable}
                (user_id, device_name, device_type, sync_token, `{$accessCol}`, created_at, updated_at)
                VALUES (:uid, :dname, :dtype, :token, 1, :created_at, :updated_at)";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':uid'        => $userId,
            ':dname'      => $cleanName,
            ':dtype'      => $cleanType,
            ':token'      => $token,
            ':created_at' => $nowSql,
            ':updated_at' => $nowSql,
        ]);

        $id = (int) $this->pdo->lastInsertId();

        return new DavDevice(
            id: $id,
            userId: $userId,
            deviceName: $cleanName,
            deviceType: $cleanType,
            syncToken: $token,
            lastSyncAt: null,
            isActive: true,
            createdAt: $now
        );
    }

    /** {@inheritdoc} */
    public function delete(int $deviceId, int $userId): bool
    {
        $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_dav_devices');
        $sql = "DELETE FROM {$quotedTable} WHERE id = :id AND user_id = :uid";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':id'  => $deviceId,
            ':uid' => $userId,
        ]);

        return $stmt->rowCount() > 0;
    }

    /** {@inheritdoc} */
    public function findByToken(string $token): ?DavDevice
    {
        if ($token === '') {
            return null;
        }

        $rawTable = $this->tablePrefix . 'mod_dav_devices';
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessCol = $this->resolveDeviceAccessColumn($rawTable);
        $userJoin = $this->buildActiveUserJoinSql();
        $sql = "SELECT d.id, d.user_id, d.device_name, d.device_type, d.sync_token,
                       d.last_sync_at, d.`{$accessCol}` AS is_active, d.created_at
                FROM {$quotedTable} d{$userJoin}
                WHERE d.sync_token = :token AND d.`{$accessCol}` = 1
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':token' => $token]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !hash_equals((string) ($row['sync_token'] ?? ''), $token)) {
            return null;
        }

        return $this->mapRowToDevice($row);
    }

    /** {@inheritdoc} */
    public function touchSync(int $deviceId): bool
    {
        $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_dav_devices');
        $now = new DateTimeImmutable();
        $nowSql = $now->format(self::DATE_FORMAT_SQL);
        $thresholdSql = $now->modify('-' . self::TOUCH_DEBOUNCE_SECONDS . ' seconds')->format(self::DATE_FORMAT_SQL);

        $sql = "UPDATE {$quotedTable}
                SET last_sync_at = :now, updated_at = :updated_at
                WHERE id = :id AND (last_sync_at IS NULL OR last_sync_at <= :threshold)";
        $stmt = $this->pdo->prepare($sql);

        return $stmt->execute([
            ':now'        => $nowSql,
            ':updated_at' => $nowSql,
            ':id'         => $deviceId,
            ':threshold'  => $thresholdSql,
        ]);
    }

    private function resolveDeviceAccessColumn(string $rawTable): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, self::COL_SPECIAL_ACCESS)
            ? self::COL_SPECIAL_ACCESS
            : 'is_active';
    }

    private function buildActiveUserJoinSql(): string
    {
        $usersTable = $this->tablePrefix . 'mod_users_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, 'id')) {
            return '';
        }

        $conditions = ['u.id = d.user_id'];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, self::COL_SPECIAL_ACCESS)) {
            $conditions[] = 'u.special_access = 1';
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, 'status')) {
            $conditions[] = "u.status = 'active'";
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, 'is_active')) {
            $conditions[] = 'u.is_active = 1';
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, 'is_ai_agent')) {
            $conditions[] = 'u.is_ai_agent = 0';
        }

        $quotedUsers = SqlIdentifierValidator::quote($usersTable);

        return " INNER JOIN {$quotedUsers} u ON " . implode(' AND ', $conditions);
    }

    /** @param array<string, mixed> $row */
    private function mapRowToDevice(array $row): DavDevice
    {
        $lastSync = isset($row['last_sync_at']) && is_string($row['last_sync_at']) && $row['last_sync_at'] !== ''
            ? new DateTimeImmutable($row['last_sync_at'])
            : null;

        $createdAt = isset($row['created_at']) && is_string($row['created_at'])
            ? new DateTimeImmutable($row['created_at'])
            : new DateTimeImmutable();

        return new DavDevice(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            deviceName: (string) $row['device_name'],
            deviceType: (string) $row['device_type'],
            syncToken: (string) $row['sync_token'],
            lastSyncAt: $lastSync,
            isActive: (bool) $row['is_active'],
            createdAt: $createdAt
        );
    }
}
