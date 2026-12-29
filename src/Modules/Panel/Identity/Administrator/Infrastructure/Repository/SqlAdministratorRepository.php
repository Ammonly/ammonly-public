<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Administrator\Domain\Model\Administrator;
use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdministratorRepositoryInterface;
use DateTimeImmutable;
use PDO;

/**
 * SQL persistence implementation for Platform Administrators.
 *
 * @package App\Modules\Panel\Identity\Administrator\Infrastructure\Repository
 */
final class SqlAdministratorRepository implements AdministratorRepositoryInterface, ResettableCacheInterface
{
    private const string SELECT_COLUMNS = '`id`, `username`, `email`, `password_hash`, `is_superuser`, '
        . '`locale`, `created_at`, `updated_at`, `created_by`, `owner`, `is_mfa_enabled`, `status`, `special_access`';

    private const string LIST_SELECT_COLUMNS = '`id`, `username`, `email`, `is_superuser`, '
        . '`locale`, `created_at`, `updated_at`, `created_by`, `owner`, `is_mfa_enabled`, `status`, `special_access`';

    /** @var array<string, Administrator> */
    private static array $cacheById = [];

    /** @var array<string, Administrator> */
    private static array $cacheByUsername = [];

    /** @var array<string, Administrator> */
    private static array $cacheByEmail = [];

