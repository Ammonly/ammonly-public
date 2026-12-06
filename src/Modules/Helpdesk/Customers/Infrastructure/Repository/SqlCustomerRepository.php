<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Helpdesk\Customers\Domain\Model\Customer;
use App\Modules\Helpdesk\Customers\Domain\Repository\CustomerRepositoryInterface;
use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * SQL persistence implementation for Helpdesk Users.
 */
final class SqlCustomerRepository implements CustomerRepositoryInterface
{
    private const array BASE_COLUMNS = [
        'id', 'username', 'first_name', 'last_name', 'email', 'password_hash', 'phone',
        'avatar_url', 'locale', 'timezone', 'status', 'role', 'special_access',
        'created_at', 'updated_at', 'created_by', 'owner',
    ];

    private const array OPTIONAL_SECURITY_COLUMNS = [
        'auth_mode', 'company_id', 'profile_id', 'access_id', 'is_superuser', 'is_mfa_enabled', 'is_ai_agent',
    ];

    private readonly string $prefix;
    private readonly string $tableName;
    private readonly string $quotedTable;

    public function __construct(private readonly PDO $pdo, ?string $tablePrefix = null)
    {
        $resolved = $tablePrefix
            ?? (new TierPrefixResolver(AppTier::from('helpdesk'), $this->pdo))->resolvePrefix('users');
        $this->prefix = SqlIdentifierValidator::assertIdentifier($resolved);
        $this->tableName = $this->prefix . 'mod_users_records';
        $this->quotedTable = SqlIdentifierValidator::quote($this->tableName);
    }

    public static function clearCache(): void
    {
        // Stateless repository: no process-wide static cache retained.
    }

    public function findById(int $id): ?Customer
    {
        $sql = sprintf(
            'SELECT %s FROM %s WHERE `id` = :id AND `special_access` != 3 LIMIT 1',
            $this->buildSelectColumns(),
            $this->quotedTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateRow($row) : null;
    }

    public function findByUsername(string $username): ?Customer
    {
        $sql = sprintf(
            'SELECT %s FROM %s WHERE `username` = :username AND `special_access` != 3 LIMIT 1',
            $this->buildSelectColumns(),
            $this->quotedTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':username' => $username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateRow($row) : null;
    }

    public function findByEmail(string $email): ?Customer
    {
        $sql = sprintf(
            'SELECT %s FROM %s WHERE `email` = :email AND `special_access` != 3 LIMIT 1',
            $this->buildSelectColumns(),
            $this->quotedTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateRow($row) : null;
    }

    public function isAccountLocked(int $customerId, string $username): bool
    {
        $lockTable = $this->prefix . 'sys_account_lockouts';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $lockTable);
        if ($cols === [] || !isset($cols['locked_until'])) {
            return false;
        }
        $locked = false;
        try {
            $quotedLock = SqlIdentifierValidator::quote($lockTable);
            $now = gmdate('Y-m-d H:i:s');
            if (isset($cols['username'])) {
                $stmt = $this->pdo->prepare(
                    "SELECT 1 FROM {$quotedLock} WHERE `username` = :u AND `locked_until` > :now LIMIT 1"
                );
                $stmt->execute([':u' => $username, ':now' => $now]);
                $locked = $stmt->fetchColumn() !== false;
            } elseif (isset($cols['user_id'])) {
                $stmt = $this->pdo->prepare(
                    "SELECT 1 FROM {$quotedLock} WHERE `user_id` = :uid AND `locked_until` > :now LIMIT 1"
                );
                $stmt->execute([':uid' => $customerId, ':now' => $now]);
                $locked = $stmt->fetchColumn() !== false;
            }
        } catch (PDOException $e) {
            error_log('[SqlCustomerRepository::isAccountLocked] ' . $e->getMessage());
        }

        return $locked;
    }

    private function buildSelectColumns(): string
    {
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tableName);
        $selected = self::BASE_COLUMNS;
        foreach (self::OPTIONAL_SECURITY_COLUMNS as $col) {
            if (isset($schemaCols[$col])) {
                $selected[] = $col;
            }
        }
        $exprs = array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $selected);
        $coExpr = $schemaCols !== []
            ? (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $this->tableName, $this->quotedTable)
            : null;
        if ($coExpr !== null) {
            $exprs[] = $coExpr;
        } elseif ($schemaCols === [] || isset($schemaCols[CoOwnerSnapshotColumn::COLUMN])) {
            $exprs[] = SqlIdentifierValidator::quote(CoOwnerSnapshotColumn::COLUMN);
        }

        return implode(', ', $exprs);
    }

