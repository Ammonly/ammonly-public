<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\Algorithm;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\SignatureAlgorithmInterface;

/**
 * Hybrid post-quantum signature verifier requiring BOTH classical Ed25519 (libsodium)
 * and NIST FIPS 204 ML-DSA-65 (OpenSSL 3.5+ / 4.0+) detached signatures to verify.
 *
 * Composite public key format : `<ed25519_64hex>.<mldsa65_spki_der_base64>`
 * Composite signature format  : `<ed25519_sig_base64>.<mldsa65_sig_base64>`
 *
 * @package App\Core\Updater\Security\Algorithm
 */
final class Ed25519MlDsa65Algorithm implements SignatureAlgorithmInterface
{
    public const string ALGORITHM_NAME = 'ed25519-mldsa65';
    private const int MIN_MLDSA65_SPKI_DER_BYTES = 1900;
    private const int MIN_MLDSA65_SIGNATURE_BYTES = 3200;

    private readonly Ed25519Algorithm $ed25519;

    public function __construct(?Ed25519Algorithm $ed25519 = null)
    {
        $this->ed25519 = $ed25519 ?? new Ed25519Algorithm();
    }

    public function supports(string $algorithm): bool
    {
        return strtolower(trim($algorithm)) === self::ALGORITHM_NAME;
    }

    public function verify(string $payload, string $signatureBase64, string $publicKey): bool
    {
        $sigParts = explode('.', trim($signatureBase64));
        $keyParts = explode('.', trim($publicKey));
        if (count($sigParts) !== 2 || count($keyParts) !== 2) {
            return false;
        }

        [$edSigB64, $mlSigB64] = $sigParts;
        [$edPubKey, $mlPubDerB64] = $keyParts;

        if (!$this->ed25519->verify($payload, $edSigB64, $edPubKey)) {
            return false;
        }

        return $this->verifyMlDsa65($payload, $mlSigB64, $mlPubDerB64);
    }

    private function verifyMlDsa65(string $payload, string $signatureBase64, string $spkiDerBase64): bool
    {
        if (!function_exists('openssl_verify') || !function_exists('openssl_pkey_get_public')) {
            return false;
        }

        $rawSig = base64_decode(trim($signatureBase64), true);
        $rawSpki = base64_decode(trim($spkiDerBase64), true);
        if (
            !is_string($rawSig)
            || strlen($rawSig) < self::MIN_MLDSA65_SIGNATURE_BYTES
            || !is_string($rawSpki)
            || strlen($rawSpki) < self::MIN_MLDSA65_SPKI_DER_BYTES
        ) {
            return false;
        }

        $cleanB64 = base64_encode($rawSpki);
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($cleanB64, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $pubKey = @openssl_pkey_get_public($pem);

        return $pubKey !== false && @openssl_verify($payload, $rawSig, $pubKey, 0) === 1;
    }
}
