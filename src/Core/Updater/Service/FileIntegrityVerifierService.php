<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Security\InstalledTrustChainVerifier;
use App\Core\Updater\Security\ZipSecurityGuard;
use Exception;
use PDO;

/**
 * Verifies on-disk SHA-256 file integrity (`dm-verity` analogue) against the signed installed release manifest,
 * root-signed TUF keyring rotations, and signed active manual hotfix manifests (`{prefix}core_system_patches`).
 *
 * @phpstan-type IntegrityReport array{
 *     tier: string,
 *     baseline_available: bool,
 *     baseline_version: ?string,
 *     active_hotfixes_count: int,
 *     verified_files: int,
 *     modified_files: list<string>,
 *     missing_files: list<string>,
 *     overridden_by_hotfix: list<string>,
 *     healthy: bool
 * }
 * @phpstan-type HotfixOverrideItem array{sha256: ?string, deleted: bool, valid: bool}
 * @package App\Core\Updater\Service
 */
final readonly class FileIntegrityVerifierService
{
    /** @var list<string> Non-runtime root distribution metadata omitted from isolated container mounts. */
    private const array CONTAINER_OPTIONAL_ROOT_FILES = [
        '.dockerignore', 'AGENTS.md', 'CHANGELOG.md', 'CODE_OF_CONDUCT.md', 'CONTRIBUTING.md', 'DEPLOYMENT.md',
        'Dockerfile', 'EXTENDING.md', 'LICENSE.md', 'README.md', 'SECURITY.md', 'SUPPORT.md',
        'composer.json', 'composer.lock', 'install.sh', 'sbom.cdx.json', '.gitattributes', '.gitignore',
    ];
    private const string REL_LIVE_KEYRING = 'config/updater/keyring.json';
    private const string REL_BOOT_KEYRING = 'config/updater/tuf_bootstrap_keyring.json';

    private bool $isContainerRuntime;
    private InstalledTrustChainVerifier $trustVerifier;

    public function __construct(
        private string $projectRoot,
        private ?PDO $pdo = null,
        private ZipSecurityGuard $securityGuard = new ZipSecurityGuard(),
        ?bool $isContainerRuntime = null,
        ?KeyRingInterface $keyRing = null,
        private ?bool $requireSignedBaseline = null,
    ) {
        $this->isContainerRuntime = $isContainerRuntime
            ?? (is_file('/.dockerenv') || is_file('/run/.containerenv'));
        $this->trustVerifier = new InstalledTrustChainVerifier($projectRoot, $keyRing, $requireSignedBaseline);
    }

    /** @return IntegrityReport */
    public function verify(?AppTier $explicitTier = null): array
    {
        $stateService = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $explicitTier);
        $tier = $stateService->getActiveTier();
        $manifest = $stateService->loadInstalledManifest();
        [$trustedRing, $keyringTampered] = $this->trustVerifier->resolveTrustedKeyRing();
        [$hotfixOverrides, $activeHotfixCount] = $this->trustVerifier
            ->collectActiveHotfixOverrides($this->pdo, $tier, $trustedRing);

        if ($manifest === null) {
            return [
                'tier'                  => $tier->value,
                'baseline_available'    => false,
                'baseline_version'      => $stateService->resolveCurrentVersion(),
                'active_hotfixes_count' => $activeHotfixCount,
                'verified_files'        => 0,
                'modified_files'        => $keyringTampered ? [self::REL_LIVE_KEYRING] : [],
                'missing_files'         => [],
                'overridden_by_hotfix'  => array_keys($hotfixOverrides),
                'healthy'               => !$keyringTampered,
            ];
        }

        $mustVerifyBaseline = $trustedRing !== null || $this->requireSignedBaseline === true;
        if ($mustVerifyBaseline && !$this->trustVerifier->isManifestSignatureTrusted(
            $manifest,
            $trustedRing,
            [KeyRingEntryDto::ROLE_RELEASE]
        )) {
            $badFiles = ['storage/updates/installed_manifest_' . $tier->value . '.json'];
            if ($keyringTampered) {
                $badFiles[] = self::REL_LIVE_KEYRING;
            }
            sort($badFiles);

            return [
                'tier'                  => $tier->value,
                'baseline_available'    => true,
                'baseline_version'      => $manifest->version,
                'active_hotfixes_count' => $activeHotfixCount,
                'verified_files'        => 0,
                'modified_files'        => $badFiles,
                'missing_files'         => [],
                'overridden_by_hotfix'  => [],
                'healthy'               => false,
            ];
        }

        return $this->verifyAgainstManifest($tier, $manifest, $hotfixOverrides, $activeHotfixCount, $keyringTampered);
    }

    /**
     * @param array<string, HotfixOverrideItem> $hotfixOverrides
     * @return IntegrityReport
     */
    private function verifyAgainstManifest(
        AppTier $tier,
        UpdateManifestDto $manifest,
        array $hotfixOverrides,
        int $activeHotfixCount,
        bool $keyringTampered,
    ): array {
        $counters = [
            'verified'   => 0,
            'modified'   => $keyringTampered ? [self::REL_LIVE_KEYRING] : [],
            'missing'    => [],
            'overridden' => [],
        ];
        /** @var array<string, true> $checkedHotfixPaths */
        $checkedHotfixPaths = [];

        foreach ($manifest->filesAddOrUpdate as $item) {
            $relPath = ltrim(str_replace('\\', '/', $item['target_path']), '/');
            if ($relPath === '') {
                continue;
            }
            if (isset($hotfixOverrides[$relPath])) {
                $checkedHotfixPaths[$relPath] = true;
            }
            if ($keyringTampered && $relPath === self::REL_LIVE_KEYRING) {
                $counters['modified'][] = self::REL_LIVE_KEYRING;
                continue;
            }
            $this->recordManifestItemStatus($relPath, strtolower(trim($item['sha256'])), $hotfixOverrides, $counters);
        }

        $this->recordDeletedAndUncheckedHotfixStatuses($manifest, $hotfixOverrides, $checkedHotfixPaths, $counters);

        sort($counters['modified']);
        sort($counters['missing']);
        sort($counters['overridden']);
        $modUnique = array_values(array_unique($counters['modified']));
        $missUnique = array_values(array_unique($counters['missing']));

        return [
            'tier'                  => $tier->value,
            'baseline_available'    => true,
            'baseline_version'      => $manifest->version,
            'active_hotfixes_count' => $activeHotfixCount,
            'verified_files'        => $counters['verified'],
            'modified_files'        => $modUnique,
            'missing_files'         => $missUnique,
            'overridden_by_hotfix'  => array_values(array_unique($counters['overridden'])),
            'healthy'               => $modUnique === [] && $missUnique === [],
        ];
    }

    /**
     * @param array<string, HotfixOverrideItem> $hotfixOverrides
     * @param array<string, true> $checkedHotfixPaths
     * @param array{verified:int, modified:list<string>, missing:list<string>, overridden:list<string>} $counters
     */
    private function recordDeletedAndUncheckedHotfixStatuses(
        UpdateManifestDto $manifest,
        array $hotfixOverrides,
        array $checkedHotfixPaths,
        array &$counters,
    ): void {
        foreach ($manifest->filesDelete as $rawDelPath) {
            $delPath = ltrim(str_replace('\\', '/', $rawDelPath), '/');
            if ($delPath !== '' && !isset($hotfixOverrides[$delPath]) && $this->doesSafeFileExist($delPath)) {
                $counters['modified'][] = $delPath;
            }
        }

        foreach ($hotfixOverrides as $hfPath => $override) {
            if (!isset($checkedHotfixPaths[$hfPath])) {
                $this->evaluateHotfixOverride($hfPath, $override, $counters);
            }
        }
    }

    /**
     * @param array<string, HotfixOverrideItem> $hotfixOverrides
     * @param array{verified:int, modified:list<string>, missing:list<string>, overridden:list<string>} $counters
     */
    private function recordManifestItemStatus(
        string $relPath,
        string $expectedSha,
        array $hotfixOverrides,
        array &$counters,
    ): void {
        if (isset($hotfixOverrides[$relPath])) {
            $this->evaluateHotfixOverride($relPath, $hotfixOverrides[$relPath], $counters);

            return;
        }
        $status = $this->checkExpectedFile($relPath, $expectedSha);
        if ($status === 'ok') {
            $counters['verified']++;
        } elseif ($status === 'missing') {
            if (!$this->isOptionalUnmountedContainerMetadata($relPath)
                && !ZipSecurityGuard::isOptionalMutableGitkeepPath($relPath)
            ) {
                $counters['missing'][] = $relPath;
            }
        } else {
            $counters['modified'][] = $relPath;
        }
    }

    /**
     * @param HotfixOverrideItem $override
     * @param array{verified:int, modified:list<string>, missing:list<string>, overridden:list<string>} $counters
     */
    private function evaluateHotfixOverride(string $relPath, array $override, array &$counters): void
    {
        if (!$override['valid']) {
            $counters['modified'][] = $relPath;

            return;
        }
        if ($override['deleted']) {
            if ($this->doesSafeFileExist($relPath)) {
                $counters['modified'][] = $relPath;
            } else {
                $counters['overridden'][] = $relPath;
                $counters['verified']++;
            }

            return;
        }
        $status = $this->checkExpectedFile($relPath, (string) ($override['sha256'] ?? ''));
        if ($status === 'ok') {
            $counters['overridden'][] = $relPath;
            $counters['verified']++;
        } elseif ($status === 'missing') {
            $counters['missing'][] = $relPath;
        } else {
            $counters['modified'][] = $relPath;
        }
    }

    private function checkExpectedFile(string $relPath, string $expectedSha256): string
    {
        try {
            $absPath = in_array($relPath, [self::REL_LIVE_KEYRING, self::REL_BOOT_KEYRING], true)
                ? $this->resolveSafeKeyringPath(basename($relPath))
                : $this->securityGuard->assertSafePath($this->projectRoot, $relPath);
        } catch (Exception $e) {
            error_log('[FileIntegrityVerifierService] Unsafe path rejected: ' . $e->getMessage());

            return 'modified';
        }
        if (is_link($absPath) || !is_file($absPath) || !is_readable($absPath)) {
            return 'missing';
        }
        $actualSha = hash_file('sha256', $absPath);
        $matches = ($expectedSha256 !== '' && is_string($actualSha)
            && hash_equals($expectedSha256, strtolower($actualSha)))
            || ($relPath === self::REL_LIVE_KEYRING
                && $this->trustVerifier->isVerifiedRotatedTufKeyring($absPath));

        return $matches ? 'ok' : 'modified';
    }

    private function resolveSafeKeyringPath(string $filename): string
    {
        return $this->securityGuard->assertSafePath($this->projectRoot, 'config/updater') . '/' . $filename;
    }

    private function isOptionalUnmountedContainerMetadata(string $relPath): bool
    {
        return $this->isContainerRuntime
            && (in_array($relPath, self::CONTAINER_OPTIONAL_ROOT_FILES, true)
                || preg_match('#\A\.agents/skills/[a-z0-9-]+/SKILL\.md\z#', $relPath) === 1);
    }

    private function doesSafeFileExist(string $relPath): bool
    {
        try {
            $absPath = $this->securityGuard->assertSafePath($this->projectRoot, $relPath);

            return is_link($absPath) || file_exists($absPath);
        } catch (Exception $e) {
            error_log('[FileIntegrityVerifierService] Delete check skipped: ' . $e->getMessage());

            return false;
        }
    }
}
