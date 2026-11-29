<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Api\Domain\Repository\TierApiMetadataCatalogRepositoryInterface;
use App\Core\Api\Infrastructure\Repository\SqlTierApiMetadataCatalogRepository;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Level-1 Metadata-Driven Tier API Compiler (`TierApiCompilerService`).
 *
 * Compiles `System`, `User`, and `Guest` API methods strictly from installed active
 * modules, capability flags, actions, and fields on a tier, persists the catalog via
 * {@see TierApiMetadataCatalogRepositoryInterface}, disables removed/inactive module
 * endpoints immediately, and writes a TUF-signed `0600` manifest.
 *
 * @package App\Core\Api\Application\Compiler
 */
final class TierApiCompilerService
{
    private const int DEFAULT_MANIFEST_TTL_SECONDS = 86400;

    private readonly TierApiMetadataCatalogRepositoryInterface $catalogRepository;
    private readonly TierMetadataSnapshotLoader $snapshotLoader;
    private readonly CorePlaneMethodGenerator $coreGenerator;
    private readonly ModulePlaneMethodGenerator $moduleGenerator;
    private readonly CompiledApiManifestSigner $manifestSigner;
    private readonly string $cacheBaseDir;

    public function __construct(
        PDO|TierApiMetadataCatalogRepositoryInterface $catalogSource,
        ?string $projectRoot = null,
        ?CompiledApiManifestSigner $manifestSigner = null,
        ?string $cacheBaseDir = null,
    ) {
        $root = $projectRoot ?? dirname(__DIR__, 5);
        $this->catalogRepository = $catalogSource instanceof PDO
            ? new SqlTierApiMetadataCatalogRepository($catalogSource)
            : $catalogSource;
        $this->snapshotLoader = new TierMetadataSnapshotLoader($this->catalogRepository, $root);
        $this->coreGenerator = new CorePlaneMethodGenerator();
        $this->moduleGenerator = new ModulePlaneMethodGenerator();
        $this->cacheBaseDir = rtrim(
            str_replace('\\', '/', $cacheBaseDir ?? ($root . '/storage/cache')),
            '/'
        );
        $this->manifestSigner = $manifestSigner ?? new CompiledApiManifestSigner(null, $this->cacheBaseDir);
    }

    /**
     * Compiles, signs, and persists the Level-1 API manifest for a single tier.
     */
    public function compileTier(AppTier $tier, ?int $now = null, bool $persistSqlCatalog = true): TierCompiledManifest
    {
        $ts = $now ?? time();
        $snapshot = $this->snapshotLoader->loadForTier($tier);
        $activeModules = [];
        foreach ($snapshot['modules'] as $modRow) {
            $name = trim((string) ($modRow['name'] ?? ''));
            if ($name !== '') {
                $activeModules[] = $name;
            }
        }

        $methodsByCode = [];
        foreach ($this->coreGenerator->generate($tier, $activeModules) as $coreMethod) {
            $methodsByCode[$coreMethod->methodCode] = $coreMethod;
        }

        foreach ($snapshot['modules'] as $modRow) {
            $modName = trim((string) ($modRow['name'] ?? ''));
            $generated = $this->moduleGenerator->generateForModule(
                $tier,
                $modRow,
                $snapshot['actions_by_module'][$modName] ?? [],
                $snapshot['global_actions'],
                $snapshot['fields_by_module'][$modName] ?? [],
                $snapshot['custom_module_apis'][$modName] ?? [],
            );
            foreach ($generated as $methodDef) {
                $methodsByCode[$methodDef->methodCode] = $methodDef;
            }
        }

        $epoch = $this->bumpTierEpoch($tier);
        $disabledModules = $snapshot['disabled_modules'] ?? [];
        $provisional = new TierCompiledManifest(
            tier:                 $tier,
            epoch:                $epoch,
            compiledAt:           $ts,
            expiresAt:            $ts + self::DEFAULT_MANIFEST_TTL_SECONDS,
            methodsByCode:        $methodsByCode,
            moduleFieldsByModule: $snapshot['fields_by_module'],
            activeModules:        $activeModules,
            disabledModules:      $disabledModules,
        );

        $signature = $this->manifestSigner->writeSignedPhpFile(
            $this->manifestFilePath($tier),
            $provisional->toUnsignedPayloadArray()
        );
        if ($persistSqlCatalog) {
            $this->catalogRepository->persistTierMethods($tier, $methodsByCode);
        }

        return new TierCompiledManifest(
            tier:                 $tier,
            epoch:                $epoch,
            compiledAt:           $ts,
            expiresAt:            $ts + self::DEFAULT_MANIFEST_TTL_SECONDS,
            methodsByCode:        $methodsByCode,
            moduleFieldsByModule: $snapshot['fields_by_module'],
            activeModules:        $activeModules,
            signature:            $signature,
            disabledModules:      $disabledModules,
        );
    }

