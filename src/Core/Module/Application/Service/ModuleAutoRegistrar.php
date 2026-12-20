<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\ModuleDatasetResolver;
use App\Core\Installer\Service\SqlPrefixTransformerService;
use App\Core\Installer\Service\SqlStatementSplitter;
use App\Core\Installer\Service\TierDmlPrefixGuard;
use App\Core\Module\Domain\Contract\{
    ArchetypeModuleManifestInterface,
    CrudModuleManifestInterface,
    UiTypeProviderManifestInterface,
};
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
        $disableFk = !$onlyExtensions && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($disableFk) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        }
        $errors = [];
        try {
            $effectivePrefix = $tablePrefix ?? AppTier::fromProfile($profile)->prefix();
            $registrar = new ModuleRegistrar($pdo, $effectivePrefix);
            $relationsManager = new DeferredRelationsManager();
            $registered = self::runInTransaction(
                $pdo,
                static function () use (
                    $pdo, $effectivePrefix, $registrar, $packages, $userId, $onlyExtensions, &$errors
                ): array {
                    return self::executePreSqlPhase(
                        $pdo, $effectivePrefix, $registrar, $packages, $userId, $onlyExtensions, $errors
                    );
                }
            );
            foreach ($registered as $name => $pkg) {
                try {
                    self::deployModuleSql(
                        $pdo, $pkg['dir'], $pkg['manifest'], $pkg['id'],
                        $relationsManager, $effectivePrefix, $alreadyExecutedSqlFiles
                    );
                } catch (Exception $e) {
                    $errors[] = sprintf("SQL failed for '%s': %s", $name, $e->getMessage());
                }
            }
            $relationsManager->applyPendingRelations($pdo, $effectivePrefix);
            self::runInTransaction(
                $pdo,
                static function () use ($registrar, $registered, $userId, &$errors): void {
                    self::executePostSqlPhase($registrar, $registered, $userId, $errors);
                }
            );
        } finally {
            if ($disableFk) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
            }
        }
        if ($errors !== []) {
            throw new \DomainException('Module auto-registration failed: ' . implode('; ', $errors));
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
        $sorted = [];
        foreach ((new ModuleDependencyResolver())->resolve($pool, $profile) as $sm) {
            $pKey = array_find_key($packages, static fn(array $pkg): bool => $pkg['manifest'] === $sm);
            if ($pKey !== null) {
                $sorted[$pKey] = $packages[$pKey];
            }
        }

        return $sorted;
    }

    /**
     * @param array<string, array{manifest: CrudModuleManifestInterface, dir: string}> $packages
     * @param list<string> $errors
     * @return array<string, array{id: int, manifest: CrudModuleManifestInterface, dir: string}>
     */
    private static function executePreSqlPhase(
        PDO $pdo,
        string $tablePrefix,
        ModuleRegistrar $registrar,
        array $packages,
        int $userId,
        bool $onlyExtensions = false,
        array &$errors = [],
    ): array {
        $registered = [];
        $failedNames = [];
        foreach ($packages as $name => $pkg) {
            $manifest = $pkg['manifest'];
            $missingDep = array_find(
                $manifest->getDependencies(),
                static fn(string $dep): bool => isset($failedNames[$dep])
            );
            if ($missingDep !== null) {
                $failedNames[$manifest->getName()] = true;
                $errors[] = sprintf("Skipped '%s' because dependency '%s' failed.", $name, $missingDep);
                continue;
            }
            $isExt = $onlyExtensions || str_contains(str_replace('\\', '/', $pkg['dir']), '/extensions/');
            try {
                if ($manifest instanceof UiTypeProviderManifestInterface) {
                    ModuleUiTypeRegistrar::registerForModule(
                        $pdo, $tablePrefix, $manifest->getName(), $manifest, $userId
                    );
                }
                $moduleId = $registrar->upsertModuleRecord($manifest, $userId, $isExt);
                if (!empty($manifest->getMenu())) {
                    $registrar->upsertMenuRecord($manifest, $userId);
                }
                if (!empty($manifest->getSettings())) {
                    $registrar->upsertSettings($manifest->getSettings(), $userId);
                }
                $registered[$name] = ['id' => $moduleId, 'manifest' => $manifest, 'dir' => $pkg['dir']];
            } catch (Exception $e) {
                $failedNames[$manifest->getName()] = true;
                $errors[] = sprintf("Pre-SQL failed for '%s': %s", $name, $e->getMessage());
            }
        }
        return $registered;
    }

    /**
     * @param array<string, array{id: int, manifest: CrudModuleManifestInterface, dir: string}> $registeredModules
     * @param list<string> $errors
     */
    private static function executePostSqlPhase(
        ModuleRegistrar $registrar, array $registeredModules, int $userId, array &$errors = []
    ): void {
        foreach ($registeredModules as $name => $pkg) {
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
                $errors[] = sprintf("Post-SQL failed for '%s': %s", $name, $e->getMessage());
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
    public static function collectModuleManifestPaths(string $projectRoot, bool $onlyExtensions = false): array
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
