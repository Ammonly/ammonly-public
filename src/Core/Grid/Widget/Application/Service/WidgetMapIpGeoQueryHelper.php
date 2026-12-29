<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Domain\Repository\WidgetMapQueryRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetMapQueryRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Executes IP-to-GeoIP map point queries joining `{prefix}core_ip_geo_cache` with full CBAC and filter parity.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetMapIpGeoQueryHelper
{
    private WidgetMapQueryRepositoryInterface $mapRepository;

    public function __construct(
        PDO|WidgetMapQueryRepositoryInterface $pdo,
        private WidgetMapPointFormatter    $formatter,
        private WidgetMapSecuritySqlBuilder $securitySqlBuilder,
    ) {
        $this->mapRepository = $pdo instanceof WidgetMapQueryRepositoryInterface
            ? $pdo
            : new SqlWidgetMapQueryRepository($pdo);
    }

    /**
     * Extracts sanitized non-empty column filter map from widget parameters.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    public static function extractColumnFilters(array $params): array
    {
        $raw = $params['column_filters'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return [];
        }

        $filters = [];
        foreach ($raw as $key => $val) {
            if (!is_string($key) || $key === '' || str_starts_with($key, '_')) {
                continue;
            }
            if (is_string($val) || is_numeric($val)) {
                $trimmed = trim((string) $val);
                if ($trimmed !== '') {
                    $filters[$key] = $trimmed;
                }
            }
        }

        return $filters;
    }

    /**
     * Queries geographic coordinates by joining module `ip_address` against `{prefix}core_ip_geo_cache`.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    public function queryIpGeoPoints(
        ModuleMetadata        $module,
        array                 $fields,
        array                 $params,
        PermissionContext     $context,
        PermissionGuard       $guard,
        WidgetMapQueryService $queryService,
        int                   $limit,
    ): array {
        if (!$guard->canField($context, $module->name, WidgetMapSourceResolver::FIELD_IP, 'read')) {
            return $this->formatter->buildEmptyMapResult($module->name);
        }

        $geoTable = $this->resolveTierIpGeoCacheTable($module);
        if (!$this->mapRepository->hasTableColumn($geoTable, 'latitude')) {
            return $this->formatter->buildEmptyMapResult($module->name);
        }

        $alias = $module->tableAlias !== '' ? $module->tableAlias : 'main';
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safeAlias = SqlIdentifierValidator::quote($alias);
        $safeGeoTable = SqlIdentifierValidator::quote($geoTable);
        $titleExpr = $this->resolveIpGeoTitleExpression($alias, $fields, $params, $queryService);
        $routeUrl = $module->routeUrl !== '' ? $module->routeUrl : ('/' . str_replace('_', '-', $module->name));

        $sql = "SELECT {$safeAlias}.`id` AS `id`,
                       `geo`.`latitude` AS `latitude`,
                       `geo`.`longitude` AS `longitude`,
                       '' AS `street`,
                       '' AS `building_number`,
                       '' AS `postal_code`,
                       COALESCE(`geo`.`city_name`, '') AS `city`,
                       COALESCE(`geo`.`country_name`, `geo`.`country_code`, '') AS `country`,
                       {$titleExpr} AS `title`
                FROM {$safeTable} AS {$safeAlias}
                INNER JOIN {$safeGeoTable} AS `geo` ON `geo`.`ip_address` = {$safeAlias}.`ip_address`
                WHERE `geo`.`latitude` IS NOT NULL
                  AND `geo`.`latitude` != 0
                  AND `geo`.`longitude` IS NOT NULL
                  AND `geo`.`longitude` != 0";

        $bindings = [];
        $sql .= $queryService->buildFilterConditions($module, $fields, $params, $context, $bindings);
        $sql .= $this->securitySqlBuilder->buildDirectTableGuardsSql($module, $safeAlias, $context, $guard, $bindings);
        $sql .= " ORDER BY {$safeAlias}.`id` DESC LIMIT :query_limit";

        $rows = $this->mapRepository->executeMapPointQuery($sql, $bindings, $limit);

        return $this->formatter->formatMapPoints($rows, $module->name, $routeUrl, $params);
    }

    private function resolveTierIpGeoCacheTable(ModuleMetadata $module): string
    {
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($module->tableName)))
            ?? (new TierPrefixResolver())->resolvePrefix();

        return $prefix . 'core_ip_geo_cache';
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     */
    private function resolveIpGeoTitleExpression(
        string $alias,
        array $fields,
        array $params,
        WidgetMapQueryService $queryService,
    ): string {
        $custom = $queryService->findTitleColumn($fields, $params);
        if ($custom !== null) {
            $safeAlias = SqlIdentifierValidator::quote($alias);
            $safeCol = SqlIdentifierValidator::quote($custom);

            return "COALESCE({$safeAlias}.{$safeCol}, '')";
        }

        $safeAlias = SqlIdentifierValidator::quote($alias);
        $fieldKeys = array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $fields);
        foreach (['login_identifier', 'request_path', 'route_pattern', 'ip_address'] as $candidate) {
            if (in_array($candidate, $fieldKeys, true)) {
                $safeCol = SqlIdentifierValidator::quote($candidate);

                return "COALESCE(NULLIF({$safeAlias}.{$safeCol}, ''), "
                    . "{$safeAlias}.`ip_address`, CONCAT('#', {$safeAlias}.`id`))";
            }
        }

        return $queryService->resolveTitleExpression($alias, $fields, $params);
    }
}
