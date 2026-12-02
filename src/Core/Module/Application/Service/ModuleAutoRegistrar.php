<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\ModuleDatasetResolver;
use App\Core\Installer\Service\SqlPrefixTransformerService;
use App\Core\Installer\Service\SqlStatementSplitter;
use App\Core\Installer\Service\TierDmlPrefixGuard;
use App\Core\Module\Domain\Contract\{ArchetypeModuleManifestInterface, CrudModuleManifestInterface};
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/** Service responsible for automatic discovery, registration, and SQL dataset deployment of modules. */
final readonly class ModuleAutoRegistrar
{
    /** @param array<string, bool> $alreadyExecutedSqlFiles */
    public static function install(
        PDO $pdo, string $projectRoot, string $profile = 'user', int $userId = 1,
        ?string $tablePrefix = null, array $alreadyExecutedSqlFiles = [], bool $onlyExtensions = false
    ): int {
        $packages = self::discoverModulePackages($projectRoot, $profile, $onlyExtensions);
        if (empty($packages)) {
            return 0;
        }
        $packages = self::sortPackagesByDependencies($packages, $profile);
        $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($isMysql) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        }
        try {
            $effectivePrefix = $tablePrefix ?? AppTier::fromProfile($profile)->prefix();
            $registrar = new ModuleRegistrar($pdo, $effectivePrefix);
            $relationsManager = new DeferredRelationsManager();
            $registered = self::runInTransaction(
                $pdo, static fn(): array => self::executePreSqlPhase($registrar, $packages, $userId)
            );
            foreach ($registered as $pkg) {
                self::deployModuleSql(
                    $pdo, $pkg['dir'], $pkg['manifest'], $pkg['id'],
                    $relationsManager, $effectivePrefix, $alreadyExecutedSqlFiles
                );
            }
            $relationsManager->applyPendingRelations($pdo, $effectivePrefix);
            self::runInTransaction(
                $pdo, static fn() => self::executePostSqlPhase($registrar, $registered, $userId)
            );
        } finally {
            if ($isMysql) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
            }
        }

        return count($registered);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private static function runInTransaction(PDO $pdo, callable $callback): mixed
    {
        $startedTx = !$pdo->inTransaction() && $pdo->beginTransaction();
        try {
            $result = $callback();
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return $result;
        } catch (Exception $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, array{manifest: CrudModuleManifestInterface, dir: string}> $packages
     * @return array<string, array{manifest: CrudModuleManifestInterface, dir: string}>
     */
    private static function sortPackagesByDependencies(array $packages, string $profile): array
    {
        $pool = array_map(static fn(array $p): CrudModuleManifestInterface => $p['manifest'], $packages);
        try {
            $sorted = [];
            foreach ((new ModuleDependencyResolver())->resolve($pool, $profile) as $sm) {
                $pKey = array_find_key($packages, static fn(array $pkg): bool => $pkg['manifest'] === $sm);
                if ($pKey !== null) {
                    $sorted[$pKey] = $packages[$pKey];
                }
            }
            return $sorted;
        } catch (Exception $e) {
            error_log(sprintf('[ModuleAutoRegistrar] Dependency resolution notice: %s', $e->getMessage()));
            return $packages;
        }
    }

    /**
     * @param array<string, array{manifest: CrudModuleManifestInterface, dir: string}> $packages
     * @return array<string, array{id: int, manifest: CrudModuleManifestInterface, dir: string}>
     */
    private static function executePreSqlPhase(ModuleRegistrar $registrar, array $packages, int $userId): array
    {
        $registered = [];
        foreach ($packages as $name => $pkg) {
            $manifest = $pkg['manifest'];
            try {
                $moduleId = $registrar->upsertModuleRecord($manifest, $userId);
                if (!empty($manifest->getMenu())) {
                    $registrar->upsertMenuRecord($manifest, $userId);
                }
                if (!empty($manifest->getSettings())) {
                    $registrar->upsertSettings($manifest->getSettings(), $userId);
                }
                $registered[$name] = ['id' => $moduleId, 'manifest' => $manifest, 'dir' => $pkg['dir']];
            } catch (Exception $e) {
                error_log(sprintf('[ModuleAutoRegistrar] Pre-SQL failed for %s: %s', $name, $e->getMessage()));
            }
        }
        return $registered;
    }

    /** @param array<string, array{id: int, manifest: CrudModuleManifestInterface, dir: string}> $registeredModules */
    private static function executePostSqlPhase(
        ModuleRegistrar $registrar, array $registeredModules, int $userId
    ): void {
        foreach ($registeredModules as $pkg) {
            $manifest = $pkg['manifest'];
            $moduleId = $pkg['id'];
            try {
                if ($manifest->getPrefix() !== null) {
                    $registrar->upsertPrefixRecord($moduleId, $manifest->getPrefix(), $userId);
                }
                if (method_exists($manifest, 'getActions') && !empty($manifest->getActions())) {
                    $registrar->upsertActions($moduleId, $manifest->getActions(), $userId);
                }
                if (!empty($manifest->getParameterSchema())) {
                    $registrar->upsertParameterSchema($moduleId, $manifest->getParameterSchema(), $userId);
                }
            } catch (Exception $e) {
                error_log('[ModuleAutoRegistrar] Post-SQL failed: ' . $e->getMessage());
            }
        }
    }

    /** @return array<string, array{manifest: CrudModuleManifestInterface, dir: string}> */
    public static function discoverModulePackages(
        string $projectRoot, string $profile, bool $onlyExtensions = false
    ): array {
        $manifestFiles = self::collectModuleManifestPaths($projectRoot, $onlyExtensions);
        if ($manifestFiles === []) {
            return [];
        }
        $loader = new ModuleManifestLoader();
        $targetTier = AppTier::fromProfile($profile);
        $packages = [];
        foreach ($manifestFiles as $file) {
            self::inspectAndCollectManifest($file, $loader, $projectRoot, $profile, $targetTier, $packages);
        }

        return $packages;
    }

    /** @return list<string> */
    private static function collectModuleManifestPaths(string $projectRoot, bool $onlyExtensions = false): array
    {
        $r = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $core = [
            $r . '/src/Modules/*/*/Config/module.php', $r . '/src/Modules/*/Config/module.php',
            $r . '/profiles/*/Modules/*/*/Config/module.php', $r . '/profiles/*/Modules/*/Config/module.php',
        ];
        $ext = [
            $r . '/extensions/*/src/Modules/*/*/Config/module.php',
            $r . '/extensions/*/src/Modules/*/Config/module.php',
            $r . '/extensions/*/tiers/*/Modules/*/*/Config/module.php',
            $r . '/extensions/*/tiers/*/Modules/*/Config/module.php',
            $r . '/extensions/*/overlay/Modules/*/*/Config/module.php',
            $r . '/extensions/*/overlay/Modules/*/Config/module.php',
        ];
        $found = [];
        foreach (($onlyExtensions ? $ext : [...$core, ...$ext]) as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                $found[$path] = true;
            }
        }
        $files = array_keys($found);
        natsort($files);

        return array_values($files);
    }

    /** @param array<string, array{manifest: CrudModuleManifestInterface, dir: string}> $packages */
    private static function inspectAndCollectManifest(
        string $file, ModuleManifestLoader $loader, string $projectRoot,
        string $profile, AppTier $targetTier, array &$packages,
    ): void {
        try {
            $raw = (static fn(string $f): mixed => include $f)($file);
            if (!is_array($raw) || ($raw['auto_install'] ?? true) !== false) {
                $manifest = $loader->loadFromFile($file);
                $modDir = dirname($file, 2);
                if (
                    $manifest instanceof CrudModuleManifestInterface
                    && self::isCompatibleWithProfile($manifest, $modDir, $projectRoot, $profile)
                ) {
                    self::registerDiscoveredPackage($packages, $manifest, $modDir, $targetTier);
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /** @param array<string, array{manifest: CrudModuleManifestInterface, dir: string}> $packages */
    private static function registerDiscoveredPackage(
        array &$packages, CrudModuleManifestInterface $manifest, string $modDir, AppTier $targetTier,
    ): void {
        $key = $manifest->getName();
        if (isset($packages[$key])) {
            if ($manifest->getTier() === $targetTier->value) {
                $existing = $packages[$key];
                $packages[$existing['manifest']->getTier() . '.' . $key] = $existing;
            } else {
                $key = $manifest->getTier() . '.' . $key;
            }
        }
        $packages[$key] = ['manifest' => $manifest, 'dir' => $modDir];
    }

    public static function isCompatibleWithProfile(
        CrudModuleManifestInterface $manifest, string $moduleDir, string $projectRoot, string $profile
    ): bool {
        return \App\Core\Tier\Application\Policy\TierAccessPolicy::isManifestCompatibleWithProfile(
            $manifest,
            $moduleDir,
            $projectRoot,
            $profile
        );
    }

    /** @param array<string, bool> $alreadyExecutedSqlFiles */
    private static function deployModuleSql(
        PDO $pdo, string $moduleDir, CrudModuleManifestInterface $manifest, int $moduleId,
        ?DeferredRelationsManager $relationsManager = null, ?string $tablePrefix = null,
        array $alreadyExecutedSqlFiles = []
    ): void {
        $flags = ['schema' => false, 'sections' => false, 'fields' => false, 'filters' => false];
        self::processSqlFiles(
            $pdo, $moduleDir . '/Infrastructure/Sql', $relationsManager, $flags, $alreadyExecutedSqlFiles, $tablePrefix
        );
        if ($manifest instanceof ArchetypeModuleManifestInterface && $alreadyExecutedSqlFiles === []) {
            self::synthesizeArchetype($pdo, $manifest, $moduleId, $flags, $tablePrefix);
        }
    }

    /**
     * @param array{schema: bool, sections: bool, fields: bool, filters: bool} $flags
     * @param array<string, bool> $alreadyExecutedSqlFiles
     */
    private static function processSqlFiles(
        PDO $pdo, string $sqlDir, ?DeferredRelationsManager $relationsManager,
        array &$flags, array $alreadyExecutedSqlFiles = [], ?string $tablePrefix = null
    ): void {
        if (!is_dir($sqlDir)) {
            return;
        }
        $allFiles = glob($sqlDir . '/*.sql') ?: [];
        natsort($allFiles);
        $tierProfile = $tablePrefix !== null ? AppTier::tryFromPrefix($tablePrefix)?->profileName() : null;
        foreach ($allFiles as $file) {
            $bName = basename($file);
            if ($tierProfile !== null && !ModuleDatasetResolver::isSqlFileAllowedForProfile($file, $tierProfile)) {
                continue;
            }
            if (str_contains($bName, 'relation') && $relationsManager !== null) {
                $relationsManager->queueRelationSql($file);
                continue;
            }
            self::markPhysicalFlags($bName, $flags);
            if (!isset($alreadyExecutedSqlFiles[str_replace('\\', '/', $file)])) {
                self::executeSqlFile($pdo, $file, $tablePrefix);
            }
        }
    }

    /** @param array{schema: bool, sections: bool, fields: bool, filters: bool} $flags */
    private static function markPhysicalFlags(string $bName, array &$flags): void
    {
        $flags['schema'] = $flags['schema'] || str_contains($bName, 'schema') || str_contains($bName, 'table');
        $isMeta = str_contains($bName, 'metadata');
        $flags['sections'] = $flags['sections'] || $isMeta || str_contains($bName, 'sections');
        $flags['fields'] = $flags['fields'] || $isMeta || str_contains($bName, 'fields');
        $flags['filters'] = $flags['filters'] || $isMeta || str_contains($bName, 'filters');
    }

    /** @param array{schema: bool, sections: bool, fields: bool, filters: bool} $flags */
    private static function synthesizeArchetype(
        PDO $pdo, ArchetypeModuleManifestInterface $manifest, int $moduleId,
        array $flags, ?string $tablePrefix = null
    ): void {
        $hasFields = !empty($manifest->getDeclaredFields());
        if (!$hasFields && $flags['schema']) {
            return;
        }
        $compiler = new ModuleArchetypeCompiler($tablePrefix);
        if (!$flags['schema'] && !$manifest->isSchemaLess()) {
            self::execIfNotEmpty($pdo, $compiler->compileSchemaDdl($manifest));
        }
        if (!$flags['sections']) {
            self::execIfNotEmpty($pdo, $compiler->compileSectionsSql($manifest, $moduleId));
        }
        if (!$flags['fields'] && $hasFields) {
            self::execIfNotEmpty($pdo, $compiler->compileFieldsSql($manifest, $moduleId));
        }
        if (!$flags['filters'] && ($hasFields || !empty($manifest->getDeclaredFilters()))) {
            self::execIfNotEmpty($pdo, $compiler->compileFiltersSql($manifest, $moduleId));
        }
    }

    private static function execIfNotEmpty(PDO $pdo, string $sql): void
    {
        if (trim($sql) !== '') {
            $pdo->exec($sql);
        }
    }

    private static function executeSqlFile(PDO $pdo, string $filePath, ?string $tablePrefix = null): void
    {
        $sql = file_exists($filePath) ? file_get_contents($filePath) : false;
        if ($sql === false || trim($sql) === '') {
            return;
        }
        $statements = SqlStatementSplitter::split(SqlStatementSplitter::cleanComments($sql));
        $transformer = $tablePrefix !== null ? new SqlPrefixTransformerService() : null;
        $hasValidTier = $tablePrefix !== null && AppTier::tryFromPrefix($tablePrefix) !== null;
        foreach ($statements as $statement) {
            $finalSql = $transformer !== null ? $transformer->transform($statement, $tablePrefix) : $statement;
            if ($hasValidTier && $tablePrefix !== null) {
                TierDmlPrefixGuard::assertAllowed($finalSql, $tablePrefix, basename($filePath));
            }
            $pdo->exec($finalSql);
        }
    }
}
