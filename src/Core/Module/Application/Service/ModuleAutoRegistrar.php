<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\ModuleDatasetResolver;
use App\Core\Installer\Service\SqlPrefixTransformerService;
use App\Core\Installer\Service\SqlStatementSplitter;
use App\Core\Installer\Service\TierDmlPrefixGuard;
use App\Core\Module\Domain\Contract\ArchetypeModuleManifestInterface;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/** Service responsible for automatic discovery, registration, and SQL dataset deployment of modules. */
final readonly class ModuleAutoRegistrar
{
    /** @param array<string, bool> $alreadyExecutedSqlFiles */
    public static function install(
        PDO $pdo, string $projectRoot, string $profile = 'user',
        int $userId = 1, ?string $tablePrefix = null, array $alreadyExecutedSqlFiles = [],
        bool $onlyExtensions = false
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
            $registeredModules = self::runInTransaction(
                $pdo,
                static fn(): array => self::executePreSqlPhase($registrar, $packages, $userId)
            );
            foreach ($registeredModules as $pkg) {
                self::deployModuleSql(
                    $pdo, $pkg['dir'], $pkg['manifest'], $pkg['id'],
                    $relationsManager, $effectivePrefix, $alreadyExecutedSqlFiles
                );
            }
            $relationsManager->applyPendingRelations($pdo, $effectivePrefix);
            self::runInTransaction($pdo, static function () use ($registrar, $registeredModules, $userId): void {
                self::executePostSqlPhase($registrar, $registeredModules, $userId);
            });
        } finally {
            if ($isMysql) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
            }
        }

        return count($registeredModules);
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
        $manifestPool = [];
        foreach ($packages as $name => $pkg) {
            $manifestPool[$name] = $pkg['manifest'];
        }
        try {
            $sortedManifests = (new ModuleDependencyResolver())->resolve($manifestPool, $profile);
            $sortedPackages = [];
            foreach ($sortedManifests as $sm) {
                $pKey = array_find_key($packages, static fn(array $pkg): bool => $pkg['manifest'] === $sm);
                if ($pKey !== null) {
                    $sortedPackages[$pKey] = $packages[$pKey];
                }
            }
            return $sortedPackages;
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
        $rootClean = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $core = [$rootClean . '/src/Modules/*/*/Config/module.php', $rootClean . '/src/Modules/*/Config/module.php'];
        $patterns = [
            ...($onlyExtensions ? [] : $core),
            $rootClean . '/extensions/*/src/Modules/*/*/Config/module.php',
            $rootClean . '/extensions/*/src/Modules/*/Config/module.php',
            $rootClean . '/extensions/*/tiers/*/Modules/*/*/Config/module.php',
            $rootClean . '/extensions/*/tiers/*/Modules/*/Config/module.php',
            $rootClean . '/extensions/*/overlay/Modules/*/*/Config/module.php',
            $rootClean . '/extensions/*/overlay/Modules/*/Config/module.php',
        ];
        $found = [];
        foreach ($patterns as $pattern) {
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
            if (is_array($raw) && ($raw['auto_install'] ?? true) === false) {
                return;
            }
            $manifest = $loader->loadFromFile($file);
            $modDir = dirname($file, 2);
            $ok = $manifest instanceof CrudModuleManifestInterface
                && self::isCompatibleWithProfile($manifest, $modDir, $projectRoot, $profile);
            if ($ok) {
                self::registerDiscoveredPackage($packages, $manifest, $modDir, $targetTier);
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
        $targetTier = AppTier::fromProfile($profile);
        if (!$targetTier->isPanel() && $manifest->isConfiguration()) {
            return false;
        }
        $allowed = $manifest->getAllowedProfiles();
        if (!empty($allowed)) {
            $lowerAllowed = array_map('strtolower', $allowed);
            return in_array('all', $lowerAllowed, true)
                || array_any($allowed, static fn(string $p): bool => AppTier::fromProfile($p) === $targetTier);
        }
        return self::isModulePathCompatibleWithTier($manifest, $moduleDir, $projectRoot, $targetTier);
    }

    private static function isModulePathCompatibleWithTier(
        CrudModuleManifestInterface $manifest, string $moduleDir, string $projectRoot, AppTier $targetTier
    ): bool {
        $normRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $normDir = str_replace('\\', '/', $moduleDir);
        $rel = ltrim(str_starts_with($normDir, $normRoot) ? substr($normDir, strlen($normRoot)) : $normDir, '/');
        if (preg_match('#^extensions/[^/]+/tiers/([^/]+)/Modules/#i', $rel, $tm) === 1) {
            return strtolower($tm[1]) === $targetTier->value;
        }
        $parts = explode('/', $rel);
        $modIdx = array_search('Modules', $parts, true);
        $ctxSeg = is_int($modIdx) ? ($parts[$modIdx + 1] ?? '') : ($parts[2] ?? '');
        $contextTier = AppTier::fromProfile(strtolower($ctxSeg));
        $blocksPanelCtx = $targetTier->isCrm()
            || (!$targetTier->isPanel() && !$targetTier->isHelpdesk() && !$targetTier->isShop());
        $isSystemHelpdesk = $manifest->getTier() === 'helpdesk' && str_starts_with($manifest->getName(), 'system_');

        return !($blocksPanelCtx && $contextTier->isPanel()) && match (true) {
            $targetTier->isPanel() && $contextTier->isCrm() => $isSystemHelpdesk,
            $targetTier->isHelpdesk() => $contextTier->isHelpdesk() || $isSystemHelpdesk,
            default => $contextTier === $targetTier || AppTier::fromProfile($manifest->getTier()) === $targetTier,
        };
    }

    /** @param array<string, bool> $alreadyExecutedSqlFiles */
    private static function deployModuleSql(
        PDO $pdo, string $moduleDir, CrudModuleManifestInterface $manifest, int $moduleId,
        ?DeferredRelationsManager $relationsManager = null, ?string $tablePrefix = null,
        array $alreadyExecutedSqlFiles = []
    ): void {
        $physicalFlags = ['schema' => false, 'sections' => false, 'fields' => false, 'filters' => false];
        self::processSqlFiles(
            $pdo, $moduleDir . '/Infrastructure/Sql', $relationsManager,
            $physicalFlags, $alreadyExecutedSqlFiles, $tablePrefix
        );

        if ($manifest instanceof ArchetypeModuleManifestInterface && $alreadyExecutedSqlFiles === []) {
            self::synthesizeArchetype($pdo, $manifest, $moduleId, $physicalFlags, $tablePrefix);
        }
    }

    /**
     * @param array{schema: bool, sections: bool, fields: bool, filters: bool} $physicalFlags
     * @param array<string, bool> $alreadyExecutedSqlFiles
     */
    private static function processSqlFiles(
        PDO $pdo, string $sqlDir, ?DeferredRelationsManager $relationsManager,
        array &$physicalFlags, array $alreadyExecutedSqlFiles = [], ?string $tablePrefix = null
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
            self::markPhysicalFlags($bName, $physicalFlags);
            if (!isset($alreadyExecutedSqlFiles[str_replace('\\', '/', $file)])) {
                self::executeSqlFile($pdo, $file, $tablePrefix);
            }
        }
    }

    /** @param array{schema: bool, sections: bool, fields: bool, filters: bool} $physicalFlags */
    private static function markPhysicalFlags(string $bName, array &$physicalFlags): void
    {
        if (str_contains($bName, 'schema') || str_contains($bName, 'table')) {
            $physicalFlags['schema'] = true;
        } elseif (str_contains($bName, 'metadata')) {
            $physicalFlags['sections'] = $physicalFlags['fields'] = $physicalFlags['filters'] = true;
        } elseif (str_contains($bName, 'sections')) {
            $physicalFlags['sections'] = true;
        } elseif (str_contains($bName, 'fields')) {
            $physicalFlags['fields'] = true;
        } elseif (str_contains($bName, 'filters')) {
            $physicalFlags['filters'] = true;
        }
    }

    /** @param array{schema: bool, sections: bool, fields: bool, filters: bool} $physicalFlags */
    private static function synthesizeArchetype(
        PDO $pdo, ArchetypeModuleManifestInterface $manifest, int $moduleId,
        array $physicalFlags, ?string $tablePrefix = null
    ): void {
        $hasArchetypeFields = !empty($manifest->getDeclaredFields());
        if (!$hasArchetypeFields && !empty($physicalFlags['schema'])) {
            return;
        }
        $compiler = new ModuleArchetypeCompiler($tablePrefix);
        if (empty($physicalFlags['schema']) && !$manifest->isSchemaLess()) {
            self::execIfNotEmpty($pdo, $compiler->compileSchemaDdl($manifest));
        }
        if (empty($physicalFlags['sections'])) {
            self::execIfNotEmpty($pdo, $compiler->compileSectionsSql($manifest, $moduleId));
        }
        if (empty($physicalFlags['fields']) && $hasArchetypeFields) {
            self::execIfNotEmpty($pdo, $compiler->compileFieldsSql($manifest, $moduleId));
        }
        if (empty($physicalFlags['filters']) && ($hasArchetypeFields || !empty($manifest->getDeclaredFilters()))) {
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
        if (!file_exists($filePath)) {
            return;
        }
        $sql = file_get_contents($filePath);
        if ($sql === false || trim($sql) === '') {
            return;
        }
        $cleanSql = SqlStatementSplitter::cleanComments($sql);
        $statements = SqlStatementSplitter::split($cleanSql);
        $transformer = $tablePrefix !== null ? new SqlPrefixTransformerService() : null;
        foreach ($statements as $statement) {
            $finalSql = $transformer !== null ? $transformer->transform($statement, $tablePrefix) : $statement;
            if ($tablePrefix !== null && AppTier::tryFromPrefix($tablePrefix) !== null) {
                TierDmlPrefixGuard::assertAllowed($finalSql, $tablePrefix, basename($filePath));
            }
            $pdo->exec($finalSql);
        }
    }
}
