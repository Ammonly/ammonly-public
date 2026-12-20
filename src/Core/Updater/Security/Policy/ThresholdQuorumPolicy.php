<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\UpdatePolicyInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Dto\ManifestSignatureDto;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Security\Algorithm\SignatureAlgorithmRegistry;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Enforces update security policies: quorum M-of-N signatures, monotonic epoch, and TTL.
 *
 * @package App\Core\Updater\Security\Policy
 */
final class ThresholdQuorumPolicy implements UpdatePolicyInterface
{
    /**
     * ThresholdQuorumPolicy constructor.
     *
     * @param int $minSignatures Minimum number of distinct valid cryptographic signatures required.
     * @param list<string> $requiredRoles Roles required among valid signatures (e.g. ['release']).
     * @param SignatureAlgorithmRegistry|null $registry Signature algorithm registry.
     * @param string|null $simulatedNow Optional ISO 8601 timestamp for deterministic test time evaluation.
     */
    public function __construct(
        private readonly int $minSignatures = 1,
        private readonly array $requiredRoles = [],
        private readonly ?SignatureAlgorithmRegistry $registry = null,
        private readonly ?string $simulatedNow = null
    ) {
    }

    public function evaluate(
        UpdateManifestDto $manifest,
        int $currentSystemEpoch,
        KeyRingInterface $keyRing
    ): array {
        $errors = [];

        if (!$manifest->isHotfix() && $keyRing->isReleaseRevoked($manifest->version)) {
            $errors[] = sprintf('Release version %s has been revoked and cannot be installed.', $manifest->version);
            return $errors;
        }

        if ($manifest->isHotfix() && $manifest->patchId !== null && $keyRing->isPatchRevoked($manifest->patchId)) {
            $errors[] = sprintf('Hotfix "%s" has been revoked and cannot be installed.', $manifest->patchId);
            return $errors;
        }

        if ($currentSystemEpoch > 0 && $manifest->epoch < $currentSystemEpoch) {
            $errors[] = sprintf(
                'Package epoch %d is lower than installed system epoch %d (anti-downgrade violation).',
                $manifest->epoch,
                $currentSystemEpoch
            );
        }

        $ttlErrors = $this->evaluateTimeConstraints($manifest);
        foreach ($ttlErrors as $ttlError) {
            $errors[] = $ttlError;
        }

        if ($this->minSignatures > 0 || $this->requiredRoles !== [] || $manifest->signatures !== []) {
            $quorumErrors = $this->evaluateQuorum($manifest, $keyRing);
            foreach ($quorumErrors as $qError) {
                $errors[] = $qError;
            }
        }

        return $errors;
    }

    /**
     * Validates signing timestamp and TTL expiration constraints.
     *
     * @return list<string>
     */
    private function evaluateTimeConstraints(UpdateManifestDto $manifest): array
    {
        $errors = [];
        try {
            $now = $this->simulatedNow !== null
                ? new DateTimeImmutable($this->simulatedNow, new DateTimeZone('UTC'))
                : new DateTimeImmutable('now', new DateTimeZone('UTC'));

            if ($manifest->validUntil !== null) {
                $until = new DateTimeImmutable($manifest->validUntil, new DateTimeZone('UTC'));
                if ($now > $until) {
                    $errors[] = sprintf(
                        'Package manifest expired at %s (cryptographic TTL exceeded).',
                        $manifest->validUntil
                    );
                }
            }

            if ($manifest->signedAt !== null) {
                $signed = new DateTimeImmutable($manifest->signedAt, new DateTimeZone('UTC'));
                // Allow up to 300 seconds clock skew tolerance
                if ($signed->getTimestamp() - $now->getTimestamp() > 300) {
                    $errors[] = sprintf(
                        'Package manifest signing timestamp %s is in the future.',
                        $manifest->signedAt
                    );
                }
            }
        } catch (Exception) {
            $errors[] = 'Invalid timestamp format in manifest timing constraints.';
        }

        return $errors;
    }

