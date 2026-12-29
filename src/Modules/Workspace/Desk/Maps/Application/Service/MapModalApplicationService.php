<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeolocationServiceInterface;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapRecordRepositoryInterface;

/**
 * Coordinates record hierarchy lookups, batch map record queries, and auth-log IP geolocation enrichment
 * for map modals.
 */
final readonly class MapModalApplicationService
{
    public function __construct(
        private MapRecordRepositoryInterface $recordRepository,
        private ?IpGeolocationServiceInterface $ipGeoService = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function findRecordWithHierarchy(
        string $module,
        int $id,
        PermissionContext $ctx,
        ?PermissionGuard $guard
    ): array {
        return $this->recordRepository->findRecordWithHierarchy($module, $id, $ctx, $guard);
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function fetchBatchRecords(
        string $module,
        array $ids,
        PermissionContext $ctx,
        ?PermissionGuard $guard
    ): array {
        if ($ids === []) {
            return [];
        }
        if ($module === 'logs_auth') {
            return $this->fetchLogAuthRecords($ids, $ctx, $guard);
        }

        return $this->recordRepository->fetchBatchRecords($module, $ids, $ctx, $guard);
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function fetchLogAuthRecords(array $ids, PermissionContext $ctx, ?PermissionGuard $guard): array
    {
        $rows = $this->recordRepository->fetchAuthLogRows($ids, $ctx, $guard);
        $records = [];
        $ipMemo = [];
        foreach ($rows as $row) {
            $ip = (string) ($row['ip_address'] ?? '');
            if (!array_key_exists($ip, $ipMemo)) {
                $ipMemo[$ip] = $this->ipGeoService?->resolveIp($ip);
            }
            $loc = $ipMemo[$ip];
            if ($loc === null) {
                continue;
            }

            $isSuccess = (int) ($row['status'] ?? 0) === 1;
            $userLabel = trim((string) ($row['login_identifier'] ?? ''));
            if ($userLabel === '') {
                $userLabel = !empty($row['user_id']) ? 'User #' . $row['user_id'] : 'Unknown User';
            }

            $records[] = [
                'id'                => (int) $row['id'],
                'name'              => "{$userLabel} ({$ip})",
                'address_street'    => $isSuccess ? 'Successful login' : 'Authorization failed',
                'address_city'      => $loc->cityName ?? '',
                'address_country'   => $loc->countryName ?? ($loc->countryCode ?? ''),
                'address_latitude'  => $loc->latitude,
                'address_longitude' => $loc->longitude,
                'is_success'        => $isSuccess,
                'marker_color'      => $isSuccess ? 'success' : 'danger',
                'marker_type'       => 'auth_log',
                'created_at'        => (string) ($row['created_at'] ?? ''),
                'user_agent'        => (string) ($row['user_agent'] ?? ''),
            ];
        }

        return $records;
    }
}
