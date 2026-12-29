<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Application\Service\ModuleArchetypeCompiler;
use App\Core\Module\Application\Service\ModuleManifestLoader;
use App\Core\Module\Domain\Contract\ArchetypeModuleManifestInterface;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Application\Policy\ProfileAllowListMatcher;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Service responsible for discovering and compiling module SQL datasets, supporting archetypes.
 */
final class ModuleDatasetResolver
{
    private const string SQL_GLOB_PATTERN = '/*.sql';

    public function __construct(
        private readonly ModuleManifestLoader $manifestLoader = new ModuleManifestLoader(),
        private readonly ?ModuleArchetypeCompiler $archetypeCompiler = null
    ) {
    }

    /**
     * @return array{
     *     schemas: list<string>, synthesized_schemas: list<string>,
     *     metas: list<string>, synthesized_metas: list<string>
     * }
     */
    public function resolveModuleDatasets(string $rootDir, string $profile): array
    {
        $moduleDirs = self::collectCandidateModuleDirs($rootDir, $profile);

        $schemas = [];
        $synthesizedSchemas = [];
        $metas = [];
        $synthesizedMetas = [];

        foreach ($moduleDirs as $modDir) {
            [$allowed, $manifest] = $this->inspectModuleCandidate($modDir, $rootDir, $profile);
            if (!$allowed) {
                continue;
            }

            $presenceFlags = $this->collectSqlFiles($modDir . '/Infrastructure/Sql', $profile, $schemas, $metas);

            if ($manifest instanceof ArchetypeModuleManifestInterface) {
                $compiler = $this->archetypeCompiler ?? new ModuleArchetypeCompiler(
                    TierRegistry::descriptor($profile, $rootDir)->prefix ?? AppTier::tryFromProfile($profile)?->prefix()
                );
                $this->synthesizeArchetype(
                    $compiler, $manifest, $presenceFlags, $synthesizedSchemas, $synthesizedMetas
                );
            }
        }

        return [
            'schemas' => array_values(array_unique($schemas)),
            'synthesized_schemas' => $synthesizedSchemas,
            'metas' => array_values(array_unique($metas)),
            'synthesized_metas' => $synthesizedMetas,
        ];
    }

    /** @return list<string> */
    private static function collectCandidateModuleDirs(string $rootDir, string $profile): array
    {
        $bases = [
            $rootDir . '/src/Modules',
            $rootDir . '/extensions/*/src/Modules',
            $rootDir . '/extensions/*/overlay/Modules',
            ...TierRegistry::extensionTierModuleDirs($rootDir, $profile),
        ];
        $dirs = [];
        foreach ($bases as $base) {
            foreach (['/*/*/*', '/*/*', '/*'] as $depth) {
                array_push($dirs, ...(glob($base . $depth, GLOB_ONLYDIR) ?: []));
            }
        }
        $unique = array_unique($dirs);
        natsort($unique);

        return array_values($unique);
    }

    /** @return array{0: bool, 1: mixed} */
    private function inspectModuleCandidate(string $modDir, string $rootDir, string $profile): array
    {
        $mFile = $modDir . '/Config/module.php';
        if (!file_exists($mFile) && !is_dir($modDir . '/Infrastructure/Sql')) {
            return [false, null];
        }
        $rawManifest = file_exists($mFile) ? (static fn(string $f): mixed => include $f)($mFile) : null;
        if (is_array($rawManifest) && ($rawManifest['auto_install'] ?? true) === false) {
            return [false, null];
        }
        $isSchemaOnly = is_array($rawManifest) && ($rawManifest['schema_only'] ?? false) === true;
        $manifest = (!$isSchemaOnly && file_exists($mFile)) ? $this->loadManifestSafe($mFile, $rawManifest) : null;

        return [
            $isSchemaOnly
                ? $this->isDirectoryAllowedForProfile($modDir, $rootDir, $profile, null)
                : $this->isModuleAllowed($manifest, $modDir, $rootDir, $profile, $rawManifest),
            $manifest,
        ];
    }

    /**
     * @param list<string> $schemas
     * @param list<string> $metas
     * @return array{bool, bool, bool, bool}
     */
    private function collectSqlFiles(string $sqlDir, string $profile, array &$schemas, array &$metas): array
    {
        if (!is_dir($sqlDir)) {
            return [false, false, false, false];
        }
        $allSql = glob($sqlDir . self::SQL_GLOB_PATTERN) ?: [];
        natsort($allSql);
        [$sFiles, $mFiles] = [[], []];
        foreach ($allSql as $sqlFile) {
            if ($this->isSchemaDdlFile($sqlFile)) {
                $sFiles[] = $sqlFile;
            } elseif ($this->isSqlFileAllowedForProfile($sqlFile, $profile)) {
                $mFiles[] = $sqlFile;
            }
        }
        if ($sFiles !== []) {
            $schemas = [...$schemas, ...$sFiles];
        }
        [$hasSchema, $hasSections, $hasFields, $hasFilters] = [$sFiles !== [], false, false, false];
        foreach ($mFiles as $mF) {
            $bName = strtolower(basename($mF));
            $hasSections = $hasSections || str_contains($bName, 'sections');
            $hasFields = $hasFields || str_contains($bName, 'fields');
            $hasFilters = $hasFilters || str_contains($bName, 'filters');
            if (str_contains($bName, 'metadata')) {
                $this->detectMetadataFileCapabilities($mF, $hasSchema, $hasSections, $hasFields, $hasFilters);
            }
            $metas[] = $mF;
        }

        return [$hasSchema, $hasSections, $hasFields, $hasFilters];
    }

