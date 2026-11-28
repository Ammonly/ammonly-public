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

        if ($keyRing->isReleaseRevoked($manifest->version)) {
            $errors[] = sprintf('Release version %s has been revoked and cannot be installed.', $manifest->version);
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

        $validKeys = [];
        /** @var array<string, bool> $satisfiedRoles */
        $satisfiedRoles = [];

        foreach ($manifest->signatures as $sig) {
            [$sigError, $role] = $this->verifySingleSignature($sig, $payload, $keyRing, $registry);
            if ($sigError !== null) {
                $errors[] = $sigError;
                continue;
            }
            $validKeys[$sig->keyId] = true;
            if ($role !== null) {
                $satisfiedRoles[$role] = true;
            }
        }

        if (count($validKeys) < $this->minSignatures) {
            $errors[] = sprintf(
                'Quorum requirement not met: %d valid signature(s) present, %d required.',
                count($validKeys),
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

    /** @return array{0: ?string, 1: ?string} */
    private function verifySingleSignature(
        ManifestSignatureDto $sig,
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
            return [$keyError, null];
        }

        $resolvedAlgo = strtolower(trim($keyEntry->algorithm));
        $handler = $registry->find($resolvedAlgo);
        if ($handler === null) {
            return [sprintf('Unsupported signature algorithm "%s" for key "%s".', $sig->algorithm, $sig->keyId), null];
        }

        return $handler->verify($payload, $sig->signature, $keyEntry->publicKey)
            ? [null, $keyEntry->role]
            : [sprintf('Cryptographic signature verification failed for key ID "%s".', $sig->keyId), null];
    }
}