    /**
     * Evaluates multi-signature quorum, validity, and role requirements.
     *
     * @return list<string>
     */
    private function evaluateQuorum(UpdateManifestDto $manifest, KeyRingInterface $keyRing): array
    {
        $errors = [];
        $registry = $this->registry ?? new SignatureAlgorithmRegistry();
        $payload = $manifest->getSignablePayload();

        /** @var array<string, true> $validKeyFingerprints */
        $validKeyFingerprints = [];
        /** @var array<string, bool> $satisfiedRoles */
        $satisfiedRoles = [];

        foreach ($manifest->signatures as $sig) {
            [$sigError, $role, $fingerprint] = $this->verifySingleSignature(
                $sig,
                $manifest,
                $payload,
                $keyRing,
                $registry
            );
            if ($sigError !== null) {
                $errors[] = $sigError;
                continue;
            }
            if ($fingerprint !== null) {
                $validKeyFingerprints[$fingerprint] = true;
            }
            if ($role !== null) {
                $satisfiedRoles[$role] = true;
            }
        }

        if (count($validKeyFingerprints) < $this->minSignatures) {
            $errors[] = sprintf(
                'Quorum requirement not met: %d valid signature(s) present, %d required.',
                count($validKeyFingerprints),
                $this->minSignatures
            );
        }

        foreach ($this->requiredRoles as $requiredRole) {
            if (!isset($satisfiedRoles[$requiredRole])) {
                $errors[] = sprintf('Required signature role "%s" was not satisfied.', $requiredRole);
            }
        }

        return $errors;
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} */
    private function verifySingleSignature(
        ManifestSignatureDto $sig,
        UpdateManifestDto $manifest,
        string $payload,
        KeyRingInterface $keyRing,
        SignatureAlgorithmRegistry $registry
    ): array {
        $keyEntry = $keyRing->findKey($sig->keyId);
        $keyError = match (true) {
            $keyEntry === null => sprintf('Signature refers to unknown key ID "%s".', $sig->keyId),
            $keyEntry->isRevoked() => sprintf('Key ID "%s" is revoked and cannot be used.', $sig->keyId),
            !$keyEntry->isActive() => sprintf('Key ID "%s" is not in active status.', $sig->keyId),
            !$keyEntry->isTimeValid($this->simulatedNow)
                => sprintf('Key ID "%s" has expired or is not yet valid.', $sig->keyId),
            strtolower(trim($sig->algorithm)) !== strtolower(trim($keyEntry->algorithm))
                => sprintf(
                    'Signature algorithm "%s" does not match key "%s" algorithm "%s".',
                    $sig->algorithm,
                    $sig->keyId,
                    $keyEntry->algorithm
                ),
            default => null,
        };
        if ($keyEntry === null || $keyError !== null) {
            return [$keyError, null, null];
        }

        $resolvedAlgo = strtolower(trim($keyEntry->algorithm));
        $handler = $registry->find($resolvedAlgo);
        $cryptoError = match (true) {
            $handler === null
                => sprintf('Unsupported signature algorithm "%s" for key "%s".', $sig->algorithm, $sig->keyId),
            !$handler->verify($payload, $sig->signature, $keyEntry->publicKey)
                => sprintf('Cryptographic signature verification failed for key ID "%s".', $sig->keyId),
            default => null,
        };
        if ($cryptoError !== null) {
            return [$cryptoError, null, null];
        }
        $pathViolation = $this->findDisallowedManifestPath($manifest, $keyEntry);

        return $pathViolation !== null
            ? [sprintf('Key ID "%s" is not authorized to modify path "%s".', $sig->keyId, $pathViolation), null, null]
            : [null, $keyEntry->role, JsonFileKeyRing::keyFingerprint($keyEntry)];
    }

    private function findDisallowedManifestPath(UpdateManifestDto $manifest, KeyRingEntryDto $keyEntry): ?string
    {
        if ($keyEntry->allowedPaths === [] && $keyEntry->role !== KeyRingEntryDto::ROLE_HOTFIX) {
            return null;
        }
        $allPaths = [
            ...array_map(static fn (array $item): string => $item['target_path'], $manifest->filesAddOrUpdate),
            ...$manifest->filesDelete,
        ];
        foreach ($allPaths as $path) {
            if (!$keyEntry->isPathAllowed($path)) {
                return $path;
            }
        }

        return null;
    }
}
