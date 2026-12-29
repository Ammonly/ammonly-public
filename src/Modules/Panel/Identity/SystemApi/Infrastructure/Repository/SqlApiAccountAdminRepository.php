<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\SystemApi\Domain\Repository\ApiAccountAdminRepositoryInterface;
use PDO;
use PDOException;

/**
 * Tier-scoped SQL repository managing `{prefix}core_api_key_records` for the Panel `system_api` module.
 */
final readonly class SqlApiAccountAdminRepository implements ApiAccountAdminRepositoryInterface
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    public function isTierUserSuperuser(int $tierId, int $userId): bool
    {
        if ($userId <= 0) {
            return true;
        }
        $prefix = $this->resolvePrefix($tierId);
        $usersTable = $prefix . 'mod_users_records';

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `is_superuser` FROM `{$usersTable}` WHERE `id` = :uid LIMIT 1"
            );
            $stmt->execute(['uid' => $userId]);
            $val = $stmt->fetchColumn();
            $stmt->closeCursor();

            return $val === false || !empty($val);
        } catch (PDOException $e) {
            error_log('[SqlApiAccountAdminRepository] isTierUserSuperuser fail-closed: ' . $e->getMessage());

            return true;
        }
    }

    public function findById(int $tierId, int $accountId): ?array
    {
        $table = $this->resolvePrefix($tierId) . 'core_api_key_records';
        $secretSelect = $this->hasSecretHashColumn($table)
            ? '(`secret_hash` IS NOT NULL AND `secret_hash` <> \'\') AS `has_client_secret`'
            : '0 AS `has_client_secret`';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `name`, `api_plane`, `bound_user_id`, `profile_id`, `access_id`, `ownership_mode`,
                    `key_prefix`, {$secretSelect},
                    `mtls_fingerprint`, `allowed_ips_json`, `scopes`, `rate_limit`,
                    `max_records_per_hour`, `expires_at`, `last_used_at`, `is_system_account`, `is_active`,
                    `description`, `special_access`, `tier_id`, `owner`, `created_by`, `created_at`, `updated_at`
             FROM `{$table}`
             WHERE `id` = :id
             LIMIT 1"
        );
        $stmt->execute(['id' => $accountId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    public function listByTier(int $tierId): array
    {
        $table = $this->resolvePrefix($tierId) . 'core_api_key_records';
        $secretSelect = $this->hasSecretHashColumn($table)
            ? '(`secret_hash` IS NOT NULL AND `secret_hash` <> \'\') AS `has_client_secret`'
            : '0 AS `has_client_secret`';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `name`, `api_plane`, `bound_user_id`, `profile_id`, `access_id`, `ownership_mode`,
                    `key_prefix`, {$secretSelect},
                    `mtls_fingerprint`, `allowed_ips_json`, `rate_limit`, `max_records_per_hour`,
                    `expires_at`, `last_used_at`, `is_system_account`, `is_active`, `special_access`, `tier_id`
             FROM `{$table}`
             WHERE `special_access` IN (0, 1, 2)
             ORDER BY `is_system_account` DESC, `id` ASC"
        );
        $stmt->execute([]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    private function hasSecretHashColumn(string $table): bool
    {
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return true;
        }
        try {
            $stmt = $this->pdo->query("PRAGMA table_info(`{$table}`)");
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            return array_any(
                $rows,
                static fn(mixed $r): bool => is_array($r) && ($r['name'] ?? '') === 'secret_hash'
            );
        } catch (PDOException $e) {
            error_log('[SqlApiAccountAdminRepository] column probe notice: ' . $e->getMessage());

            return false;
        }
    }

    public function listBindingOptions(int $tierId): array
    {
        $pfx = $this->resolvePrefix($tierId);

        return [
            'users'    => $this->queryRows(
                "SELECT `id`, `username` AS `label`, `email` FROM `{$pfx}mod_users_records` "
                . 'WHERE `is_superuser` = 0 AND `special_access` IN (0, 1) ORDER BY `id` ASC LIMIT 200'
            ),
            'profiles' => $this->queryRows(
                "SELECT `id`, `name` AS `label` FROM `{$pfx}mod_profiles_records` "
                . 'WHERE `special_access` IN (0, 1) ORDER BY `id` ASC LIMIT 100'
            ),
            'access'   => $this->queryRows(
                "SELECT `id`, `name` AS `label` FROM `{$pfx}mod_access_records` "
                . 'WHERE `special_access` IN (0, 1) ORDER BY `id` ASC LIMIT 100'
            ),
        ];
    }

    public function listAccountLogs(int $tierId, int $accountId, int $limit = 25): array
    {
        $table = $this->resolvePrefix($tierId) . 'logs_api_requests_records';
        $safeLimit = max(1, min(100, $limit));

        return $this->queryRows(
            "SELECT `id`, `request_id`, `http_method`, `request_uri`, `status_code`, "
            . "`duration_ms`, `ip_address`, `api_plane`, `method_code`, `decision`, `created_at` "
            . "FROM `{$table}` WHERE `api_key_id` = :aid ORDER BY `id` DESC LIMIT {$safeLimit}",
            [':aid' => $accountId]
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function queryRows(string $sql, array $params = []): array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (PDOException $e) {
            error_log('[SqlApiAccountAdminRepository] query notice: ' . $e->getMessage());

            return [];
        }
    }

    public function insert(int $tierId, array $attributes): int
    {
        $table = $this->resolvePrefix($tierId) . 'core_api_key_records';
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$table}`
             (`name`, `api_plane`, `bound_user_id`, `profile_id`, `access_id`, `ownership_mode`,
              `key_prefix`, `key_hash`, `secret_hash`, `mtls_fingerprint`, `allowed_ips_json`, `scopes`,
              `rate_limit`, `max_records_per_hour`, `expires_at`, `is_system_account`, `is_active`,
              `description`, `special_access`, `tier_id`, `created_by`, `owner`)
             VALUES
             (:name, :plane, :bound_uid, :prof_id, :acc_id, :own_mode,
              :pfx, :khash, :shash, :mtls, :ips, :scopes,
              :rlimit, :max_rec, :exp_at, :is_sys, :active,
              :descr, :saccess, :tid, :cby, :own)"
        );
        $stmt->execute([
            'name'      => (string) $attributes['name'],
            'plane'     => (string) $attributes['api_plane'],
            'bound_uid' => $attributes['bound_user_id'],
            'prof_id'   => $attributes['profile_id'],
            'acc_id'    => $attributes['access_id'],
            'own_mode'  => (string) $attributes['ownership_mode'],
            'pfx'       => (string) $attributes['key_prefix'],
            'khash'     => (string) $attributes['key_hash'],
            'shash'     => $attributes['secret_hash'],
            'mtls'      => $attributes['mtls_fingerprint'],
            'ips'       => $attributes['allowed_ips_json'],
            'scopes'    => (string) $attributes['scopes'],
            'rlimit'    => (int) $attributes['rate_limit'],
            'max_rec'   => (int) $attributes['max_records_per_hour'],
            'exp_at'    => $attributes['expires_at'],
            'is_sys'    => !empty($attributes['is_system_account']) ? 1 : 0,
            'active'    => !empty($attributes['is_active']) ? 1 : 0,
            'descr'     => $attributes['description'],
            'saccess'   => (int) ($attributes['special_access'] ?? 1),
            'tid'       => $tierId,
            'cby'       => (int) ($attributes['created_by'] ?? 1),
            'own'       => (int) ($attributes['owner'] ?? 1),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function updateBindings(int $tierId, int $accountId, array $attributes): void
    {
        $table = $this->resolvePrefix($tierId) . 'core_api_key_records';
        $stmt = $this->pdo->prepare(
            "UPDATE `{$table}`
             SET `name` = :name,
                 `bound_user_id` = :bound_uid,
                 `profile_id` = :prof_id,
                 `access_id` = :acc_id,
                 `ownership_mode` = :own_mode,
                 `mtls_fingerprint` = :mtls,
                 `allowed_ips_json` = :ips,
                 `scopes` = :scopes,
                 `rate_limit` = :rlimit,
                 `max_records_per_hour` = :max_rec,
                 `expires_at` = :exp_at,
                 `description` = :descr,
                 `special_access` = :saccess,
                 `is_active` = :active
             WHERE `id` = :id"
        );
        $specialAccess = (int) ($attributes['special_access'] ?? 1);
        $stmt->execute([
            'id'        => $accountId,
            'name'      => (string) $attributes['name'],
            'bound_uid' => $attributes['bound_user_id'],
            'prof_id'   => $attributes['profile_id'],
            'acc_id'    => $attributes['access_id'],
            'own_mode'  => (string) $attributes['ownership_mode'],
            'mtls'      => $attributes['mtls_fingerprint'],
            'ips'       => $attributes['allowed_ips_json'],
            'scopes'    => (string) $attributes['scopes'],
            'rlimit'    => (int) $attributes['rate_limit'],
            'max_rec'   => (int) $attributes['max_records_per_hour'],
            'exp_at'    => $attributes['expires_at'],
            'descr'     => $attributes['description'],
            'saccess'   => $specialAccess,
            'active'    => $specialAccess === 1 ? 1 : 0,
        ]);
    }

    public function updateCredentials(
        int $tierId,
        int $accountId,
        string $keyPrefix,
        string $keyHash,
        ?string $secretHash,
        bool $preserveExistingSecret = false,
    ): void {
        $table = $this->resolvePrefix($tierId) . 'core_api_key_records';
        if ($preserveExistingSecret) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$table}` SET `key_prefix` = :pfx, `key_hash` = :khash WHERE `id` = :id"
            );
            $stmt->execute(['id' => $accountId, 'pfx' => $keyPrefix, 'khash' => $keyHash]);

            return;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$table}`
             SET `key_prefix` = :pfx, `key_hash` = :khash, `secret_hash` = :shash
             WHERE `id` = :id"
        );
        $stmt->execute([
            'id'    => $accountId,
            'pfx'   => $keyPrefix,
            'khash' => $keyHash,
            'shash' => $secretHash,
        ]);
    }

    private function resolvePrefix(int $tierId): string
    {
        $tier = AppTier::tryFromTierId($tierId) ?? AppTier::from('panel');

        return SqlIdentifierValidator::assertIdentifier($tier->prefix());
    }
}
