<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * SQL metadata reader for `#29 system_widgets` (`*_core_widget_records`),
 * `#30 system_relations_grid` (`*_core_relation_grid_records`), module availability, and entity routes.
 */
final readonly class SqlDashboardWidgetCatalogRepository
{
    private string $tablePrefix;

    public function __construct(?string $tablePrefix = null)
    {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    public function isModuleActiveForProfile(?PDO $pdo, string $moduleName, string $appProfile): bool
    {
        $targetTier = AppTier::fromProfile($appProfile);
        $allowedTiers = SqlModuleCatalogReader::resolveAllowedTiersForModule($moduleName, $pdo, $this->tablePrefix);
        if (!in_array($targetTier->tierId(), $allowedTiers, true)) {
            return false;
        }
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return true;
        }

        return $this->queryModuleActiveFlag($pdo, $targetTier->prefix() . 'core_module_records', $moduleName);
    }

    /**
     * Loads dashboard calendar widget definitions from `#29` / `#30`, merging over declarative bootstrap config.
     *
     * @return array<string, array<string, mixed>>
     */
    public function loadCalendarWidgetCatalog(?PDO $pdo, string $appProfile): array
    {
        $defaults = self::loadBootstrapWidgets();
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return $defaults;
        }

        $tierSlug = AppTier::fromProfile($appProfile)->value;
        $dbWidgets = $this->fetchCoreWidgetRecords($pdo, $tierSlug);
        if ($dbWidgets === []) {
            $dbWidgets = $this->fetchLegacyCoreWidgets($pdo);
        }
        $gridPlacement = $this->fetchRelationGridOverrides($pdo);

        $merged = $defaults;
        foreach ($dbWidgets as $key => $row) {
            $base = $merged[$key] ?? [
                'key'            => $key,
                'name'           => $key,
                'title'          => $row['label'] !== '' ? $row['label'] : $key,
                'label'          => $row['label'] !== '' ? $row['label'] : $key,
                'description'    => $row['description'],
                'icon'           => 'bi bi-grid-1x2',
                'badge_class'    => 'bg-secondary text-white',
                'default_active' => false,
            ];
            $merged[$key] = self::mergeWidgetEntry($base, $row, $gridPlacement[$key] ?? []);
        }

        return $merged;
    }

    public function resolveModuleBaseRoute(?PDO $pdo, string $moduleName): string
    {
        $clean = strtolower(trim($moduleName));
        $dbRoute = ($pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo))
            ? $this->findDbModuleRoute($pdo, $clean)
            : null;
        if ($dbRoute !== null) {
            return $dbRoute;
        }

        $aliases = SqlModuleCatalogReader::getBootstrapRouteAliases($clean);

        return $aliases !== [] ? rtrim($aliases[0], '/') : ('/' . str_replace('_', '-', $clean));
    }

    private function queryModuleActiveFlag(PDO $pdo, string $table, string $moduleName): bool
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTable);
        if (!isset($cols['name'], $cols['is_active'])) {
            return true;
        }
        $isActive = true;
        try {
            $totalStmt = $pdo->query("SELECT COUNT(*) FROM `{$safeTable}`");
            if ($totalStmt !== false && (int) $totalStmt->fetchColumn() > 0) {
                $stmt = $pdo->prepare("SELECT `is_active` FROM `{$safeTable}` WHERE LOWER(`name`) = :n LIMIT 1");
                $stmt->execute([':n' => strtolower(trim($moduleName))]);
                $val = $stmt->fetchColumn();
                $isActive = $val === false || ((int) $val) === 1;
            }
        } catch (PDOException $e) {
            error_log('[SqlDashboardWidgetCatalogRepository::queryModuleActiveFlag] ' . $e->getMessage());
        }

        return $isActive;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $row
     * @param array<string, mixed> $gridOverride
     * @return array<string, mixed>
     */
    private static function mergeWidgetEntry(array $base, array $row, array $gridOverride): array
    {
        $params = self::decodeJsonAssoc($row['default_params'] ?? null);
        $label = trim((string) ($row['label'] ?? ''));
        $desc = trim((string) ($row['description'] ?? ''));
        if ($label !== '') {
            $base['label'] = $label;
            $base['title'] = $label;
        }
        if ($desc !== '') {
            $base['description'] = $desc;
        }
        foreach (['icon', 'badge_class'] as $paramKey) {
            if (!empty($params[$paramKey]) && is_string($params[$paramKey])) {
                $base[$paramKey] = $params[$paramKey];
            }
        }
        if (array_key_exists('default_active', $params)) {
            $base['default_active'] = (bool) $params['default_active'];
        }

        return array_replace($base, $gridOverride);
    }

    private function findDbModuleRoute(PDO $pdo, string $clean): ?string
    {
        return $this->queryRouteFromTable($pdo, $this->tablePrefix . 'core_module_records', $clean);
    }

    private function queryRouteFromTable(PDO $pdo, string $tbl, string $clean): ?string
    {
        $safeTbl = SqlIdentifierValidator::assertIdentifier($tbl);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTbl);
        if (!isset($cols['name'], $cols['route_url'])) {
            return null;
        }
        try {
            $activeSql = isset($cols['is_active']) ? ' AND `is_active` = 1' : '';
            $stmt = $pdo->prepare("SELECT `route_url` FROM `{$safeTbl}` WHERE LOWER(`name`) = :n{$activeSql} LIMIT 1");
            $stmt->execute([':n' => $clean]);
            $url = $stmt->fetchColumn();

            return is_string($url) && trim($url) !== '' ? rtrim(trim($url), '/') : null;
        } catch (PDOException $e) {
            error_log('[SqlDashboardWidgetCatalogRepository::queryRouteFromTable] ' . $e->getMessage());

            return null;
        }
    }

    /** @return array<string, array{label: string, description: string, default_params: mixed}> */
    private function fetchCoreWidgetRecords(PDO $pdo, string $tierSlug): array
    {
        return $this->queryWidgetTable($pdo, $this->tablePrefix . 'core_widget_records', $tierSlug);
    }

    /** @return array<string, array{label: string, description: string, default_params: mixed}> */
    private function queryWidgetTable(PDO $pdo, string $tbl, string $tierSlug): array
    {
        $safeTbl = SqlIdentifierValidator::assertIdentifier($tbl);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTbl);
        if (!isset($cols['name'], $cols['label'])) {
            return [];
        }
        $descExpr = isset($cols['description']) ? "COALESCE(`description`, '')" : "''";
        $paramExpr = isset($cols['default_params']) ? '`default_params`' : 'NULL';
        $where = array_values(array_filter([
            '1 = 1',
            isset($cols['is_active']) ? '`is_active` = 1' : null,
            isset($cols['special_access']) ? '`special_access` != 3' : null,
            isset($cols['target_tier']) ? "(`target_tier` = 'all' OR `target_tier` = :tier)" : null,
        ]));
        $params = isset($cols['target_tier']) ? [':tier' => $tierSlug] : [];
        try {
            $stmt = $pdo->prepare(
                "SELECT `name`, `label`, {$descExpr} AS `description`, {$paramExpr} AS `default_params`
                 FROM `{$safeTbl}` WHERE " . implode(' AND ', $where)
            );
            $stmt->execute($params);

            return self::indexWidgetRows($stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException $e) {
            error_log('[SqlDashboardWidgetCatalogRepository::queryWidgetTable] ' . $e->getMessage());

            return [];
        }
    }

    /** @return array<string, array{label: string, description: string, default_params: mixed}> */
    private function fetchLegacyCoreWidgets(PDO $pdo): array
    {
        $tbl = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . 'core_widgets');
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $tbl);
        if (!isset($cols['name'], $cols['label'])) {
            return [];
        }
        $descExpr = isset($cols['description']) ? "COALESCE(`description`, '')" : "''";
        $activeWhere = isset($cols['is_active']) ? 'WHERE `is_active` = 1' : '';
        try {
            $stmt = $pdo->query("SELECT `name`, `label`, {$descExpr} AS `description` FROM `{$tbl}` {$activeWhere}");

            return $stmt !== false ? self::indexWidgetRows($stmt->fetchAll(PDO::FETCH_ASSOC)) : [];
        } catch (PDOException $e) {
            error_log('[SqlDashboardWidgetCatalogRepository::fetchLegacyCoreWidgets] ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array{label: string, description: string, default_params: mixed}>
     */
    private static function indexWidgetRows(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $r) {
            $indexed[(string) $r['name']] = [
                'label'          => trim((string) ($r['label'] ?? '')),
                'description'    => trim((string) ($r['description'] ?? '')),
                'default_params' => $r['default_params'] ?? null,
            ];
        }

        return $indexed;
    }

    /** @return array<string, array<string, mixed>> */
    private function fetchRelationGridOverrides(PDO $pdo): array
    {
        return $this->queryRelationGridForPrefix($pdo, $this->tablePrefix);
    }

    /** @return array<string, array<string, mixed>> */
    private function queryRelationGridForPrefix(PDO $pdo, string $pfx): array
    {
        $relTbl = SqlIdentifierValidator::assertIdentifier($pfx . 'core_relation_grid_records');
        $wdgTbl = SqlIdentifierValidator::assertIdentifier($pfx . 'core_widget_records');
        $relCols = SqlTableSchemaHelper::getTableColumns($pdo, $relTbl);
        $wdgCols = SqlTableSchemaHelper::getTableColumns($pdo, $wdgTbl);
        if (!isset($relCols['widget_id'], $wdgCols['id'], $wdgCols['name'])) {
            return [];
        }
        $activeWhere = isset($relCols['is_active']) ? 'WHERE rg.`is_active` = 1' : '';
        try {
            $stmt = $pdo->query(
                "SELECT w.`name`, rg.`label` FROM `{$relTbl}` rg
                 INNER JOIN `{$wdgTbl}` w ON w.`id` = rg.`widget_id` {$activeWhere}"
            );
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $overrides = [];
            foreach ($rows as $r) {
                $lbl = trim((string) ($r['label'] ?? ''));
                if ($lbl !== '') {
                    $overrides[(string) $r['name']] = ['label' => $lbl, 'title' => $lbl];
                }
            }

            return $overrides;
        } catch (PDOException $e) {
            error_log('[SqlDashboardWidgetCatalogRepository::queryRelationGridForPrefix] ' . $e->getMessage());

            return [];
        }
    }

    /** @return array<string, mixed> */
    private static function decodeJsonAssoc(mixed $raw): array
    {
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, array<string, mixed>> */
    public static function loadBootstrapWidgets(): array
    {
        $file = dirname(__DIR__, 5) . '/config/engine/dashboard_widgets.php';
        $loaded = is_file($file) ? require $file : [];

        return is_array($loaded) ? $loaded : [];
    }
}
