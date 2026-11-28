<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Exception raised when asymmetric Ed25519 ActorTokenSigner keys or signing capabilities are invalid.
 */
final class ActorTokenConfigurationException extends RuntimeException
{
    public static function verifierOnlyCannotSign(): self
    {
        return new self('Verifier-only ActorTokenSigner on a non-Panel tier cannot issue signed Actor Tokens.');
    }

    public static function invalidEd25519KeyMaterial(string $reason): self
    {
        return new self('Invalid Ed25519 key material for ActorTokenSigner: ' . $reason);
    }

    public static function unknownTierProfile(string $profile): self
    {
        return new self(sprintf('Unknown tier profile "%s" supplied to ActorTokenRuntimeFactory.', $profile));
    }

    public static function missingWorkerPublicKey(string $tier): self
    {
        return new self(sprintf('Worker tier "%s" requires an Ed25519 public key in production.', $tier));
    }
}