    private function isSchemaDdlFile(string $filePath): bool
    {
        if (str_contains(strtolower(basename($filePath)), 'schema')) {
            return true;
        }
        $content = $this->readFileQuietly($filePath);

        return $content !== ''
            && stripos($content, 'CREATE TABLE') !== false
            && stripos($content, 'core_field_records') === false
            && stripos($content, 'core_section_records') === false
            && stripos($content, 'core_filter_records') === false;
    }

    private function detectMetadataFileCapabilities(
        string $filePath,
        bool &$hasSchema,
        bool &$hasSections,
        bool &$hasFields,
        bool &$hasFilters,
    ): void {
        $content = $this->readFileQuietly($filePath);
        if ($content === '') {
            return;
        }
        $hasSchema = $hasSchema || stripos($content, 'CREATE TABLE') !== false;
        $hasSections = $hasSections || stripos($content, 'core_section_records') !== false;
        $hasFields = $hasFields || stripos($content, 'core_field_records') !== false;
        $hasFilters = $hasFilters || stripos($content, 'core_filter_records') !== false;
    }

    private function readFileQuietly(string $filePath): string
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return '';
        }
        set_error_handler(static fn(): bool => true);
        try {
            $raw = file_get_contents($filePath);
        } finally {
            restore_error_handler();
        }

        return is_string($raw) ? $raw : '';
    }

    /**
     * @param array{bool, bool, bool, bool} $presenceFlags
     * @param list<string>                  $synthesizedSchemas
     * @param list<string>                  $synthesizedMetas
     */
    private function synthesizeArchetype(
        ModuleArchetypeCompiler $compiler,
        ArchetypeModuleManifestInterface $manifest,
        array $presenceFlags,
        array &$synthesizedSchemas,
        array &$synthesizedMetas
    ): void {
        [$hasPhysicalSchema, $hasPhysicalSections, $hasPhysicalFields, $hasPhysicalFilters] = $presenceFlags;
        $modId = $manifest->getId() ?? 999;

        if (!$hasPhysicalSchema && !$manifest->isSchemaLess()) {
            $synthesizedSchemas[] = $compiler->compileSchemaDdl($manifest);
        }

        if (!$hasPhysicalSections) {
            $synthesizedMetas[] = $compiler->compileSectionsSql($manifest, $modId);
        }

        if (!$hasPhysicalFields && !empty($manifest->getDeclaredFields())) {
            $synthesizedMetas[] = $compiler->compileFieldsSql($manifest, $modId);
        }

        if (!$hasPhysicalFilters) {
            $synthesizedMetas[] = $compiler->compileFiltersSql($manifest, $modId);
        }
    }

    private function loadManifestSafe(string $mFile, mixed $rawFallback = null): mixed
    {
        try {
            return $this->manifestLoader->loadFromFile($mFile);
        } catch (\Exception $e) {
            error_log('Manifest load failed: ' . $e->getMessage());
            return $rawFallback ?? (static fn(string $f): mixed => include $f)($mFile);
        }
    }

    private function isModuleAllowed(
        mixed $manifest,
        string $modDir,
        string $rootDir,
        string $profile,
        mixed $rawManifest = null,
    ): bool {
        if ($manifest instanceof CrudModuleManifestInterface) {
            return \App\Core\Module\Application\Service\ModuleAutoRegistrar::isCompatibleWithProfile(
                $manifest,
                $modDir,
                $rootDir,
                $profile
            );
        }
        $metaArr = is_array($rawManifest) ? $rawManifest : null;
        if (is_array($manifest)) {
            $metaArr = $manifest;
        }
        $targetTier = AppTier::tryFromProfile($profile);
        $isConfig = is_array($metaArr) && !empty($metaArr['is_configuration']);
        if ($isConfig && $targetTier !== null && !$targetTier->isControlPlane()) {
            return false;
        }
        $allowed = is_array($metaArr)
            ? (array) ($metaArr['profiles'] ?? $metaArr['allowed_profiles'] ?? [])
            : [];

        return $allowed !== []
            ? ProfileAllowListMatcher::isAllowed($allowed, $profile, false, false)
            : $this->isDirectoryAllowedForProfile($modDir, $rootDir, $profile, $metaArr ?? $manifest);
    }

    private function isDirectoryAllowedForProfile(
        string $modDir,
        string $rootDir,
        string $profile,
        mixed $manifest = null,
    ): bool {
        $normMod = str_replace('\\', '/', $modDir);
        $normRoot = rtrim(str_replace('\\', '/', $rootDir), '/');
        $relDir = ltrim(str_starts_with($normMod, $normRoot) ? substr($normMod, strlen($normRoot)) : $normMod, '/');
        $tier = AppTier::fromProfile($profile);
        $rawBase = basename($normMod);
        $snakeBase = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $rawBase));
        $modName = is_array($manifest) && isset($manifest['name'])
            ? strtolower(trim((string) $manifest['name']))
            : $snakeBase;

        $expectedSlug = TierRegistry::descriptor($profile, $rootDir)->name ?? strtolower(trim($profile));
        $coreFolderTier = self::resolveCoreThreeLevelFolderSlug($relDir, $rootDir);

        return match (true) {
            preg_match('#^(?:extensions/[^/]+/tiers|profiles)/([^/]+)/Modules/#i', $relDir, $tm) === 1 =>
                strtolower($tm[1]) === $expectedSlug,
            str_starts_with($relDir, 'extensions/') => self::matchesExtensionOverlaySubtree($relDir, $tier),
            $coreFolderTier !== null => $coreFolderTier === $expectedSlug,
            TierRegistry::discoverPhysical($rootDir) === [] => $tier->isControlPlane()
                ? (!str_contains('/' . $relDir . '/', '/Modules/Workspace/')
                    && !str_contains('/' . $relDir . '/', '/Modules/User/'))
                : (!str_contains('/' . $relDir . '/', '/Modules/Panel/')
                    && !str_contains('/' . $relDir . '/', '/Modules/Admin/')),
            default => $tier->isControlPlane()
                ? (!str_contains('/' . $relDir . '/', '/Modules/Workspace/')
                    && !str_contains('/' . $relDir . '/', '/Modules/User/'))
                : (TierAccessPolicy::allowsModule($tier, $modName, $rootDir)
                    || TierAccessPolicy::allowsModule($tier, strtolower($rawBase), $rootDir)
                    || ($manifest === null && self::hasManifestlessTierSchema($normMod, $tier))),
        };
    }

    private static function resolveCoreThreeLevelFolderSlug(string $relDir, string $rootDir): ?string
    {
        if (preg_match('#^src/Modules/([^/]+)/[^/]+/[^/]+#', $relDir, $cm) !== 1) {
            return null;
        }

        return TierRegistry::descriptor(strtolower($cm[1]), $rootDir)?->name;
    }

    private static function hasManifestlessTierSchema(string $normMod, AppTier $tier): bool
    {
        $schemaPath = $normMod . '/Infrastructure/Sql/01_schema.sql';
        if (!is_file($schemaPath)) {
            return false;
        }
        $pattern = '/CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?' . preg_quote($tier->prefix(), '/') . '/i';

        return preg_match($pattern, (string) file_get_contents($schemaPath)) === 1;
    }

    private static function matchesExtensionOverlaySubtree(string $relDir, AppTier $tier): bool
    {
        return match (true) {
            str_contains($relDir, '/Modules/Panel/'),
            str_contains($relDir, '/Modules/Admin/'),
            str_contains($relDir, '/Modules/Platform/') => $tier->isControlPlane(),
            str_contains($relDir, '/Modules/Cms/'),
            str_contains($relDir, '/Modules/Shop/') => TierAccessPolicy::hasCapability($tier, 'cms'),
            str_contains($relDir, '/Modules/Workspace/'),
            str_contains($relDir, '/Modules/User/') => $tier->hasCapability('workspace'),
            default => $tier->isControlPlane(),
        };
    }

    /** Determines whether an SQL file is intended for the target installation profile. */
    public static function isSqlFileAllowedForProfile(string $filePath, string $profile): bool
    {
        $baseName = strtolower((string) pathinfo($filePath, PATHINFO_FILENAME));
        $tier = AppTier::fromProfile($profile);
        $customMatch = self::matchRegisteredTierSqlSuffix($baseName, $tier);
        if ($customMatch !== null) {
            return $customMatch;
        }

        return match (true) {
            self::hasTierSuffix($baseName, 'crm') || self::hasTierSuffix($baseName, 'user') =>
                $tier->hasCapability('workspace'),
            self::hasTierSuffix($baseName, 'platform') || self::hasTierSuffix($baseName, 'admin') =>
                $tier->isControlPlane(),
            self::hasTierSuffix($baseName, 'shop') => $tier->hasCapability('cms'),
            default => true,
        };
    }

    private static function matchRegisteredTierSqlSuffix(string $baseName, AppTier $tier): ?bool
    {
        foreach (TierRegistry::all() as $desc) {
            if (self::hasTierSuffix($baseName, $desc->name)) {
                return $tier->value === $desc->name;
            }
        }

        return null;
    }

    private static function hasTierSuffix(string $baseName, string $suffix): bool
    {
        return str_ends_with($baseName, '_' . $suffix) || str_contains($baseName, '_' . $suffix . '_');
    }
}

