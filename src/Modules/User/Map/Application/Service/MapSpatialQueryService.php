<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Map\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Map\Domain\Repository\IpGeolocationServiceInterface;
use PDO;

/**
 * Spatial and geolocation database queries for Map markers and hierarchy trees with CBAC/BOLA guards.
 *
 * @package App\Modules\Map\Application\Service
 */
final readonly class MapSpatialQueryService
{
    private const string MODULE_CONTACTS = 'contacts';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string SQL_ADDRESS_FIELDS = '`r`.`address_postal_code`, `r`.`address_city`, `r`.`address_country`, ';
    private const string SQL_PERSON_NAME_COLS = '`r`.`first_name`, `r`.`last_name`';
    private const string SQL_ORG_NAME_COL = '`r`.`name`';

    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        private ?PDO $pdo = null,
        private ?IpGeolocationServiceInterface $ipGeoService = null,
        private ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
    }

    /** @return array<string, mixed>|null */
    public function findNearbyRecords(
        float $lat, float $lon, float $radiusKm, string $module, int $limit = 50,
        ?PermissionContext $context = null, ?PermissionGuard $guard = null,
    ): ?array {
        $canonical = MapAccessGuardHelper::normalizeModuleName($module);
        $table = $this->pdo !== null ? MapAccessGuardHelper::resolveSpatialTable($canonical, $context) : null;
        $activeGuard = MapAccessGuardHelper::resolveGuard($guard ?? $this->permissionGuard, $this->pdo);
        $canView = $activeGuard !== null && MapAccessGuardHelper::canViewModule($activeGuard, $context, $module);
        if ($table === null || $activeGuard === null || !$canView) {
            return null;
        }

        $latDelta = $radiusKm / 111.0;
        $lonDelta = $radiusKm / (111.0 * max(0.1, cos(deg2rad($lat))));
        $params = [
            ':lat1' => $lat, ':lat2' => $lat, ':lon' => $lon,
            ':min_lat' => $lat - $latDelta, ':max_lat' => $lat + $latDelta,
            ':min_lon' => $lon - $lonDelta, ':max_lon' => $lon + $lonDelta, ':radius' => $radiusKm,
        ];
        $scopeSql = MapAccessGuardHelper::buildRecordScopeSql(
            $this->pdo, $this->securityFilterBuilder, $table, $canonical, $context, $activeGuard, $params
        );
        $specialSql = MapAccessGuardHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS)
            ? ' AND `r`.`special_access` = 1'
            : '';
        $ownerCols = MapAccessGuardHelper::resolveExtraOwnershipSelect($this->pdo, $table, $context !== null);
        $isPerson = $canonical === self::MODULE_CONTACTS;
        $selectName = $isPerson ? self::SQL_PERSON_NAME_COLS : self::SQL_ORG_NAME_COL;
        $subName = $isPerson ? 'sub.first_name, sub.last_name' : 'sub.name';
        $subCols = "sub.id, {$subName}, sub.address_street, sub.address_building_number, "
            . 'sub.address_postal_code, sub.address_city, sub.address_country, sub.address_latitude, '
            . 'sub.address_longitude, sub.distance_km' . $ownerCols['sub'];

        $safeLimit = max(1, min($limit, 200));
        $sql = "SELECT {$subCols} FROM (SELECT `r`.`id`, {$selectName}, `r`.`address_street`, "
            . '`r`.`address_building_number`, ' . self::SQL_ADDRESS_FIELDS
            . '`r`.`address_latitude`, `r`.`address_longitude`, (6371 * acos(least(1.0, greatest(-1.0, '
            . 'cos(radians(:lat1)) * cos(radians(`r`.`address_latitude`)) * '
            . 'cos(radians(`r`.`address_longitude`) - radians(:lon)) + '
            . 'sin(radians(:lat2)) * sin(radians(`r`.`address_latitude`)))))) AS distance_km'
            . "{$ownerCols['inner']} FROM `{$table}` AS `r` "
            . "WHERE `r`.`address_latitude` IS NOT NULL AND `r`.`address_longitude` IS NOT NULL{$specialSql} "
            . 'AND `r`.`address_latitude` BETWEEN :min_lat AND :max_lat '
            . "AND `r`.`address_longitude` BETWEEN :min_lon AND :max_lon{$scopeSql}"
            . ") AS sub WHERE distance_km <= :radius ORDER BY distance_km ASC LIMIT {$safeLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $records = $this->filterAndFormatRows($rows, $canonical, $isPerson, $context, $activeGuard);

        return [
            'module' => $module, 'origin' => ['latitude' => $lat, 'longitude' => $lon],
            'radius_km' => $radiusKm, 'count' => count($records), 'records' => $records,
        ];
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>|null
     */
    public function fetchModulePoints(
        string $module,
        array $ids = [],
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): ?array {
        if ($this->pdo === null) {
            return null;
        }
        $activeGuard = MapAccessGuardHelper::resolveGuard($guard ?? $this->permissionGuard, $this->pdo);
        if ($module === 'logs_auth') {
            return MapAccessGuardHelper::isAuthLogAllowed($context, $activeGuard)
                ? $this->fetchLogAuthPoints($ids)
                : [];
        }

        return $this->fetchSpatialModulePoints($module, $ids, $context, $activeGuard);
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>|null
     */
    private function fetchSpatialModulePoints(
        string $module,
        array $ids,
        ?PermissionContext $context,
        ?PermissionGuard $activeGuard
    ): ?array {
        $canonical = MapAccessGuardHelper::normalizeModuleName($module);
        $table = MapAccessGuardHelper::resolveSpatialTable($canonical, $context);
        if ($table === null || $activeGuard === null) {
            return null;
        }

        return !MapAccessGuardHelper::canViewModule($activeGuard, $context, $module)
            ? []
            : $this->fetchStandardModulePoints($table, $canonical, $ids, $context, $activeGuard);
    }

    /** @return array<string, mixed>|null */
    public function fetchHierarchyPoints(
        string $module,
        int $id,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): ?array {
        $canonical = MapAccessGuardHelper::normalizeModuleName($module);
        $table = ($this->pdo !== null && $id > 0)
            ? MapAccessGuardHelper::resolveSpatialTable($canonical, $context)
            : null;
        $activeGuard = MapAccessGuardHelper::resolveGuard($guard ?? $this->permissionGuard, $this->pdo);
        if (
            $table === null
            || $activeGuard === null
            || !MapAccessGuardHelper::canViewModule($activeGuard, $context, $module)
        ) {
            return null;
        }

        $specialSql = MapAccessGuardHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS)
            ? ' AND `r`.`special_access` = 1'
            : '';
        $rootParams = [':id' => $id];
        $rootScope = MapAccessGuardHelper::buildRecordScopeSql(
            $this->pdo,
            $this->securityFilterBuilder,
            $table,
            $canonical,
            $context,
            $activeGuard,
            $rootParams
        );
        $ownerCols = MapAccessGuardHelper::resolveExtraOwnershipSelect($this->pdo, $table, $context !== null);

        $rootStmt = $this->pdo->prepare(
            "SELECT `r`.`id`, `r`.`parent_id`{$ownerCols['inner']} FROM `{$table}` AS `r` "
            . "WHERE `r`.`id` = :id{$specialSql}{$rootScope} LIMIT 1"
        );
        $rootStmt->execute($rootParams);
        $curr = $rootStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($curr) || !MapAccessGuardHelper::isRowAuthorized($curr, $canonical, $context, $activeGuard)) {
            return ['module' => $module, 'root_id' => $id, 'hierarchy' => []];
        }

        $rootId = !empty($curr['parent_id']) ? (int) $curr['parent_id'] : $id;
        $isPerson = $canonical === self::MODULE_CONTACTS;
        $nameExpr = $isPerson ? self::SQL_PERSON_NAME_COLS : self::SQL_ORG_NAME_COL;
        $columns = "`r`.`id`, {$nameExpr}, `r`.`address_street`, `r`.`address_building_number`, "
            . self::SQL_ADDRESS_FIELDS . "`r`.`address_latitude`, `r`.`address_longitude`, `r`.`parent_id`"
            . $ownerCols['inner'];

        $hParams = [':root_id' => $rootId, ':parent_id' => $rootId];
        $hScope = MapAccessGuardHelper::buildRecordScopeSql(
            $this->pdo,
            $this->securityFilterBuilder,
            $table,
            $canonical,
            $context,
            $activeGuard,
            $hParams
        );
        $stmt = $this->pdo->prepare(
            "SELECT {$columns} FROM `{$table}` AS `r` "
            . "WHERE (`r`.`id` = :root_id OR `r`.`parent_id` = :parent_id){$specialSql}{$hScope} LIMIT 200"
        );
        $stmt->execute($hParams);
        $fetchedRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $records = $this->filterAndFormatRows($fetchedRows, $canonical, $isPerson, $context, $activeGuard);

        return ['module' => $module, 'root_id' => $rootId, 'hierarchy' => $records];
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function fetchLogAuthPoints(array $ids): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $cols = '`id`, `user_id`, `status`, `failure_reason`, '
            . '`login_identifier`, `ip_address`, `user_agent`, `created_at`';
        $params = [];
        $inSql = $this->buildIdInPlaceholders($ids, $params);
        $authLogTable = AppTier::panel()->logsTable('user_auth');
        $sql = $inSql !== ''
            ? "SELECT {$cols} FROM `{$authLogTable}` WHERE `id` IN ({$inSql})"
            : "SELECT {$cols} FROM `{$authLogTable}` ORDER BY `id` DESC LIMIT 100";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $ips = array_values(array_unique(array_filter(array_map(
            static fn(array $r): string => trim((string) ($r['ip_address'] ?? '')),
            $rows
        ))));
        $ipMemo = ($this->ipGeoService !== null && $ips !== []) ? $this->ipGeoService->resolveBulk($ips) : [];

        $points = [];
        foreach ($rows as $row) {
            $point = $this->mapAuthLogRowToPoint($row, $ipMemo);
            if ($point !== null) {
                $points[] = $point;
            }
        }

        return $points;
    }

    /**
     * @param array<string, mixed>                                          $row
     * @param array<string, \App\Modules\Map\Domain\Model\IpLocationDto|null> $ipMemo
     */
    private function mapAuthLogRowToPoint(array $row, array &$ipMemo): ?array
    {
        $ip = (string) ($row['ip_address'] ?? '');
        if (!array_key_exists($ip, $ipMemo)) {
            $ipMemo[$ip] = $this->ipGeoService?->resolveIp($ip);
        }
        $loc = $ipMemo[$ip];
        if ($loc === null) {
            return null;
        }
        $isSuccess = (int) ($row['status'] ?? 0) === 1;
        $userLabel = trim((string) ($row['login_identifier'] ?? ''));
        if ($userLabel === '') {
            $userLabel = !empty($row['user_id']) ? 'User #' . $row['user_id'] : 'Unknown User';
        }
        $cityStr = $loc->cityName ?? '';
        $countryStr = $loc->countryName ?? ($loc->countryCode ?? '');
        $address = trim("{$cityStr}, {$countryStr}", ' ,');

        return [
            'id' => (int) $row['id'], 'name' => "{$userLabel} ({$ip})",
            'address_street' => $isSuccess ? 'Successful login' : 'Authorization failed',
            'address_city' => $cityStr, 'address_country' => $countryStr,
            'address_latitude' => $loc->latitude, 'address_longitude' => $loc->longitude,
            'is_success' => $isSuccess, 'marker_color' => $isSuccess ? 'success' : 'danger',
            'marker_type' => 'auth_log', 'created_at' => (string) ($row['created_at'] ?? ''),
            'user_agent' => (string) ($row['user_agent'] ?? ''),
            'display_address' => $address !== '' ? $address : $ip,
        ];
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function fetchStandardModulePoints(
        string $table,
        string $module,
        array $ids,
        ?PermissionContext $context,
        PermissionGuard $guard
    ): array {
        if ($this->pdo === null) {
            return [];
        }
        $isPerson = $module === self::MODULE_CONTACTS;
        $selectName = $isPerson ? self::SQL_PERSON_NAME_COLS : self::SQL_ORG_NAME_COL;
        $ownerCols = MapAccessGuardHelper::resolveExtraOwnershipSelect($this->pdo, $table, $context !== null);
        $columns = "`r`.`id`, {$selectName}, `r`.`address_street`, `r`.`address_building_number`, "
            . self::SQL_ADDRESS_FIELDS . "`r`.`address_latitude`, `r`.`address_longitude`, `r`.`parent_id`"
            . $ownerCols['inner'];
        $specialSql = MapAccessGuardHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS)
            ? '`r`.`special_access` = 1'
            : '1 = 1';
        $params = [];
        $scopeSql = MapAccessGuardHelper::buildRecordScopeSql(
            $this->pdo,
            $this->securityFilterBuilder,
            $table,
            $module,
            $context,
            $guard,
            $params
        );
        $inSql = $this->buildIdInPlaceholders($ids, $params);
        $sql = $inSql !== ''
            ? "SELECT {$columns} FROM `{$table}` AS `r` WHERE `r`.`id` IN ({$inSql}) AND {$specialSql}{$scopeSql}"
            : "SELECT {$columns} FROM `{$table}` AS `r` WHERE {$specialSql}{$scopeSql} LIMIT 200";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $this->filterAndFormatRows($stmt->fetchAll(PDO::FETCH_ASSOC), $module, $isPerson, $context, $guard);
    }

    /**
     * @param array<int, int> $ids
     * @param array<string, mixed> $params
     */
    private function buildIdInPlaceholders(array $ids, array &$params): string
    {
        if ($ids === []) {
            return '';
        }
        $placeholders = [];
        foreach (array_slice(array_values($ids), 0, 200) as $idx => $rawId) {
            $key = ':id_' . $idx;
            $placeholders[] = $key;
            $params[$key] = (int) $rawId;
        }

        return implode(', ', $placeholders);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterAndFormatRows(
        array $rows,
        string $module,
        bool $isPerson,
        ?PermissionContext $context,
        PermissionGuard $guard
    ): array {
        $records = [];
        foreach ($rows as $record) {
            if (!MapAccessGuardHelper::isRowAuthorized($record, $module, $context, $guard)) {
                continue;
            }
            if ($isPerson) {
                $record['name'] = trim(
                    trim((string) ($record['first_name'] ?? '')) . ' ' . trim((string) ($record['last_name'] ?? ''))
                );
            }
            $records[] = $record;
        }

        return $records;
    }
}