    public function save(Customer $customer): void
    {
        self::clearCache();
        $id = $customer->getId();
        if ($id === null) {
            $sql = sprintf(
                'INSERT INTO %s (`username`, `first_name`, `last_name`, `email`, `password_hash`, ' .
                '`phone`, `avatar_url`, `locale`, `timezone`, `status`, `role`, `special_access`, ' .
                '`created_by`, `owner`, `co_owners`) VALUES (:u, :fn, :ln, :e, :p, :ph, :av, :loc, :tz, ' .
                ':st, :r, :sa, :cb, :ow, :co)',
                $this->quotedTable
            );
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':u'   => $customer->getUsername(),
                ':fn'  => $customer->getFirstName(),
                ':ln'  => $customer->getLastName(),
                ':e'   => $customer->getEmail(),
                ':p'   => $customer->getPasswordHash(),
                ':ph'  => $customer->getPhone(),
                ':av'  => $customer->getAvatarUrl(),
                ':loc' => $customer->getLocale(),
                ':tz'  => $customer->getTimezone(),
                ':st'  => $customer->getStatus(),
                ':r'   => $customer->getRole(),
                ':sa'  => $customer->getSpecialAccess(),
                ':cb'  => $customer->getCreatedBy(),
                ':ow'  => $customer->getOwner(),
                ':co'  => $customer->getCoOwners(),
            ]);
            $this->coOwnerTable()->replaceForRecordsTable(
                $this->tableName,
                (int) $this->pdo->lastInsertId(),
                $customer->getCoOwners()
            );

            return;
        }

        $sql = sprintf(
            'UPDATE %s SET `username` = :u, `first_name` = :fn, `last_name` = :ln, `email` = :e, ' .
            '`password_hash` = :p, `phone` = :ph, `avatar_url` = :av, `locale` = :loc, `timezone` = :tz, ' .
            '`status` = :st, `role` = :r, `special_access` = :sa, `co_owners` = :co WHERE `id` = :id',
            $this->quotedTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':id'  => $id,
            ':u'   => $customer->getUsername(),
            ':fn'  => $customer->getFirstName(),
            ':ln'  => $customer->getLastName(),
            ':e'   => $customer->getEmail(),
            ':p'   => $customer->getPasswordHash(),
            ':ph'  => $customer->getPhone(),
            ':av'  => $customer->getAvatarUrl(),
            ':loc' => $customer->getLocale(),
            ':tz'  => $customer->getTimezone(),
            ':st'  => $customer->getStatus(),
            ':r'   => $customer->getRole(),
            ':sa'  => $customer->getSpecialAccess(),
            ':co'  => $customer->getCoOwners(),
        ]);
        $this->coOwnerTable()->replaceForRecordsTable($this->tableName, $id, $customer->getCoOwners());
    }

    private function coOwnerTable(): CoOwnerTableWriter
    {
        return new CoOwnerTableWriter($this->pdo);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): Customer
    {
        $createdAt = isset($row['created_at']) && is_string($row['created_at'])
            ? new DateTimeImmutable($row['created_at'])
            : null;
        $updatedAt = isset($row['updated_at']) && is_string($row['updated_at'])
            ? new DateTimeImmutable($row['updated_at'])
            : null;

        return new Customer(
            id: (int) $row['id'],
            username: (string) $row['username'],
            email: (string) $row['email'],
            passwordHash: (string) $row['password_hash'],
            firstName: isset($row['first_name']) ? (string) $row['first_name'] : null,
            lastName: isset($row['last_name']) ? (string) $row['last_name'] : null,
            phone: isset($row['phone']) ? (string) $row['phone'] : null,
            avatarUrl: isset($row['avatar_url']) ? (string) $row['avatar_url'] : null,
            locale: (string) ($row['locale'] ?? 'pl'),
            timezone: (string) ($row['timezone'] ?? 'Europe/Warsaw'),
            status: (string) ($row['status'] ?? 'active'),
            role: (string) ($row['role'] ?? 'customer'),
            specialAccess: (int) ($row['special_access'] ?? 1),
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            createdBy: (int) ($row['created_by'] ?? 1),
            owner: (int) ($row['owner'] ?? 1),
            coOwners: isset($row['co_owners']) ? (string) $row['co_owners'] : null,
            authMode: (string) ($row['auth_mode'] ?? 'local'),
            companyId: isset($row['company_id']) && is_numeric($row['company_id']) ? (int) $row['company_id'] : null,
            profileId: isset($row['profile_id']) && is_numeric($row['profile_id']) ? (int) $row['profile_id'] : null,
            accessId: isset($row['access_id']) && is_numeric($row['access_id']) ? (int) $row['access_id'] : null,
            isSuperuser: !empty($row['is_superuser']),
            isMfaEnabled: !empty($row['is_mfa_enabled']),
            isAiAgent: !empty($row['is_ai_agent'])
        );
    }
}

if (!class_exists('App\Modules\Tenant\Moderators\Infrastructure\Repository\SqlModeratorRepository', false)) {
    class_alias(
        SqlCustomerRepository::class,
        'App\Modules\Tenant\Moderators\Infrastructure\Repository\SqlModeratorRepository'
    );
}
