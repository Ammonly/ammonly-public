<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Infrastructure\Repository\SqlSystemPatchRepository;
use App\Core\Updater\Security\ZipSecurityGuard;
use Exception;
use PDO;

/**
 * Verifies on-disk SHA-256 file integrity (`dm-verity` analogue) against the installed release manifest
 * and active manual hotfix overrides (`{prefix}core_system_patches`).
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
 * @package App\Core\Updater\Service
 */
final readonly class FileIntegrityVerifierService
{
    /** @var list<string> Non-runtime root distribution metadata omitted from isolated container mounts. */
    private const array CONTAINER_OPTIONAL_ROOT_FILES = [
        'AGENTS.md', 'CHANGELOG.md', 'CODE_OF_CONDUCT.md', 'CONTRIBUTING.md', 'DEPLOYMENT.md',
        'Dockerfile', 'README.md', 'SECURITY.md', 'SUPPORT.md', 'composer.json', 'composer.lock',
        'install.sh', 'sbom.cdx.json', '.gitattributes', '.gitignore',
    ];

    private bool $isContainerRuntime;

    public function __construct(
        private string $projectRoot,
        private ?PDO $pdo = null,
        private ZipSecurityGuard $securityGuard = new ZipSecurityGuard(),
        ?bool $isContainerRuntime = null,
    ) {
        $this->isContainerRuntime = $isContainerRuntime
            ?? (is_file('/.dockerenv') || is_file('/run/.containerenv'));
    }

    /** @return IntegrityReport */
    public function verify(?AppTier $explicitTier = null): array
    {
        $stateService = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $explicitTier);
        $tier = $stateService->getActiveTier();
        $manifest = $stateService->loadInstalledManifest();
        [$hotfixOverrides, $activeHotfixCount] = $this->collectActiveHotfixOverrides($tier);

        if ($manifest === null) {
            return [
                'tier'                  => $tier->value,
                'baseline_available'    => false,
                'baseline_version'      => $stateService->resolveCurrentVersion(),
                'active_hotfixes_count' => $activeHotfixCount,
                'verified_files'        => 0,
                'modified_files'        => [],
                'missing_files'         => [],
                'overridden_by_hotfix'  => array_keys($hotfixOverrides),
                'healthy'               => true,
            ];
        }

        return $this->verifyAgainstManifest($tier, $manifest, $hotfixOverrides, $activeHotfixCount);
    }

    /**
     * @param array<string, true> $hotfixOverrides
     * @return IntegrityReport
     */
    private function verifyAgainstManifest(
        AppTier $tier,
        UpdateManifestDto $manifest,
        array $hotfixOverrides,
        int $activeHotfixCount,
    ): array {
        $verified = 0;
        $modified = [];
        $missing = [];
        $overridden = [];

        foreach ($manifest->filesAddOrUpdate as $item) {
            $relPath = ltrim(str_replace('\\', '/', $item['target_path']), '/');
            if ($relPath === '') {
                continue;
            }
            $this->recordManifestItemStatus(
                $relPath,
                strtolower(trim($item['sha256'])),
                $hotfixOverrides,
                $verified,
                $modified,
                $missing,
                $overridden
            );
        }

        foreach ($manifest->filesDelete as $rawDelPath) {
            $delPath = ltrim(str_replace('\\', '/', $rawDelPath), '/');
            if ($delPath !== '' && !isset($hotfixOverrides[$delPath]) && $this->doesSafeFileExist($delPath)) {
                $modified[] = $delPath;
            }
        }

        sort($modified);
        sort($missing);
        sort($overridden);

        return [
            'tier'                  => $tier->value,
            'baseline_available'    => true,
            'baseline_version'      => $manifest->version,
            'active_hotfixes_count' => $activeHotfixCount,
            'verified_files'        => $verified,
            'modified_files'        => array_values(array_unique($modified)),
            'missing_files'         => array_values(array_unique($missing)),
            'overridden_by_hotfix'  => array_values(array_unique($overridden)),
            'healthy'               => $modified === [] && $missing === [],
        ];
    }

    /**
     * @param array<string, true> $hotfixOverrides
     * @param list<string>        $modified
     * @param list<string>        $missing
     * @param list<string>        $overridden
     */
    private function recordManifestItemStatus(
        string $relPath,
        string $expectedSha,
        array $hotfixOverrides,
        int &$verified,
        array &$modified,
        array &$missing,
        array &$overridden,
    ): void {
        if (isset($hotfixOverrides[$relPath])) {
            $overridden[] = $relPath;
            $verified++;
            return;
        }
        $status = $this->checkExpectedFile($relPath, $expectedSha);
        if ($status === 'ok') {
            $verified++;
        } elseif ($status === 'missing') {
            if (!$this->isOptionalUnmountedContainerMetadata($relPath)
                && !ZipSecurityGuard::isOptionalMutableGitkeepPath($relPath)
            ) {
                $missing[] = $relPath;
            }
        } else {
            $modified[] = $relPath;
        }
    }

    private function checkExpectedFile(string $relPath, string $expectedSha256): string
    {
        try {
            $absPath = $relPath === 'config/updater/keyring.json'
                ? $this->resolveSafeKeyringPath()
                : $this->securityGuard->assertSafePath($this->projectRoot, $relPath);
        } catch (Exception $e) {
            error_log('[FileIntegrityVerifierService] Unsafe path rejected: ' . $e->getMessage());

            return 'modified';
        }
        if (is_link($absPath) || !is_file($absPath) || !is_readable($absPath)) {
            return 'missing';
        }
        $actualSha = hash_file('sha256', $absPath);
        $matches = (is_string($actualSha) && hash_equals($expectedSha256, strtolower($actualSha)))
            || ($relPath === 'config/updater/keyring.json' && $this->isRotatedTufKeyring($absPath));

        return $matches ? 'ok' : 'modified';
    }

    private function resolveSafeKeyringPath(): string
    {
        $configDir = $this->securityGuard->assertSafePath($this->projectRoot, 'config/updater');

        return $configDir . '/keyring.json';
    }

    private function isRotatedTufKeyring(string $absPath): bool
    {
        $raw = (string) @file_get_contents($absPath);
        $decoded = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;

        return is_array($decoded)
            && isset($decoded['keyring_version'])
            && is_numeric($decoded['keyring_version'])
            && (int) $decoded['keyring_version'] > 1;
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

    /** @return array{0: array<string, true>, 1: int} */
    private function collectActiveHotfixOverrides(AppTier $tier): array
    {
        if ($this->pdo === null) {
            return [[], 0];
        }
        try {
            $repo = new SqlSystemPatchRepository($this->pdo, $tier->prefix());
            $overrides = [];
            $activeCount = 0;
            foreach ($repo->listPatches(1, 100)['items'] as $patch) {
                if (!in_array($patch->status, ['active', 'health_warning'], true)) {
                    continue;
                }
                $activeCount++;
                foreach ($patch->touchedFiles as $touched) {
                    $norm = ltrim(str_replace('\\', '/', $touched), '/');
                    if ($norm !== '') {
                        $overrides[$norm] = true;
                    }
                }
            }

            return [$overrides, $activeCount];
        } catch (Exception $e) {
            error_log('[FileIntegrityVerifierService] Hotfix query skipped: ' . $e->getMessage());

            return [[], 0];
        }
    }
}