    private readonly string $tableName;
    private readonly string $quotedTable;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tableName = null
    ) {
        $resolved = $tableName ?? AppTier::panel()->usersTable();
        $this->tableName = SqlIdentifierValidator::assertIdentifier($resolved);
        $this->quotedTable = SqlIdentifierValidator::quote($this->tableName);
    }

    public static function clearCache(): void
    {
        self::$cacheById = [];
        self::$cacheByUsername = [];
        self::$cacheByEmail = [];
    }

    /** {@inheritdoc} */
    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /** {@inheritdoc} */
    public function findById(int $id): ?Administrator
    {
        $cacheKey = $this->tableName . ':' . $id;
        if (isset(self::$cacheById[$cacheKey])) {
            return self::$cacheById[$cacheKey];
        }

        $sql = sprintf(
            'SELECT %s FROM %s WHERE `id` = :id AND `special_access` != 3 LIMIT 1',
            self::SELECT_COLUMNS,
            $this->quotedTable
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            $admin = $this->hydrateRow($row);
            $this->storeInCache($admin);

            return $admin;
        }

        return null;
    }

    /** {@inheritdoc} */
    public function findByUsername(string $username): ?Administrator
    {
        $cacheKey = $this->tableName . ':' . strtolower($username);
        if (isset(self::$cacheByUsername[$cacheKey])) {
            return self::$cacheByUsername[$cacheKey];
        }

        $sql = sprintf(
            'SELECT %s FROM %s WHERE `username` = :username AND `special_access` != 3 LIMIT 1',
            self::SELECT_COLUMNS,
            $this->quotedTable
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':username' => $username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            $admin = $this->hydrateRow($row);
            $this->storeInCache($admin);

            return $admin;
        }

        return null;
    }

    /** {@inheritdoc} */
    public function findByEmail(string $email): ?Administrator
    {
        $cacheKey = $this->tableName . ':' . strtolower($email);
        if (isset(self::$cacheByEmail[$cacheKey])) {
            return self::$cacheByEmail[$cacheKey];
        }

        $sql = sprintf(
            'SELECT %s FROM %s WHERE `email` = :email AND `special_access` != 3 LIMIT 1',
            self::SELECT_COLUMNS,
            $this->quotedTable
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            $admin = $this->hydrateRow($row);
            $this->storeInCache($admin);

            return $admin;
        }

        return null;
    }

    private function storeInCache(Administrator $admin): void
    {
        if ($admin->getId() !== null) {
            self::$cacheById[$this->tableName . ':' . $admin->getId()] = $admin;
        }
        self::$cacheByUsername[$this->tableName . ':' . strtolower($admin->getUsername())] = $admin;
        self::$cacheByEmail[$this->tableName . ':' . strtolower($admin->getEmail())] = $admin;
    }

    /** {@inheritdoc} */
    public function save(Administrator $admin): int
    {
        self::clearCache();

        return ($admin->getId() !== null && $admin->getId() > 0)
            ? $this->updateAdministrator($admin)
            : $this->insertAdministrator($admin);
    }

    private function updateAdministrator(Administrator $admin): int
    {
        $setClause = '`username` = :username, `email` = :email, `password_hash` = :hash, '
            . '`is_superuser` = :super, `locale` = :locale, '
            . '`status` = :status, `special_access` = :sa, `is_mfa_enabled` = :mfa';

        $sql = sprintf('UPDATE %s SET %s WHERE `id` = :id', $this->quotedTable, $setClause);
        $params = [
            ':username' => $admin->getUsername(),
            ':email'    => $admin->getEmail(),
            ':hash'     => $admin->getPasswordHash(),
            ':super'    => $admin->isSuperuser() ? 1 : 0,
            ':locale'   => $admin->getLocale(),
            ':status'   => $admin->getStatus(),
            ':sa'       => $admin->getSpecialAccess(),
            ':mfa'      => $admin->isMfaEnabled() ? 1 : 0,
            ':id'       => (int) $admin->getId(),
        ];

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $admin->getId();
    }

    private function insertAdministrator(Administrator $admin): int
    {
        $columns = '`username`, `email`, `password_hash`, `is_superuser`, '
            . '`locale`, `status`, `special_access`, `is_mfa_enabled`, `created_by`, `owner`';
        $values = ':username, :email, :hash, :super, :locale, :status, :sa, :mfa, :cb, :owner';

        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $this->quotedTable, $columns, $values);
        $params = [
            ':username' => $admin->getUsername(),
            ':email'    => $admin->getEmail(),
            ':hash'     => $admin->getPasswordHash(),
            ':super'    => $admin->isSuperuser() ? 1 : 0,
            ':locale'   => $admin->getLocale(),
            ':status'   => $admin->getStatus(),
            ':sa'       => $admin->getSpecialAccess(),
            ':mfa'      => $admin->isMfaEnabled() ? 1 : 0,
            ':cb'       => $admin->getCreatedBy(),
            ':owner'    => $admin->getOwner(),
        ];

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function findPaginated(int $limit = 50, int $offset = 0): array
    {
        $safeLimit = max(1, min($limit, 200));
        $safeOffset = max(0, $offset);

        $countSql = sprintf(
            'SELECT COUNT(`id`) AS `total` FROM %s WHERE `special_access` != 3',
            $this->quotedTable
        );
        $countStmt = $this->pdo->query($countSql);
        $total = $countStmt !== false ? (int) $countStmt->fetchColumn() : 0;

        $dataSql = sprintf(
            'SELECT %s FROM %s WHERE `special_access` != 3 ORDER BY `id` ASC LIMIT :lim OFFSET :off',
            self::LIST_SELECT_COLUMNS,
            $this->quotedTable
        );
        $dataStmt = $this->pdo->prepare($dataSql);
        $dataStmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
        $dataStmt->bindValue(':off', $safeOffset, PDO::PARAM_INT);
        $dataStmt->execute();

        /** @var list<array<string, mixed>> $rawItems */
        $rawItems = $dataStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $items = [];
        foreach ($rawItems as $item) {
            unset($item['password_hash']);
            $items[] = $item;
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param array<string, mixed> $row Database row.
     */
    private function hydrateRow(array $row): Administrator
    {
        $createdAt = !empty($row['created_at'])
            ? new DateTimeImmutable((string) $row['created_at'])
            : null;
        $updatedAt = !empty($row['updated_at'])
            ? new DateTimeImmutable((string) $row['updated_at'])
            : null;

        $status = (string) ($row['status'] ?? 'active');

        return new Administrator(
            id: (int) $row['id'],
            username: (string) $row['username'],
            email: (string) $row['email'],
            passwordHash: (string) $row['password_hash'],
            isActive: $status === 'active' && (int) ($row['special_access'] ?? 1) === 1,
            isSuperuser: (bool) ($row['is_superuser'] ?? false),
            locale: (string) ($row['locale'] ?? 'en'),
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            createdBy: (int) ($row['created_by'] ?? 1),
            owner: (int) ($row['owner'] ?? 1),
            isMfaEnabled: (bool) ($row['is_mfa_enabled'] ?? false),
            status: $status,
            specialAccess: (int) ($row['special_access'] ?? 1)
        );
    }
}
