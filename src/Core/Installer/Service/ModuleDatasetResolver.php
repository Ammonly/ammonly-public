<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Application\Service\ModuleArchetypeCompiler;
use App\Core\Module\Application\Service\ModuleManifestLoader;
use App\Core\Module\Domain\Contract\ArchetypeModuleManifestInterface;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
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
        private readonly ModuleArchetypeCompiler $archetypeCompiler = new ModuleArchetypeCompiler()
    ) {
    }

    /**
     * Resolves all module SQL schemas, metadata, and synthesized archetype statements.
     *
     * @param string $rootDir
     * @param string $profile
     * @return array{
     *     schemas: list<string>,
     *     synthesized_schemas: list<string>,
     *     metas: list<string>,
     *     synthesized_metas: list<string>
     * }
     */
    public function resolveModuleDatasets(string $rootDir, string $profile): array
    {
        $extTierModDirs = [];
        foreach (TierRegistry::extensionTierModuleDirs($rootDir, $profile) as $tierModsRoot) {
            array_push(
                $extTierModDirs,
                ...(glob($tierModsRoot . '/*/*', GLOB_ONLYDIR) ?: []),
                ...(glob($tierModsRoot . '/*', GLOB_ONLYDIR) ?: [])
            );
        }
        $moduleDirs = array_unique([
            ...(glob($rootDir . '/src/Modules/*/*', GLOB_ONLYDIR) ?: []),
            ...(glob($rootDir . '/src/Modules/*', GLOB_ONLYDIR) ?: []),
            ...(glob($rootDir . '/extensions/*/src/Modules/*/*', GLOB_ONLYDIR) ?: []),
            ...(glob($rootDir . '/extensions/*/src/Modules/*', GLOB_ONLYDIR) ?: []),
            ...(glob($rootDir . '/extensions/*/overlay/Modules/*/*', GLOB_ONLYDIR) ?: []),
            ...(glob($rootDir . '/extensions/*/overlay/Modules/*', GLOB_ONLYDIR) ?: []),
            ...$extTierModDirs,
        ]);
        natsort($moduleDirs);

        $schemas = [];
        $synthesizedSchemas = [];
        $metas = [];
        $synthesizedMetas = [];

        foreach ($moduleDirs as $modDir) {
            [$allowed, $manifest] = $this->inspectModuleCandidate($modDir, $rootDir, $profile);
            if (!$allowed) {
                continue;
            }

            [$hasPhysicalSchema, $hasPhysicalSections, $hasPhysicalFields, $hasPhysicalFilters] =
                $this->collectSqlFiles($modDir . '/Infrastructure/Sql', $profile, $schemas, $metas);

            if ($manifest instanceof ArchetypeModuleManifestInterface) {
                $this->synthesizeArchetype(
                    $manifest,
                    $hasPhysicalSchema,
                    $hasPhysicalSections,
                    $hasPhysicalFields,
                    $hasPhysicalFilters,
                    $synthesizedSchemas,
                    $synthesizedMetas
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

    /** @return array{0: bool, 1: mixed} */
    private function inspectModuleCandidate(string $modDir, string $rootDir, string $profile): array
    {
        $mFile = $modDir . '/Config/module.php';
        $rawManifest = file_exists($mFile) ? (static fn(string $f): mixed => include $f)($mFile) : null;
        if (is_array($rawManifest) && ($rawManifest['auto_install'] ?? true) === false) {
            return [false, null];
        }
        $manifest = file_exists($mFile) ? $this->loadManifestSafe($mFile, $rawManifest) : null;

        return [$this->isModuleAllowed($manifest, $modDir, $rootDir, $profile), $manifest];
    }

    /**
     * Inspects physical SQL files in module directory.
     *
     * @param string $sqlDir Target SQL directory.
     * @param string $profile Active profile name.
     * @param list<string> $schemas Accumulated schema file paths.
     * @param list<string> $metas Accumulated metadata file paths.
     * @return array{bool, bool, bool, bool} Physical presence flags [schema, sections, fields, filters].
     */
    private function collectSqlFiles(
        string $sqlDir,
        string $profile,
        array &$schemas,
        array &$metas
    ): array {
        if (!is_dir($sqlDir)) {
            return [false, false, false, false];
        }

        $allSql = glob($sqlDir . self::SQL_GLOB_PATTERN) ?: [];
        natsort($allSql);
        $sFiles = [];
        $mFiles = [];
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

        $hasSchema = !empty($sFiles);
        $hasSections = false;
        $hasFields = false;
        $hasFilters = false;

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
     * @param list<string> $synthesizedSchemas
     * @param list<string> $synthesizedMetas
     */
    private function synthesizeArchetype(
        ArchetypeModuleManifestInterface $manifest,
        bool $hasPhysicalSchema,
        bool $hasPhysicalSections,
        bool $hasPhysicalFields,
        bool $hasPhysicalFilters,
        array &$synthesizedSchemas,
        array &$synthesizedMetas
    ): void {
        $modId = $manifest->getId() ?? 999;

        if (!$hasPhysicalSchema && !$manifest->isSchemaLess()) {
            $synthesizedSchemas[] = $this->archetypeCompiler->compileSchemaDdl($manifest);
        }

        if (!$hasPhysicalSections) {
            $synthesizedMetas[] = $this->archetypeCompiler->compileSectionsSql($manifest, $modId);
        }

        if (!$hasPhysicalFields && !empty($manifest->getDeclaredFields())) {
            $synthesizedMetas[] = $this->archetypeCompiler->compileFieldsSql($manifest, $modId);
        }

        if (!$hasPhysicalFilters) {
            $synthesizedMetas[] = $this->archetypeCompiler->compileFiltersSql($manifest, $modId);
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

    private function isModuleAllowed(mixed $manifest, string $modDir, string $rootDir, string $profile): bool
    {
        $targetTier = AppTier::tryFromProfile($profile);
        $isConfig = ($manifest instanceof CrudModuleManifestInterface && $manifest->isConfiguration())
            || (is_array($manifest) && !empty($manifest['is_configuration']));
        if ($isConfig && $targetTier !== null && !$targetTier->isPanel()) {
            return false;
        }
        $allowed = match (true) {
            $manifest instanceof CrudModuleManifestInterface => $manifest->getAllowedProfiles(),
            is_array($manifest) => (array) ($manifest['profiles'] ?? $manifest['allowed_profiles'] ?? []),
            default => null,
        };
        if (!empty($allowed)) {
            return $this->matchesExplicitAllowedProfiles($allowed, $profile);
        }

        return $this->isDirectoryAllowedForProfile($modDir, $rootDir, $profile);
    }

    /** @param array<int|string, mixed> $allowed */
    private function matchesExplicitAllowedProfiles(array $allowed, string $profile): bool
    {
        $lowerAllowed = array_map(static fn(mixed $p): string => strtolower((string) $p), $allowed);
        $targetTier = AppTier::tryFromProfile($profile);

        return in_array('all', $lowerAllowed, true)
            || in_array(strtolower($profile), $lowerAllowed, true)
            || ($targetTier !== null && array_any(
                $lowerAllowed,
                static fn(string $p): bool => AppTier::tryFromProfile($p) === $targetTier
            ));
    }

    private function isDirectoryAllowedForProfile(string $modDir, string $rootDir, string $profile): bool
    {
        $normMod = str_replace('\\', '/', $modDir);
        $normRoot = rtrim(str_replace('\\', '/', $rootDir), '/');
        $relDir = ltrim(str_starts_with($normMod, $normRoot) ? substr($normMod, strlen($normRoot)) : $normMod, '/');
        if (preg_match('#^extensions/[^/]+/tiers/([^/]+)/Modules/#i', $relDir, $tm) === 1) {
            $desc = TierRegistry::descriptor($profile, $rootDir);

            return strtolower($tm[1]) === ($desc !== null ? $desc->name : strtolower(trim($profile)));
        }
        $parts = explode('/', $relDir);
        $modIdx = array_search('Modules', $parts, true);
        $ctxIdx = is_int($modIdx) ? ($modIdx + 1) : 2;
        $ctx = strtolower($parts[$ctxIdx] ?? '');
        $tier = AppTier::fromProfile($profile);
        $blocksAdmin = $tier->isCrm() || (!$tier->isPanel() && !$tier->isHelpdesk() && !$tier->isShop());

        $isBlocked = isset($parts[$ctxIdx + 1])
            && (($ctx === 'user' && $tier->isPanel()) || ($ctx === 'admin' && $blocksAdmin));

        return !$isBlocked;
    }

    /** Determines whether an SQL file is intended for the target installation profile. */
    public static function isSqlFileAllowedForProfile(string $filePath, string $profile): bool
    {
        $baseName = strtolower((string) pathinfo($filePath, PATHINFO_FILENAME));
        $tier = AppTier::fromProfile($profile);
        $customMatch = self::matchCustomTierSqlSuffix($baseName, $tier);
        if ($customMatch !== null) {
            return $customMatch;
        }

        return match (true) {
            self::hasTierSuffix($baseName, 'crm') || self::hasTierSuffix($baseName, 'user') => $tier->isCrm(),
            self::hasTierSuffix($baseName, 'panel') || self::hasTierSuffix($baseName, 'platform') => $tier->isPanel(),
            self::hasTierSuffix($baseName, 'helpdesk')
                || self::hasTierSuffix($baseName, 'tenant') => $tier->isHelpdesk(),
            self::hasTierSuffix($baseName, 'shop') => $tier->isShop(),
            self::hasTierSuffix($baseName, 'admin') => $tier->isPanel() || $tier->isHelpdesk(),
            default => true,
        };
    }

    private static function matchCustomTierSqlSuffix(string $baseName, AppTier $tier): ?bool
    {
        foreach (TierRegistry::all() as $desc) {
            if (
                !in_array($desc->name, ['panel', 'helpdesk', 'crm', 'shop'], true)
                && self::hasTierSuffix($baseName, $desc->name)
            ) {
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