    /**
     * Loads verified Level-1 manifest from disk or recompiles automatically when stale/tampered.
     */
    public function loadOrCompile(AppTier $tier, ?int $now = null): TierCompiledManifest
    {
        $ts = $now ?? time();
        $expectedEpoch = $this->readCurrentTierEpoch($tier);
        $cached = $this->manifestSigner->loadOrHydrateVerifiedObject(
            $this->manifestFilePath($tier),
            $ts,
            static fn(array $raw): TierCompiledManifest => TierCompiledManifest::fromCompiledArray($raw),
            static fn(object $m): bool => $m instanceof TierCompiledManifest
                && $m->tier->value === $tier->value
                && $m->isFresh($expectedEpoch, $ts)
        );
        if ($cached instanceof TierCompiledManifest) {
            return $cached;
        }

        return $this->compileTier($tier, $ts, false);
    }

    /**
     * Returns the current monotonic `tier_api_epoch` for a tier.
     */
    public function readCurrentTierEpoch(AppTier $tier): int
    {
        $safeEpochFile = SafeStoragePathResolver::resolve(
            $this->cacheBaseDir,
            'tier_' . $tier->value . '/tier_api_epoch.txt'
        );
        if ($safeEpochFile === null || !is_readable($safeEpochFile)) {
            return 1;
        }
        $raw = trim((string) file_get_contents($safeEpochFile));

        return ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : 1;
    }

    public function manifestFilePath(AppTier $tier): string
    {
        return $this->cacheBaseDir . '/tier_' . $tier->value . '/compiled_api_manifest.php';
    }

    private function bumpTierEpoch(AppTier $tier): int
    {
        $current = $this->readCurrentTierEpoch($tier);
        $safePath = $this->resolveWritableEpochPath($tier);
        $handle = ($safePath !== null && is_writable(dirname($safePath))) ? fopen($safePath, 'c+') : false;
        if ($safePath === null || $handle === false) {
            error_log('[TierApiCompilerService] Unable to open writable epoch file for tier: ' . $tier->value);

            return $current;
        }

        try {
            flock($handle, LOCK_EX);
            rewind($handle);
            $raw = trim((string) stream_get_contents($handle));
            $latest = ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : 1;
            $next = $latest + 1;
            rewind($handle);
            ftruncate($handle, 0);
            $written = fwrite($handle, (string) $next);
            fflush($handle);
            if ($written === false) {
                error_log('[TierApiCompilerService] Failed to write epoch file: ' . $safePath);
                $next = $latest;
            } else {
                chmod($safePath, 0600);
            }

            return $next;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function resolveWritableEpochPath(AppTier $tier): ?string
    {
        $tierDir = $this->cacheBaseDir . '/tier_' . $tier->value;
        if (!is_dir($tierDir)) {
            $parent = is_dir($this->cacheBaseDir) ? $this->cacheBaseDir : dirname($this->cacheBaseDir);
            if (!is_dir($parent) || !is_writable($parent) || (!mkdir($tierDir, 0700, true) && !is_dir($tierDir))) {
                return null;
            }
        }

        return SafeStoragePathResolver::resolveWritable(
            $this->cacheBaseDir,
            'tier_' . $tier->value . '/tier_api_epoch.txt'
        );
    }
}
