<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Api\Domain\Model\ApiKeyOwner;
use App\Core\Api\Domain\Model\ApiOwnershipMode;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Repository\ApiKeyRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeImmutable;
use Exception;
use PDO;
use PDOException;

/**
 * SQL Implementation of ApiKeyRepositoryInterface supporting 3-Plane API accounts,
 * bound tier user/profile/access resolution, and legacy schema fallback.
 */
final readonly class SqlApiKeyRepository implements ApiKeyRepositoryInterface
{
    private const string TABLE_SUFFIX = 'core_api_key_records';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    public function findByToken(string $rawToken): ?ApiKey
    {
        if (trim($rawToken) === '') {
            return null;
        }

        $hash = hash('sha256', $rawToken);
        $tableName = $this->tablePrefix . self::TABLE_SUFFIX;
        $usersTable = $this->tablePrefix . 'mod_users_records';

        try {
            $extendedRow = $this->queryExtendedByHash($tableName, $usersTable, $hash);

            return is_array($extendedRow) ? $this->hydrateRow($extendedRow) : null;
        } catch (PDOException $e) {
            return $this->handleExtendedLookupError($tableName, $usersTable, $hash, $e);
        }
    }

    public function findBuiltInAccount(ApiPlane $plane, int $tierId, ?string $keyPrefix = null): ?ApiKey
    {
        $tableName = $this->tablePrefix . self::TABLE_SUFFIX;
        $sql = "SELECT `id`, `name`, `api_plane`, `bound_user_id`, `profile_id`, `access_id`, `ownership_mode`,
                       `key_prefix`, `key_hash`, `mtls_fingerprint`, `allowed_ips_json`, `scopes`, `rate_limit`,
                       `max_records_per_hour`, `expires_at`, `last_used_at`, `is_system_account`, `is_active`,
                       `special_access`, `tier_id`, `owner`, `created_by`
                FROM `{$tableName}`
                WHERE `is_system_account` = 1
                  AND `is_active` = 1
                  AND `special_access` = 1
                  AND `api_plane` = :plane
                  AND `tier_id` = :tier_id";
        $params = ['plane' => $plane->value, 'tier_id' => $tierId];
        if ($keyPrefix !== null && trim($keyPrefix) !== '') {
            $sql .= ' AND `key_prefix` = :pfx';
            $params['pfx'] = trim($keyPrefix);
        }
        $sql .= ' ORDER BY `id` ASC LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $this->hydrateRow($row) : null;
        } catch (Exception $e) {
            error_log('[SqlApiKeyRepository] findBuiltInAccount notice: ' . $e->getMessage());

            return null;
        }
    }

    public function touchLastUsed(int $id): void
    {
        $tableName = $this->tablePrefix . self::TABLE_SUFFIX;

        try {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$tableName}` SET `last_used_at` = CURRENT_TIMESTAMP(6) WHERE `id` = :id"
            );
            $stmt->execute(['id' => $id]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>|null
     * @throws PDOException
     */
    private function queryExtendedByHash(string $tableName, string $usersTable, string $hash): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT k.`id`, k.`name`, k.`api_plane`, k.`bound_user_id`, k.`profile_id`, k.`access_id`,
                    k.`ownership_mode`, k.`key_prefix`, k.`key_hash`, k.`mtls_fingerprint`,
                    k.`allowed_ips_json`, k.`scopes`, k.`rate_limit`, k.`max_records_per_hour`,
                    k.`expires_at`, k.`last_used_at`, k.`is_system_account`, k.`is_active`,
                    k.`special_access`, k.`tier_id`, k.`owner`, k.`created_by`,
                    u.`id` AS `owner_row_id`, u.`username` AS `owner_username`, u.`email` AS `owner_email`,
                    u.`profile_id` AS `owner_profile_id`, u.`special_access` AS `owner_special_access`,
                    u.`is_superuser` AS `owner_is_superuser`
             FROM `{$tableName}` k
             LEFT JOIN `{$usersTable}` u
               ON u.`id` = COALESCE(NULLIF(k.`bound_user_id`, 0), NULLIF(k.`owner`, 0), NULLIF(k.`created_by`, 0))
             WHERE k.`is_active` = 1 AND k.`special_access` = 1 AND k.`key_hash` = :hash
             LIMIT 1"
        );
        $stmt->execute(['hash' => $hash]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    private function handleExtendedLookupError(
        string $tableName,
        string $usersTable,
        string $hash,
        PDOException $error
    ): ?ApiKey {
        error_log('[SqlApiKeyRepository] queryExtendedByHash fallback: ' . $error->getMessage());

        if ($this->isMissingTableError($error)) {
            $extendedNoJoin = $this->queryExtendedWithoutUsersJoin($tableName, $hash);
            if ($extendedNoJoin !== false) {
                return is_array($extendedNoJoin) ? $this->hydrateRow($extendedNoJoin) : null;
            }
        }

        if (!$this->isMissingColumnError($error) && !$this->isMissingTableError($error)) {
            return null;
        }

        $legacyRow = $this->queryMinimalByHash($tableName, $usersTable, $hash);

        return is_array($legacyRow) ? $this->hydrateRow($legacyRow) : null;
    }

    /** @return array<string, mixed>|null|false False signals legacy schema lacking extended columns. */
    private function queryExtendedWithoutUsersJoin(string $tableName, string $hash): array|null|false
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `name`, `api_plane`, `bound_user_id`, `profile_id`, `access_id`, `ownership_mode`,
                        `key_prefix`, `key_hash`, `mtls_fingerprint`, `allowed_ips_json`, `scopes`, `rate_limit`,
                        `max_records_per_hour`, `expires_at`, `last_used_at`, `is_system_account`, `is_active`,
                        `special_access`, `tier_id`, `owner`, `created_by`
                 FROM `{$tableName}`
                 WHERE `is_active` = 1 AND `special_access` = 1 AND `key_hash` = :hash
                 LIMIT 1"
            );
            $stmt->execute(['hash' => $hash]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            return $this->isMissingColumnError($e) ? false : null;
        }
    }

    private function isMissingColumnError(PDOException $error): bool
    {
        $sqlState = (string) $error->getCode();
        $message = strtolower($error->getMessage());

        return $sqlState === '42S22'
            || str_contains($message, 'unknown column')
            || str_contains($message, 'no such column');
    }

    private function isMissingTableError(PDOException $error): bool
    {
        $sqlState = (string) $error->getCode();
        $message = strtolower($error->getMessage());

        return $sqlState === '42S02'
            || str_contains($message, 'no such table')
            || str_contains($message, "doesn't exist");
    }

    /** @return array<string, mixed>|null */
    private function queryMinimalByHash(string $tableName, string $usersTable, string $hash): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT k.`id`, k.`name`, k.`key_prefix`, k.`key_hash`, k.`scopes`, k.`rate_limit`,
                        k.`expires_at`, k.`last_used_at`, k.`is_active`, k.`tier_id`, k.`owner`, k.`created_by`,
                        u.`id` AS `owner_row_id`, u.`username` AS `owner_username`, u.`email` AS `owner_email`,
                        u.`profile_id` AS `owner_profile_id`, u.`special_access` AS `owner_special_access`
                 FROM `{$tableName}` k
                 LEFT JOIN `{$usersTable}` u
                   ON u.`id` = COALESCE(NULLIF(k.`owner`, 0), NULLIF(k.`created_by`, 0))
                 WHERE k.`is_active` = 1 AND k.`key_hash` = :hash
                 LIMIT 1"
            );
            $stmt->execute(['hash' => $hash]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            return $this->findByTokenWithoutUsersJoin($tableName, $hash, $e);
        }
    }

    /** @return array<string, mixed>|null */
    private function findByTokenWithoutUsersJoin(string $tableName, string $hash, Exception $joinError): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `name`, `key_prefix`, `key_hash`, `scopes`, `rate_limit`,
                        `expires_at`, `last_used_at`, `is_active`, `tier_id`, `owner`, `created_by`
                 FROM `{$tableName}`
                 WHERE `is_active` = 1 AND `key_hash` = :hash
                 LIMIT 1"
            );
            $stmt->execute(['hash' => $hash]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $row : null;
        } catch (Exception) {
            error_log('[SqlApiKeyRepository] findByTokenHash notice: ' . $joinError->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): ApiKey
    {
        $scopes = $this->decodeStringList($row['scopes'] ?? null);
        $allowedIps = $this->decodeStringList($row['allowed_ips_json'] ?? null);
        [$plane, $ownershipMode, $isSystemAccount] = $this->resolvePlaneAndOwnership($row);

        return new ApiKey(
            id: (int) ($row['id'] ?? 0),
            name: (string) ($row['name'] ?? 'API Token'),
            keyPrefix: (string) ($row['key_prefix'] ?? 'api_token'),
            keyHash: (string) ($row['key_hash'] ?? ''),
            scopes: $scopes,
            rateLimit: max(1, (int) ($row['rate_limit'] ?? 120)),
            expiresAt: $this->parseOptionalDate($row['expires_at'] ?? null),
            lastUsedAt: $this->parseOptionalDate($row['last_used_at'] ?? null),
            isActive: !empty($row['is_active']),
            tierId: $this->parseNullablePositiveInt($row['tier_id'] ?? null),
            ownerId: isset($row['owner']) && is_numeric($row['owner']) ? (int) $row['owner'] : 0,
            createdBy: isset($row['created_by']) && is_numeric($row['created_by']) ? (int) $row['created_by'] : 0,
            owner: $this->hydrateOwner($row),
            apiPlane: $plane,
            boundUserId: $this->parseNullablePositiveInt($row['bound_user_id'] ?? null),
            profileId: $this->parseNullablePositiveInt($row['profile_id'] ?? null),
            accessId: $this->parseNullablePositiveInt($row['access_id'] ?? null),
            ownershipMode: $ownershipMode,
            mtlsFingerprint: $this->parseNullableNonEmptyString($row['mtls_fingerprint'] ?? null),
            allowedIps: $allowedIps,
            maxRecordsPerHour: max(1, (int) ($row['max_records_per_hour'] ?? 10_000)),
            isSystemAccount: $isSystemAccount,
            specialAccess: isset($row['special_access']) && is_numeric($row['special_access'])
                ? (int) $row['special_access']
                : 1,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: ApiPlane, 1: ApiOwnershipMode, 2: bool}
     */
    private function resolvePlaneAndOwnership(array $row): array
    {
        if (($row['name'] ?? '') === 'cluster_panel_bridge' && (int) ($row['tier_id'] ?? 0) === 1) {
            return [ApiPlane::System, ApiOwnershipMode::User, true];
        }
        $plane = ApiPlane::tryFromSegment((string) ($row['api_plane'] ?? 'user')) ?? ApiPlane::User;
        $rawMode = isset($row['ownership_mode']) ? (string) $row['ownership_mode'] : null;

        return [$plane, ApiOwnershipMode::tryFromValue($rawMode), !empty($row['is_system_account'])];
    }

    /**
     * @return list<string>
     */
    private function decodeStringList(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = JsonArrayHelper::decode($raw);

        /** @var list<string> */
        return array_values(array_filter($decoded, 'is_string'));
    }

    private function parseNullablePositiveInt(mixed $raw): ?int
    {
        if ($raw === null || !is_numeric($raw)) {
            return null;
        }
        $val = (int) $raw;

        return $val > 0 ? $val : null;
    }

    private function parseNullableNonEmptyString(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateOwner(array $row): ?ApiKeyOwner
    {
        if (!array_key_exists('owner_row_id', $row) || $row['owner_row_id'] === null) {
            return null;
        }

        $ownerRowId = (int) $row['owner_row_id'];
        if ($ownerRowId <= 0) {
            return null;
        }

        $specialAccess = isset($row['owner_special_access']) ? (int) $row['owner_special_access'] : 1;
        $hasUnscopedRootFlag = !empty($row['owner_is_superuser']);
        $profileId = $hasUnscopedRootFlag ? null : $this->parseNullablePositiveInt($row['owner_profile_id'] ?? null);

        return new ApiKeyOwner(
            id: $ownerRowId,
            username: (string) ($row['owner_username'] ?? ('user_' . $ownerRowId)),
            email: (string) ($row['owner_email'] ?? ''),
            isSuperuser: $hasUnscopedRootFlag,
            isActive: $specialAccess === 1,
            profileId: $profileId,
        );
    }

    private function parseOptionalDate(mixed $raw): ?DateTimeImmutable
    {
        if (empty($raw) || !is_string($raw)) {
            return null;
        }

        try {
            return new DateTimeImmutable($raw);
        } catch (Exception $e) {
            error_log('Invalid API key date format: ' . $e->getMessage());

            return null;
        }
    }
}
