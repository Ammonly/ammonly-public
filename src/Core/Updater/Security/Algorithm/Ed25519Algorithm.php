<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\Algorithm;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\SignatureAlgorithmInterface;

/**
 * Signature verification strategy for Ed25519 algorithms via libsodium.
 *
 * @package App\Core\Updater\Security\Algorithm
 */
final class Ed25519Algorithm implements SignatureAlgorithmInterface
{
    public const string ALGORITHM_NAME = 'ed25519';

    public function supports(string $algorithm): bool
    {
        return strtolower(trim($algorithm)) === self::ALGORITHM_NAME;
    }

    public function verify(string $payload, string $signatureBase64, string $publicKey): bool
    {
        $rawSig = function_exists('sodium_crypto_sign_verify_detached')
            ? base64_decode(trim($signatureBase64), true)
            : false;
        if ($rawSig === false || strlen($rawSig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        $binaryKey = $this->resolveBinaryPublicKey($publicKey);

        return $binaryKey !== null && @sodium_crypto_sign_verify_detached($rawSig, $payload, $binaryKey);
    }

    /** @return non-empty-string|null */
    private function resolveBinaryPublicKey(string $publicKey): ?string
    {
        if (strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $publicKey;
        }

        $cleanKey = trim($publicKey);
        $decoded = ctype_xdigit($cleanKey) && strlen($cleanKey) === 64 ? hex2bin($cleanKey) : false;

        return is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $decoded : null;
    }
}
