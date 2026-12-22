<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\PackageEnvelopeVerifierInterface;
use App\Core\Updater\Contract\UpdatePolicyInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\KeyRing\KeyRingRotationService;
use App\Core\Updater\Security\PackageEnvelopeVerifier;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Validator\ManifestValidator;

/**
 * Shared fail-close cryptographic verifier for staged full-release update archives across single-phase and two-phase
 * update pipelines (detached/embedded EOCD envelope, TUF keyring rotation, hotfix rejection, manifest quorum, and
 * archive SHA-256/size binding).
 *
 * @package App\Core\Updater\Service
 */
final readonly class StagedReleasePackageVerifier
{
    public function __construct(
        private string $projectRoot,
        private ?KeyRingInterface $keyRing = null,
        private bool $requireSignature = true,
        private bool $requireDetachedEnvelope = false,
        private ?ManifestValidator $validator = null,
        private ?UpdatePolicyInterface $policy = null,
        private ?PackageEnvelopeVerifierInterface $envelopeVerifier = null,
    ) {
    }

    /**
     * @return array{manifest: UpdateManifestDto, current_version: ?string, effective_ring: ?KeyRingInterface}
     */
    public function verifyReleaseArchive(
        string $immutableZip,
        ?string $immutableSig,
        UpdateStatePersistenceService $stateService,
        ZipSecurityGuard $security,
        callable $report,
        bool $allowUnsupportedJump = false,
    ): array {
        if (trim($this->projectRoot) === '') {
            throw new UpdaterException('Cannot verify release update: invalid project root path.');
        }
        $detachedVerified = $this->verifyDetachedEnvelopeIfPresent($immutableZip, $immutableSig, $report);
        $report('inspect', 'Validating update archive integrity, TUF envelope, and manifest...');
        $effectiveRing = (new KeyRingRotationService())->verifyEnvelopeAndRotateIfPresent(
            $immutableZip,
            $this->keyRing,
            $security,
            [KeyRingEntryDto::ROLE_RELEASE],
            null,
            $this->requireSignature,
            $detachedVerified
        );

        $manifest = $stateService->readManifestFromZip($immutableZip);
        if ($manifest->isHotfix()) {
            throw new UpdaterException('Hotfix packages must be installed via HotfixManagerService.');
        }

        $activeTierName = $stateService->getActiveTier()->value;
        $report('validate', sprintf('Validating target %s on tier "%s"...', $manifest->version, $activeTierName));
        $currentVersion = $stateService->resolveCurrentVersion();
        if ($currentVersion === null || trim($currentVersion) === '') {
            throw new UpdaterException(
                'Cannot verify release update: currently installed system version is unreadable from database '
                . 'and baseline manifest (anti-downgrade fail-close guard).'
            );
        }
        $validator = $this->validator ?? new ManifestValidator(
            keyRing: $effectiveRing,
            policy: $this->policy,
            requireSignature: $this->requireSignature,
            allowUnsupportedJump: $allowUnsupportedJump
        );
        $errors = $validator->validate(
            $manifest,
            $currentVersion,
            $stateService->resolveCurrentEpoch(),
            $activeTierName,
            $allowUnsupportedJump,
            $stateService->resolveActiveHotfixIds()
        );
        if ($errors !== []) {
            throw new UpdaterException('Manifest validation failed: ' . implode('; ', $errors));
        }

        PostUpdateFinalizerService::verifyArchivePackageBindings($manifest, $immutableZip);

        return [
            'manifest'        => $manifest,
            'current_version' => $currentVersion,
            'effective_ring'  => $effectiveRing,
        ];
    }

    private function verifyDetachedEnvelopeIfPresent(
        string $immutableZip,
        ?string $immutableSig,
        callable $report,
    ): bool {
        if ($immutableSig === null) {
            if ($this->requireSignature && $this->requireDetachedEnvelope) {
                throw new UpdaterException(
                    'Cryptographic package envelope signature (.sig) is mandatory for: ' . $immutableZip
                );
            }

            return false;
        }
        if ($this->keyRing === null) {
            throw new UpdaterException('Envelope signature file found, but no trusted keyring configured.');
        }

        $report('envelope', 'Verifying package detached cryptographic envelope before extraction...');
        $verifier = $this->envelopeVerifier ?? new PackageEnvelopeVerifier();
        if (!$verifier->verifyEnvelope($immutableZip, $immutableSig, $this->keyRing)) {
            throw new UpdaterException('Package envelope cryptographic verification failed for update archive.');
        }

        return true;
    }
}
