<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Catalog\ApiMethodCatalog;
use App\Core\Api\Application\Compiler\TierApiCompilerService;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\Contract\PostInstallHookInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use PDOException;

/**
 * Seeds and synchronizes REST API methods and tier access matrices during tier installation
 * using transactional batching and O(1) in-memory method ID lookups.
 */
final class TierApiMethodsPostInstallHook implements PostInstallHookInterface
{
    private const string SUFFIX_ID = '/{id}';
    private const string SQL_INSERT_REPLACE = 'INSERT OR REPLACE INTO';
    private const string SQL_INSERT = 'INSERT INTO';
    private const int CATALOG_BATCH_SIZE = 50;
    private const int MODULE_BATCH_SIZE = 100;
    private const int TIER_METHOD_BATCH_SIZE = 200;

    /** {@inheritdoc} */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $rawTierId = $tierConfig['id'] ?? 1;
        $tierId = is_numeric($rawTierId) ? (int) $rawTierId : 1;
        $tier = AppTier::tryFromTierId($tierId) ?? AppTier::from('panel');

        $catalogPrefix = $this->resolveCatalogPrefix($pdo, $safePrefix);
        if ($catalogPrefix === null) {
            return;
        }
        if ($catalogPrefix === AppTier::panel()->prefix() && !$tier->isControlPlane()) {
            $this->ensurePanelTierCatalogRow($pdo, $tier, $options);
        }

        $catalog = new ApiMethodCatalog();
        $startedTx = !$pdo->inTransaction() && $pdo->beginTransaction();

        try {
            $this->seedApiCatalog($pdo, $catalogPrefix, $catalog);
            $methodIdsByCode = $this->loadMethodIdsMap($pdo, $catalogPrefix);
            $this->seedTierMethods($pdo, $catalogPrefix, $tier, $catalog, $methodIdsByCode);
            $this->seedModuleSpecificMethods($pdo, $catalogPrefix, $tier, $methodIdsByCode);
            unset($methodIdsByCode);

            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($catalogPrefix !== $safePrefix) {
            $this->syncTierApiTables($pdo, $safePrefix, $tier->tierId());
        }
        $this->compileSignedTierManifest($pdo, $tier, $options);
    }

