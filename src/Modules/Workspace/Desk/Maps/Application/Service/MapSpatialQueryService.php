<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeolocationServiceInterface;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapSpatialRecordRepositoryInterface;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Repository\SqlMapSpatialRecordRepository;
use PDO;

/**
 * Spatial and geolocation database queries for Map markers and hierarchy trees with CBAC/BOLA guards.
 *
 * @package App\Modules\Workspace\Desk\Maps\Application\Service
 */
final readonly class MapSpatialQueryService
{
    private const string MODULE_CONTACTS = 'contacts';
    private const string COL_SPECIAL_ACCESS = 'special_access';

    private SecurityFilterClauseBuilder $securityFilterBuilder;
    private MapSpatialRecordRepositoryInterface $spatialRepository;

    public function __construct(
        private ?PDO $pdo = null,
        private ?IpGeolocationServiceInterface $ipGeoService = null,
        private ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
        ?MapSpatialRecordRepositoryInterface $spatialRepository = null,
    ) {
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
        $this->spatialRepository = $spatialRepository
            ?? new SqlMapSpatialRecordRepository($this->pdo);
    }

    public static function fromSource(
        ?self $service,
        mixed $db,
        ?IpGeolocationServiceInterface $ipGeoService,
        ?PermissionGuard $guard,
    ): self {
        return $service ?? new self($db instanceof PDO ? $db : null, $ipGeoService, $guard);
    }

    /** @return array<string, mixed>|null */
    public function findNearbyRecords(
        float $lat, float $lon, float $radiusKm, string $module, int $limit = 50,
        ?PermissionContext $context = null, ?PermissionGuard $guard = null,
    ): ?array {
        $canonical = MapAccessGuardHelper::normalizeModuleName($module);
        $hasDb = $this->pdo !== null || $this->spatialRepository->isAvailable();
        $table = $hasDb ? MapAccessGuardHelper::resolveSpatialTable($canonical, $context) : null;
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
        $scopeSql = $this->pdo !== null
            ? MapAccessGuardHelper::buildRecordScopeSql(
                $this->pdo, $this->securityFilterBuilder, $table, $canonical, $context, $activeGuard, $params
            )
            : '';
        $hasSpecialAccess = $this->pdo === null
            || MapAccessGuardHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS);
        $ownerCols = $this->pdo !== null
            ? MapAccessGuardHelper::resolveExtraOwnershipSelect($this->pdo, $table, $context !== null)
            : ['inner' => '', 'sub' => ''];
        $isPerson = $canonical === self::MODULE_CONTACTS;

        $rows = $this->spatialRepository->fetchNearbyCandidateRows(
            $table,
            $isPerson,
            $hasSpecialAccess,
            $ownerCols,
            $scopeSql,
            $params,
            $limit
        );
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
        if ($this->pdo === null && !$this->spatialRepository->isAvailable()) {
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
        $hasDb = $this->pdo !== null || $this->spatialRepository->isAvailable();
        $table = ($hasDb && $id > 0) ? MapAccessGuardHelper::resolveSpatialTable($canonical, $context) : null;
        $activeGuard = MapAccessGuardHelper::resolveGuard($guard ?? $this->permissionGuard, $this->pdo);
        if (
            $table === null
            || $activeGuard === null
            || !MapAccessGuardHelper::canViewModule($activeGuard, $context, $module)
        ) {
            return null;
        }

        $hasSpecialAccess = $this->pdo === null
            || MapAccessGuardHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS);
        $rootParams = [':id' => $id];
        $rootScope = $this->pdo !== null
            ? MapAccessGuardHelper::buildRecordScopeSql(
                $this->pdo, $this->securityFilterBuilder, $table, $canonical, $context, $activeGuard, $rootParams
            )
            : '';
        $ownerCols = $this->pdo !== null
            ? MapAccessGuardHelper::resolveExtraOwnershipSelect($this->pdo, $table, $context !== null)
            : ['inner' => '', 'sub' => ''];

        $curr = $this->spatialRepository->fetchHierarchyRootRow(
            $table,
            $hasSpecialAccess,
            $ownerCols,
            $rootScope,
            $rootParams
        );
        if ($curr === null || !MapAccessGuardHelper::isRowAuthorized($curr, $canonical, $context, $activeGuard)) {
            return ['module' => $module, 'root_id' => $id, 'hierarchy' => []];
        }

        $rootId = !empty($curr['parent_id']) ? (int) $curr['parent_id'] : $id;
        $isPerson = $canonical === self::MODULE_CONTACTS;
        $hParams = [':root_id' => $rootId, ':parent_id' => $rootId];
        $hScope = $this->pdo !== null
            ? MapAccessGuardHelper::buildRecordScopeSql(
                $this->pdo, $this->securityFilterBuilder, $table, $canonical, $context, $activeGuard, $hParams
            )
            : '';

        $fetchedRows = $this->spatialRepository->fetchHierarchyMemberRows(
            $table,
            $isPerson,
            $hasSpecialAccess,
            $ownerCols,
            $hScope,
            $hParams
        );
        $records = $this->filterAndFormatRows($fetchedRows, $canonical, $isPerson, $context, $activeGuard);

        return ['module' => $module, 'root_id' => $rootId, 'hierarchy' => $records];
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function fetchLogAuthPoints(array $ids): array
    {
        if ($this->pdo === null && !$this->spatialRepository->isAvailable()) {
            return [];
        }
        $authLogTable = AppTier::panel()->logsTable('user_auth');
        $rows = $this->spatialRepository->fetchAuthLogRows($authLogTable, $ids);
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
     * @param array<string, \App\Modules\Workspace\Desk\Maps\Domain\Model\IpLocationDto|null> $ipMemo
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
        if ($this->pdo === null && !$this->spatialRepository->isAvailable()) {
            return [];
        }
        $isPerson = $module === self::MODULE_CONTACTS;
        $ownerCols = $this->pdo !== null
            ? MapAccessGuardHelper::resolveExtraOwnershipSelect($this->pdo, $table, $context !== null)
            : ['inner' => '', 'sub' => ''];
        $hasSpecialAccess = $this->pdo === null
            || MapAccessGuardHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS);
        $params = [];
        $scopeSql = $this->pdo !== null
            ? MapAccessGuardHelper::buildRecordScopeSql(
                $this->pdo, $this->securityFilterBuilder, $table, $module, $context, $guard, $params
            )
            : '';

        $rows = $this->spatialRepository->fetchStandardModuleRows(
            $table,
            $isPerson,
            $hasSpecialAccess,
            $ownerCols,
            $scopeSql,
            $ids,
            $params
        );

        return $this->filterAndFormatRows($rows, $module, $isPerson, $context, $guard);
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
