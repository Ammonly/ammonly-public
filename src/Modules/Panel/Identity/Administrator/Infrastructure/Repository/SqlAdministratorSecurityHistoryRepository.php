<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdministratorSecurityHistoryRepositoryInterface;
use App\Modules\Workspace\Desk\Maps\Domain\Model\IpLocationDto;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeolocationServiceInterface;
use PDO;
use Exception;

/**
 * SQL Implementation of Administrator Security History Repository.
 *
 * Queries audit trails, authentication logs, and password reset records
 * with spatial IP enrichment adhering strictly to NIST SP 800-53 AU standards.
 *
 * @package App\Modules\Panel\Identity\Administrator\Infrastructure\Repository
 */
final readonly class SqlAdministratorSecurityHistoryRepository implements
    AdministratorSecurityHistoryRepositoryInterface
{
    private const float DEFAULT_LATITUDE = 52.2297;
    private const float DEFAULT_LONGITUDE = 21.0122;
    /** The login map shows the most recently used addresses only; older ones add no signal. */
    private const int MAX_LOGIN_LOCATIONS = 200;

    public function __construct(
        private PDO $pdo,
        private ?IpGeolocationServiceInterface $ipGeoService = null,
    ) {
    }

    /** {@inheritdoc} */
    public function findAuthHistory(
        int $adminId,
        string $username,
        int $limit = 20,
        int $offset = 0,
        ?int $status = null
    ): array {
        $safeLimit = max(1, min($limit, 100));
        $safeOffset = max(0, $offset);

        $whereClause = 'WHERE ((`user_id` = :admin_id AND `user_type` = :user_type) ' .
            'OR (`login_identifier` = :username AND `user_id` = :admin_id_sec))';
        $params = [
            ':admin_id'     => $adminId,
            ':user_type'    => 'administrator',
            ':username'     => $username,
            ':admin_id_sec' => $adminId,
        ];

        if ($status !== null) {
            $whereClause .= ' AND `status` = :status';
            $params[':status'] = $status;
        }

        $authTable = SqlIdentifierValidator::quote(
            (new TierPrefixResolver())->resolvePrefix() . 'logs_user_auth_records'
        );
        $countSql = "SELECT COUNT(*) FROM {$authTable} {$whereClause}";
        $countStmt = $this->pdo->prepare($countSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $selectSql = "SELECT `id`, `user_id`, `user_type`, `status`, `failure_reason`, " .
            "`login_identifier`, `ip_address`, `user_agent`, `http_protocol`, `created_at` " .
            "FROM {$authTable} {$whereClause} " .
            "ORDER BY `id` DESC LIMIT {$safeLimit} OFFSET {$safeOffset}";

        $stmt = $this->pdo->prepare($selectSql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $geoByIp = $this->resolveGeoBatch(array_map(
            static fn (array $row): string => (string) ($row['ip_address'] ?? ''),
            $rows
        ));
        $items = [];
        foreach ($rows as $row) {
            $geo = $this->resolveGeo($geoByIp[(string) ($row['ip_address'] ?? '')] ?? null);
            $row['city_name'] = $geo['city'];
            $row['country_name'] = $geo['country'];
            $row['country_code'] = $geo['country_code'];
            $items[] = $row;
        }

        return ['items' => $items, 'total' => $total];
    }

    /** {@inheritdoc} */
    public function findPasswordChangeHistory(
        int $adminId,
        int $limit = 20,
        int $offset = 0
    ): array {
        $safeLimit = max(1, min($limit, 100));
        $safeOffset = max(0, $offset);

        $auditTable = SqlIdentifierValidator::quote(
            (new TierPrefixResolver())->resolvePrefix() . 'logs_audit_update_records'
        );
        $countSql = "SELECT COUNT(*) FROM {$auditTable} " .
            "WHERE `module_name` IN ('users', 'system_users') " .
            'AND `record_id` = :admin_id AND `field_key` IN (\'password_hash\', \'password\')';

        $countStmt = $this->pdo->prepare($countSql);
        $countStmt->execute([':admin_id' => $adminId]);
        $total = (int) $countStmt->fetchColumn();

        $userTable = SqlIdentifierValidator::quote($this->resolveUsersTable());
        $selectSql = 'SELECT a.`id`, a.`module_name`, a.`record_id`, a.`field_key`, a.`actor_id`, ' .
            'a.`ip_address`, a.`request_id`, a.`created_at`, ' .
            'u.`username` AS `actor_username`, u.`first_name` AS `actor_first_name`, ' .
            'u.`last_name` AS `actor_last_name` ' .
            "FROM {$auditTable} a " .
            "LEFT JOIN {$userTable} u ON a.`actor_id` = u.`id` " .
            "WHERE a.`module_name` IN ('users', 'system_users') " .
            'AND a.`record_id` = :admin_id AND a.`field_key` IN (\'password_hash\', \'password\') ' .
            "ORDER BY a.`id` DESC LIMIT {$safeLimit} OFFSET {$safeOffset}";

        $stmt = $this->pdo->prepare($selectSql);
        $stmt->execute([':admin_id' => $adminId]);
        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return ['items' => $items, 'total' => $total];
    }

    /** {@inheritdoc} */
    public function findPasswordResetHistory(
        int $adminId,
        int $limit = 20,
        int $offset = 0
    ): array {
        $safeLimit = max(1, min($limit, 100));
        $safeOffset = max(0, $offset);

        $table = SqlIdentifierValidator::quote($this->resolvePasswordResetTable());
        $countSql = "SELECT COUNT(*) FROM {$table} WHERE `user_id` = :admin_id";
        $countStmt = $this->pdo->prepare($countSql);
        $countStmt->execute([':admin_id' => $adminId]);
        $total = (int) $countStmt->fetchColumn();

        $selectSql = "SELECT `id`, `user_id`, `user_type`, `expires_at`, `used_at`, " .
            "`ip_address`, `user_agent`, `special_access`, `created_at`, `updated_at` " .
            "FROM {$table} WHERE `user_id` = :admin_id " .
            "ORDER BY `id` DESC LIMIT {$safeLimit} OFFSET {$safeOffset}";

        $stmt = $this->pdo->prepare($selectSql);
        $stmt->execute([':admin_id' => $adminId]);
        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return ['items' => $items, 'total' => $total];
    }

    /** {@inheritdoc} */
    public function findLoginLocations(int $adminId, string $username): array
    {
        $authTable = SqlIdentifierValidator::quote(
            (new TierPrefixResolver())->resolvePrefix() . 'logs_user_auth_records'
        );
        $sql = 'SELECT `ip_address`, ' .
            'COUNT(*) AS `total_logins`, ' .
            'SUM(CASE WHEN `status` = 1 THEN 1 ELSE 0 END) AS `success_count`, ' .
            'SUM(CASE WHEN `status` = 0 THEN 1 ELSE 0 END) AS `failed_count`, ' .
            'MAX(`created_at`) AS `last_login_at`, ' .
            'MIN(`created_at`) AS `first_login_at` ' .
            "FROM {$authTable} " .
            'WHERE ((`user_id` = :admin_id AND `user_type` = :user_type) ' .
            'OR (`login_identifier` = :username AND `user_id` = :admin_id_sec)) ' .
            'GROUP BY `ip_address` ' .
            'ORDER BY `last_login_at` DESC LIMIT ' . self::MAX_LOGIN_LOCATIONS;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':admin_id'     => $adminId,
            ':user_type'    => 'administrator',
            ':username'     => $username,
            ':admin_id_sec' => $adminId,
        ]);
        /** @var list<array<string, mixed>> $groups */
        $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $geoByIp = $this->resolveGeoBatch(array_map(
            static fn (array $group): string => (string) ($group['ip_address'] ?? ''),
            $groups
        ));
        $locations = [];
        foreach ($groups as $group) {
            $ip = (string) ($group['ip_address'] ?? '');
            $geo = $this->resolveGeo($geoByIp[$ip] ?? null);
            $successCount = (int) ($group['success_count'] ?? 0);
            $failedCount = (int) ($group['failed_count'] ?? 0);

            $markerStatus = match (true) {
                $failedCount === 0 => 'success',
                $successCount === 0 => 'danger',
                default => 'warning',
            };

            $locations[] = [
                'ip_address'    => $ip,
                'total_logins'  => (int) ($group['total_logins'] ?? 0),
                'success_count' => $successCount,
                'failed_count'  => $failedCount,
                'last_login_at' => (string) ($group['last_login_at'] ?? ''),
                'first_login_at'=> (string) ($group['first_login_at'] ?? ''),
                'latitude'      => $geo['lat'],
                'longitude'     => $geo['lon'],
                'city_name'     => $geo['city'],
                'country_name'  => $geo['country'],
                'country_code'  => $geo['country_code'],
                'marker_status' => $markerStatus,
            ];
        }

        return $locations;
    }

    /**
     * Resolves every listed address with one batched geolocation lookup.
     *
     * @param list<string> $ips
     * @return array<string, IpLocationDto>
     */
    private function resolveGeoBatch(array $ips): array
    {
        if ($this->ipGeoService === null || $ips === []) {
            return [];
        }
        try {
            return $this->ipGeoService->resolveBulk($ips);
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    /**
     * @return array{lat: float, lon: float, city: string, country: string, country_code: string}
     */
    private function resolveGeo(?IpLocationDto $loc): array
    {
        if ($loc !== null && $loc->latitude !== null && $loc->longitude !== null) {
            return [
                'lat'          => $loc->latitude,
                'lon'          => $loc->longitude,
                'city'         => $loc->cityName ?? 'Unknown city',
                'country'      => $loc->countryName ?? ($loc->countryCode ?? 'Unknown country'),
                'country_code' => $loc->countryCode ?? '',
            ];
        }

        return [
            'lat'          => self::DEFAULT_LATITUDE,
            'lon'          => self::DEFAULT_LONGITUDE,
            'city'         => 'Local Network / Server',
            'country'      => 'Local Network',
            'country_code' => '',
        ];
    }

    /**
     * Resolves existing table or view name for password reset records.
     *
     * @return string Valid table or view name.
     */
    private function resolvePasswordResetTable(): string
    {
        return (new TierPrefixResolver())->resolvePrefix() . 'mod_user_password_resets_records';
    }

    /**
     * Resolves existing users table name for administrator records.
     *
     * @return string Valid users table name.
     */
    private function resolveUsersTable(): string
    {
        $prefix = (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($prefix) ?? AppTier::from('panel');

        return $tier->usersTable();
    }
}