    /** @param array<string, mixed> $options */
    private function ensurePanelTierCatalogRow(PDO $pdo, AppTier $tier, array $options): void
    {
        $panelPrefix = AppTier::panel()->prefix();
        if (!is_string($pdo->getAttribute(PDO::ATTR_DRIVER_NAME))) {
            return;
        }
        try {
            $chk = $pdo->prepare("SELECT 1 FROM `{$panelPrefix}core_tiers` WHERE `id` = :id LIMIT 1");
            if ($chk === false) {
                return;
            }
            $chk->execute([':id' => $tier->tierId()]);
            $exists = $chk->fetchColumn() !== false;
            $chk->closeCursor();
            if ($exists) {
                return;
            }
            $rawRoot = $options['project_root'] ?? null;
            $root = is_string($rawRoot) ? $rawRoot : null;
            (new \App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository($pdo, $root))
                ->syncInstalledTiersTopology([AppTier::from('panel'), $tier]);
        } catch (Exception $e) {
            error_log('[TierApiMethodsPostInstallHook] tier catalog seed notice: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $options */
    private function compileSignedTierManifest(PDO $pdo, AppTier $tier, array $options): void
    {
        $projectRoot = is_string($options['project_root'] ?? null) ? $options['project_root'] : null;
        $cacheDir = is_string($options['cache_dir'] ?? null) ? $options['cache_dir'] : null;
        if ($cacheDir === null && $projectRoot === null && !is_string($pdo->getAttribute(PDO::ATTR_DRIVER_NAME))) {
            return;
        }
        try {
            (new TierApiCompilerService($pdo, $projectRoot, null, $cacheDir))->compileTier($tier);
        } catch (Exception $e) {
            error_log('[TierApiMethodsPostInstallHook] manifest compile notice: ' . $e->getMessage());
        }
    }

    private function syncTierApiTables(PDO $pdo, string $prefix, int $tierId): void
    {
        $panelPrefix = AppTier::panel()->prefix();
        if ($prefix === AppTier::panel()->prefix() || $prefix === '') {
            return;
        }
        try {
            $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $methodsTable = SqlIdentifierValidator::quote($prefix . 'core_api_methods');
            $tierMethodsTable = SqlIdentifierValidator::quote($prefix . 'core_tier_api_methods');
            $mCols = '`method_code`, `module_name`, `http_method`, `route_pattern`, '
                . '`required_scope`, `access_level`, `is_module_scoped`, `is_panel_only`';
            $mVerb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
            $mTail = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `module_name` = VALUES(`module_name`), '
                . '`http_method` = VALUES(`http_method`), `route_pattern` = VALUES(`route_pattern`), '
                . '`required_scope` = VALUES(`required_scope`), `access_level` = VALUES(`access_level`), '
                . '`is_module_scoped` = VALUES(`is_module_scoped`), `is_panel_only` = VALUES(`is_panel_only`)';
            $pdo->exec("{$mVerb} {$methodsTable} ({$mCols}) SELECT {$mCols} "
                . "FROM `{$panelPrefix}core_api_methods`{$mTail}");
            $tmVerb = $isSqlite ? self::SQL_INSERT_REPLACE : 'REPLACE INTO';
            $stmt = $pdo->prepare(
                "{$tmVerb} {$tierMethodsTable} (`tier_id`, `api_method_id`, `is_enabled`, `allowed_auth_types`) "
                . 'SELECT tm.`tier_id`, m.`id`, tm.`is_enabled`, tm.`allowed_auth_types` '
                . "FROM `{$panelPrefix}core_tier_api_methods` tm "
                . "INNER JOIN `{$panelPrefix}core_api_methods` pm ON pm.`id` = tm.`api_method_id` "
                . "INNER JOIN {$methodsTable} m ON m.`method_code` = pm.`method_code` WHERE tm.`tier_id` = :tid"
            );
            $stmt->execute([':tid' => $tierId]);
            $stmt->closeCursor();
        } catch (Exception $e) {
            error_log('[TierApiMethodsPostInstallHook] syncTierApiTables notice: ' . $e->getMessage());
        }
    }

    private function resolveCatalogPrefix(PDO $pdo, string $activePrefix): ?string
    {
        $panelPrefix = AppTier::panel()->prefix();
        if ($this->tableExists($pdo, AppTier::panel()->coreTable('api_methods'))) {
            return AppTier::panel()->prefix();
        }
        if ($activePrefix !== $panelPrefix && $this->tableExists($pdo, $activePrefix . 'core_api_methods')) {
            return $activePrefix;
        }

        return null;
    }

    private function tableExists(PDO $pdo, string $tableName): bool
    {
        $quoted = SqlIdentifierValidator::quote($tableName);
        try {
            $stmt = $pdo->query("SELECT 1 FROM {$quoted} LIMIT 1");
            if ($stmt !== false) {
                $stmt->closeCursor();
                return true;
            }
            return false;
        } catch (PDOException $e) {
            error_log('[TierApiMethodsPostInstallHook] tableExists check failed: ' . $e->getMessage());
            return false;
        }
    }

    /** @return array<string, int> */
    private function loadMethodIdsMap(PDO $pdo, string $catalogPrefix): array
    {
        $methodsTable = SqlIdentifierValidator::quote($catalogPrefix . 'core_api_methods');
        $map = [];
        $stmt = $pdo->prepare("SELECT `id`, `method_code` FROM {$methodsTable}");
        $stmt->execute([]);
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $code = (string) ($row['method_code'] ?? '');
            if ($code !== '') {
                $map[$code] = (int) $row['id'];
            }
        }
        $stmt->closeCursor();

        return $map;
    }

    private function seedApiCatalog(PDO $pdo, string $catalogPrefix, ApiMethodCatalog $catalog): void
    {
        $methods = $catalog->getAll();
        if ($methods === []) {
            return;
        }
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $methodsTable = SqlIdentifierValidator::quote($catalogPrefix . 'core_api_methods');
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $prefixSql = "{$verb} {$methodsTable} "
            . '(`method_code`, `module_name`, `http_method`, `route_pattern`, '
            . '`required_scope`, `access_level`, `is_module_scoped`, `is_panel_only`) VALUES ';
        $suffix = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE '
                . '`module_name` = VALUES(`module_name`), `http_method` = VALUES(`http_method`), '
                . '`route_pattern` = VALUES(`route_pattern`), `access_level` = VALUES(`access_level`), '
                . '`is_module_scoped` = VALUES(`is_module_scoped`), `is_panel_only` = VALUES(`is_panel_only`)';

        foreach (array_chunk($methods, self::CATALOG_BATCH_SIZE) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?)'));
            $params = [];
            foreach ($chunk as $method) {
                array_push(
                    $params,
                    $method->methodCode,
                    $method->moduleName,
                    $method->httpMethod,
                    $method->routePattern,
                    $method->requiredScope,
                    $method->accessLevel->value,
                    $method->isModuleScoped ? 1 : 0,
                    $method->isPanelOnly ? 1 : 0
                );
            }
            $stmt = $pdo->prepare($prefixSql . $placeholders . $suffix);
            $stmt->execute($params);
            $stmt->closeCursor();
        }
    }

    /**
     * @param array<string, int> $methodIdsByCode
     */
    private function seedTierMethods(
        PDO $pdo,
        string $catalogPrefix,
        AppTier $tier,
        ApiMethodCatalog $catalog,
        array $methodIdsByCode
    ): void {
        $rows = [];
        $isPanel = $tier->isControlPlane();
        $tierId = $tier->tierId();
        foreach ($catalog->getAll() as $method) {
            $methodId = $methodIdsByCode[$method->methodCode] ?? null;
            if ($methodId !== null) {
                $rows[] = [$tierId, $methodId, ($isPanel || $method->isAllowedForTier($tier)) ? 1 : 0];
            }
        }
        $this->batchUpsertTierMethods($pdo, $catalogPrefix, $rows);
    }

    /** @param array<string, int> $methodIdsByCode */
    private function seedModuleSpecificMethods(
        PDO $pdo, string $catalogPrefix, AppTier $tier, array &$methodIdsByCode
    ): void {
        $modules = $this->fetchTierModuleNames($pdo, $catalogPrefix, $tier);
        if ($modules === []) {
            return;
        }
        $entries = $this->buildModuleMethodEntries($modules);
        $this->batchUpsertModuleMethods($pdo, $catalogPrefix, $entries);

        $hasMissing = array_any($entries, static fn(array $e): bool => !isset($methodIdsByCode[$e['code']]));
        if ($hasMissing) {
            $methodIdsByCode = $this->loadMethodIdsMap($pdo, $catalogPrefix);
        }

        $tierRows = [];
        $tierId = $tier->tierId();
        foreach ($entries as $entry) {
            $methodId = $methodIdsByCode[$entry['code']] ?? null;
            if ($methodId !== null) {
                $tierRows[] = [$tierId, $methodId, 1];
            }
        }
        $this->batchUpsertTierMethods($pdo, $catalogPrefix, $tierRows);
    }

    /**
     * @param list<string> $modules
     * @return list<array{code: string, module: string, verb: string, pattern: string}>
     */
    private function buildModuleMethodEntries(array $modules): array
    {
        $actions = [
            'list'   => ['verb' => 'GET',    'suffix' => ''],
            'create' => ['verb' => 'POST',   'suffix' => ''],
            'read'   => ['verb' => 'GET',    'suffix' => self::SUFFIX_ID],
            'update' => ['verb' => 'PUT',    'suffix' => self::SUFFIX_ID],
            'delete' => ['verb' => 'DELETE', 'suffix' => self::SUFFIX_ID],
        ];
        $entries = [];
        foreach ($modules as $moduleName) {
            foreach ($actions as $action => $conf) {
                $entries[] = [
                    'code'    => "module.{$moduleName}.{$action}",
                    'module'  => $moduleName,
                    'verb'    => $conf['verb'],
                    'pattern' => "/api/v1/user/engine/{$moduleName}{$conf['suffix']}",
                ];
            }
        }

        return $entries;
    }

    /**
     * @param list<array{code: string, module: string, verb: string, pattern: string}> $entries
     */
    private function batchUpsertModuleMethods(PDO $pdo, string $catalogPrefix, array $entries): void
    {
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $methodsTable = SqlIdentifierValidator::quote($catalogPrefix . 'core_api_methods');
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $prefixSql = "{$verb} {$methodsTable} "
            . '(`method_code`, `module_name`, `http_method`, `route_pattern`, '
            . '`required_scope`, `access_level`, `is_module_scoped`, `is_panel_only`) VALUES ';
        $rowTpl = "(?, ?, ?, ?, '', 'authenticated', 1, 0)";
        $suffix = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE `module_name` = VALUES(`module_name`), '
                . '`fields_read_json` = NULL, `fields_write_json` = NULL';

        foreach (array_chunk($entries, self::MODULE_BATCH_SIZE) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), $rowTpl));
            $params = [];
            foreach ($chunk as $entry) {
                array_push($params, $entry['code'], $entry['module'], $entry['verb'], $entry['pattern']);
            }
            $stmt = $pdo->prepare($prefixSql . $placeholders . $suffix);
            $stmt->execute($params);
            $stmt->closeCursor();
        }
    }

    /** @param list<array{0: int, 1: int, 2: int}> $rows */
    private function batchUpsertTierMethods(PDO $pdo, string $catalogPrefix, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $tierMethodsTable = SqlIdentifierValidator::quote($catalogPrefix . 'core_tier_api_methods');
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $prefixSql = "{$verb} {$tierMethodsTable} "
            . '(`tier_id`, `api_method_id`, `is_enabled`, `allowed_auth_types`) VALUES ';
        $rowTpl = "(?, ?, ?, 'session,api_key,internal')";
        $suffix = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `is_enabled` = VALUES(`is_enabled`)';

        foreach (array_chunk($rows, self::TIER_METHOD_BATCH_SIZE) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), $rowTpl));
            $params = [];
            foreach ($chunk as $row) {
                array_push($params, $row[0], $row[1], $row[2]);
            }
            $stmt = $pdo->prepare($prefixSql . $placeholders . $suffix);
            $stmt->execute($params);
            $stmt->closeCursor();
        }
    }

    /** @return list<string> */
    private function fetchTierModuleNames(PDO $pdo, string $catalogPrefix, AppTier $tier): array
    {
        $modulesTable = SqlIdentifierValidator::quote($catalogPrefix . 'core_module_records');
        try {
            $modStmt = $pdo->prepare(
                "SELECT `name` FROM {$modulesTable} "
                . 'WHERE (`tier_id` = :tier_id OR :is_panel = 1) AND `is_active` = 1'
            );
            $modStmt->execute([':tier_id' => $tier->tierId(), ':is_panel' => $tier->isControlPlane() ? 1 : 0]);
            $rows = $modStmt->fetchAll(PDO::FETCH_COLUMN);
            $modStmt->closeCursor();
        } catch (Exception $e) {
            error_log('[TierApiMethodsPostInstallHook] module query failed: ' . $e->getMessage());
            return [];
        }

        $names = [];
        foreach ($rows as $moduleName) {
            if (is_string($moduleName) && $moduleName !== '') {
                $names[] = $moduleName;
            }
        }

        return $names;
    }
}
