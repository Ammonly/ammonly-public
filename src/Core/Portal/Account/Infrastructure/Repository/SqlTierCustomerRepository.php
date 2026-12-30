<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Core\Security\Identity\ActorEmailVerificationInspector;

use App\Core\Access\Application\Service\DefaultUserRoleAssignmentResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Session\Infrastructure\Handler\SessionLifecycleArchiver;
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Portal\Account\Domain\Model\CmsCustomer;
use App\Core\Portal\Account\Domain\Repository\CmsCustomerRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserColumnCapabilityInspector;
use DateTimeImmutable;
use PDO;

/**
 * SQL persistence repository for customer accounts and strictly-scoped verified customer orders.
 *
 * Implements strict BOLA/IDOR and verified-email protection on all order queries.
 *
 * @package App\Core\Portal\Account\Infrastructure\Repository
 */
final readonly class SqlTierCustomerRepository implements CmsCustomerRepositoryInterface
{
    public const string STOREFRONT_CUSTOMER_PROFILE_CODE = 'storefront_customer';
    private const string SQL_SPECIAL_ACCESS = ' AND `special_access` = 1';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
    }

    public function findByEmail(string $email): ?CmsCustomer
    {
        $access = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $this->usersTable(), 'special_access')
            ? self::SQL_SPECIAL_ACCESS : '';
        $stmt = $this->pdo->prepare(
            $this->selectUsersSql() . "WHERE `email` = :email AND `is_active` = 1{$access} LIMIT 1"
        );
        $stmt->execute([':email' => strtolower(trim($email))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrateCustomer($row) : null;
    }

    public function findById(int $id): ?CmsCustomer
    {
        $access = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $this->usersTable(), 'special_access')
            ? self::SQL_SPECIAL_ACCESS : '';
        $stmt = $this->pdo->prepare(
            $this->selectUsersSql() . "WHERE `id` = :id AND `is_active` = 1{$access} LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrateCustomer($row) : null;
    }

    public function create(CmsCustomer $customer): CmsCustomer
    {
        $usersTable = $this->usersTable();
        $params = [
            ':username'      => $customer->username,
            ':email'         => strtolower(trim($customer->email)),
            ':password_hash' => $customer->passwordHash,
            ':first_name'    => $customer->firstName,
            ':last_name'     => $customer->lastName,
            ':phone'         => $customer->phone,
            ':company_name'  => $customer->companyName,
            ':vat_id'        => $customer->vatId,
            ':account_type'  => $customer->accountType,
            ':is_active'     => $customer->isActive ? 1 : 0,
            ':locale'        => $customer->locale,
        ];
        [$extraCols, $extraVals] = $this->appendOptionalCreateColumns($usersTable, $customer, $params);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$usersTable}`
             (`username`, `email`, `password_hash`, `first_name`, `last_name`, `phone`,
              `company_name`, `vat_id`, `account_type`, `is_active`, `locale`{$extraCols})
             VALUES
             (:username, :email, :password_hash, :first_name, :last_name, :phone,
              :company_name, :vat_id, :account_type, :is_active, :locale{$extraVals})"
        );
        $stmt->execute($params);

        $customer->id = (int) $this->pdo->lastInsertId();
        if (isset($params[':profile_id']) && is_numeric($params[':profile_id']) && (int) $params[':profile_id'] > 0) {
            $customer->profileId = (int) $params[':profile_id'];
        }
        if (isset($params[':access_id']) && is_numeric($params[':access_id']) && (int) $params[':access_id'] > 0) {
            $customer->accessId = (int) $params[':access_id'];
        }
        if (!$customer->emailVerified) {
            (new ActorEmailVerificationInspector($this->pdo, $this->tablePrefix))
                ->markPending($customer->id, $customer->email);
        }

        return $customer;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: string, 1: string}
     */
    private function appendOptionalCreateColumns(string $usersTable, CmsCustomer $customer, array &$params): array
    {
        $extraCols = '';
        $extraVals = '';
        $optional = $this->resolveOptionalCreateAttributes($usersTable, $customer);
        foreach ($optional as $col => $val) {
            $extraCols .= ", `{$col}`";
            $extraVals .= ", :{$col}";
            $params[":{$col}"] = $val;
        }

        return [$extraCols, $extraVals];
    }

    /** @return array<string, mixed> */
    private function resolveOptionalCreateAttributes(string $usersTable, CmsCustomer $customer): array
    {
        $attrs = [];
        if ($customer->termsAcceptedAt !== null) {
            $attrs['terms_accepted_at'] = $customer->termsAcceptedAt->format('Y-m-d H:i:s.u');
        }
        if (SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, 'status')) {
            $attrs['status'] = $customer->status;
        }
        if (SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, 'email_verified_at')) {
            $verAt = $customer->emailVerified ? ($customer->emailVerifiedAt ?? new DateTimeImmutable()) : null;
            $attrs['email_verified_at'] = $verAt?->format('Y-m-d H:i:s.u');
        }
        if (SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, 'b2b_membership_verified')) {
            $attrs['b2b_membership_verified'] = $customer->b2bMembershipVerified ? 1 : 0;
        }
        $defaults = DefaultUserRoleAssignmentResolver::resolve($this->pdo, $this->tablePrefix, null, 2);
        foreach (['profile_id', 'access_id', 'structure_id'] as $roleCol) {
            $resolvedVal = match ($roleCol) {
                'profile_id' => $customer->profileId ?? $this->resolveStorefrontCustomerProfileId(),
                'access_id'  => $customer->accessId ?? $defaults['access_id'],
                default      => $defaults[$roleCol],
            };
            if (
                $resolvedVal !== null
                && SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, $roleCol)
            ) {
                $attrs[$roleCol] = $resolvedVal;
            }
        }

        return $attrs;
    }

    /**
     * Resolves the dedicated non-admin `storefront_customer` profile ID (never profile #1 / `is_default = 1`).
     */
    private function resolveStorefrontCustomerProfileId(): ?int
    {
        $configured = $this->resolveExplicitNonAdminDefaultProfileId();
        if ($configured !== null) {
            return $configured;
        }
        $profilesTable = $this->tablePrefix . 'mod_profiles_records';
        if (!SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $profilesTable, 'code')) {
            return null;
        }
        $conds = ['`code` = :code', '`id` <> 1'];
        if (SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $profilesTable, 'special_access')) {
            $conds[] = '`special_access` = 1';
        }
        if (SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $profilesTable, 'status')) {
            $conds[] = "`status` = 'active'";
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$profilesTable}` WHERE " . implode(' AND ', $conds) . ' ORDER BY `id` ASC LIMIT 1'
        );
        $stmt->execute([':code' => self::STOREFRONT_CUSTOMER_PROFILE_CODE]);
        $found = $stmt->fetchColumn();

        return $found !== false && (int) $found > 1 ? (int) $found : null;
    }

    private function resolveExplicitNonAdminDefaultProfileId(): ?int
    {
        $settingsTable = $this->tablePrefix . 'core_settings_records';
        if (!SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $settingsTable, 'setting_key')) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `setting_value` FROM `{$settingsTable}` WHERE `setting_key` = 'default_user_profile_id' LIMIT 1"
        );
        $stmt->execute();
        $raw = $stmt->fetchColumn();

        return ($raw !== false && is_numeric($raw) && (int) $raw > 1) ? (int) $raw : null;
    }

    public function markEmailVerified(int $customerId): bool
    {
        return (new ActorEmailVerificationInspector($this->pdo, $this->tablePrefix))->clear($customerId);
    }

    public function update(CmsCustomer $customer): bool
    {
        $usersTable = $this->usersTable();
        $hasStatus = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, 'status');
        $statusClause = $hasStatus ? ', `status` = :status' : '';
        $stmt = $this->pdo->prepare(
            "UPDATE `{$usersTable}`
             SET `first_name` = :first_name, `last_name` = :last_name, `phone` = :phone,
                 `company_name` = :company_name, `vat_id` = :vat_id, `account_type` = :account_type,
                 `password_hash` = :password_hash{$statusClause}
             WHERE `id` = :id"
        );
        $params = [
            ':id'            => $customer->id,
            ':first_name'    => $customer->firstName,
            ':last_name'     => $customer->lastName,
            ':phone'         => $customer->phone,
            ':company_name'  => $customer->companyName,
            ':vat_id'        => $customer->vatId,
            ':account_type'  => $customer->accountType,
            ':password_hash' => $customer->passwordHash,
        ];
        if ($hasStatus) {
            $params[':status'] = $customer->status;
        }

        return $stmt->execute($params);
    }

    public function updateLastLogin(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE `' . $this->usersTable() . '` SET `last_login_at` = :now WHERE `id` = :id'
        );
        $stmt->execute([':id' => $id, ':now' => (new DateTimeImmutable())->format('Y-m-d H:i:s')]);
    }

    public function revokeOtherSessions(int $customerId, ?string $keepSessionToken = null): void
    {
        $sessionsTable = $this->tablePrefix . 'mod_user_sessions';
        if ($customerId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $sessionsTable) === []) {
            return;
        }
        SessionLifecycleArchiver::archiveUserSessions(
            $this->pdo,
            $sessionsTable,
            $customerId,
            'password_changed',
            null,
            $keepSessionToken
        );
        if ($keepSessionToken === null) {
            (new PostSyncEvictionService($this->pdo))->evictLeasesForSessionOrActor(
                ActiveTierContext::tier($this->tablePrefix),
                $customerId
            );
        }
    }

    public function getCustomerOrders(int $customerId, int $limit = 50, int $offset = 0): array
    {
        return (new SqlTierCustomerOrderQueryHelper($this->pdo, $this))
            ->getCustomerOrders($customerId, $limit, $offset);
    }

    public function countCustomerOrders(int $customerId): int
    {
        return (new SqlTierCustomerOrderQueryHelper($this->pdo, $this))->countCustomerOrders($customerId);
    }

    public function getCustomerOrderById(int $customerId, int $orderId): ?array
    {
        return (new SqlTierCustomerOrderQueryHelper($this->pdo, $this))->getCustomerOrderById($customerId, $orderId);
    }

    public function getOrderById(int $orderId): ?array
    {
        return (new SqlTierCustomerOrderQueryHelper($this->pdo, $this))->getOrderById($orderId);
    }

    /** @return array<string, mixed>|null */
    public function getDefaultCustomerAddress(int $customerId): ?array
    {
        if ($customerId <= 0) {
            return null;
        }
        $rows = (new SqlTierCustomerAddressRepository($this->pdo, $this->tablePrefix))
            ->fetchCustomerAddresses($customerId);
        $first = $rows[0] ?? null;

        return (is_array($first) && (!empty($first['street']) || !empty($first['city']))) ? $first : null;
    }

    private function selectUsersSql(): string
    {
        $usersTable = $this->usersTable();
        $authCol = SqlUserColumnCapabilityInspector::projectAuthModeColumn($this->pdo, $usersTable);
        $statusCol = SqlUserColumnCapabilityInspector::projectStatusColumn($this->pdo, $usersTable);
        $aiCol = SqlUserColumnCapabilityInspector::projectAiAgentColumn($this->pdo, $usersTable);
        $verCol = ActorEmailVerificationInspector::projectVerifiedColumn($this->pdo, $this->tablePrefix);
        $verAtCol = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, 'email_verified_at')
            ? '`email_verified_at`' : 'NULL AS `email_verified_at`';
        $b2bVerCol = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, 'b2b_membership_verified')
            ? '`b2b_membership_verified`' : '0 AS `b2b_membership_verified`';
        $profCol = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, 'profile_id')
            ? '`profile_id`' : 'NULL AS `profile_id`';
        $accCol = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $usersTable, 'access_id')
            ? '`access_id`' : 'NULL AS `access_id`';

        return 'SELECT `id`, `username`, `email`, `password_hash`, `first_name`, `last_name`, '
            . '`phone`, `company_name`, `vat_id`, `account_type`, `is_active`, `locale`, '
            . "`last_login_at`, `created_at`, {$authCol}, {$statusCol}, {$aiCol}, {$verCol}, "
            . "{$verAtCol}, {$b2bVerCol}, {$profCol}, {$accCol} "
            . "FROM `{$usersTable}` ";
    }

    private function usersTable(): string
    {
        return $this->tablePrefix . 'mod_users_records';
    }

    /** @param array<string, mixed> $r */
    private function hydrateCustomer(array $r): CmsCustomer
    {
        return new CmsCustomer(
            id: (int) $r['id'],
            username: (string) ($r['username'] ?? $r['email']),
            email: (string) $r['email'],
            passwordHash: (string) $r['password_hash'],
            firstName: $this->nullableString($r['first_name'] ?? null),
            lastName: $this->nullableString($r['last_name'] ?? null),
            phone: $this->nullableString($r['phone'] ?? null),
            companyName: $this->nullableString($r['company_name'] ?? null),
            vatId: $this->nullableString($r['vat_id'] ?? null),
            accountType: (string) ($r['account_type'] ?? 'b2c'),
            isActive: (int) ($r['is_active'] ?? 1) === 1,
            locale: (string) ($r['locale'] ?? 'en-US'),
            lastLoginAt: $this->nullableDateTime($r['last_login_at'] ?? null),
            createdAt: $this->nullableDateTime($r['created_at'] ?? null),
            authMode: is_string($r['auth_mode'] ?? null) ? $r['auth_mode'] : 'local_and_sso',
            status: is_string($r['status'] ?? null) && $r['status'] !== '' ? $r['status'] : CmsCustomer::STATUS_ACTIVE,
            isAiAgent: !empty($r['is_ai_agent']),
            emailVerified: array_key_exists('email_verified', $r) && (int) $r['email_verified'] === 1,
            emailVerifiedAt: $this->nullableDateTime($r['email_verified_at'] ?? null),
            b2bMembershipVerified: !empty($r['b2b_membership_verified']),
            profileId: $this->positiveIntOrNull($r['profile_id'] ?? null),
            accessId: $this->positiveIntOrNull($r['access_id'] ?? null),
        );
    }

    private function nullableString(mixed $value): ?string
    {
        return $value !== null ? (string) $value : null;
    }

    private function nullableDateTime(mixed $value): ?DateTimeImmutable
    {
        return !empty($value) ? new DateTimeImmutable((string) $value) : null;
    }

    private function positiveIntOrNull(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
