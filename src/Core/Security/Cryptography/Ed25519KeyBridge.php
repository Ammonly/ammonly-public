<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Ed25519 cryptographic bridge supporting both `ext-sodium` and RFC 8410 `ext-openssl`
 * with identical raw 32-byte seeds, 32-byte public keys, and 64-byte detached signatures.
 *
 * @package App\Core\Security\Cryptography
 */
final readonly class Ed25519KeyBridge
{
    public const int SEED_BYTES = 32;
    public const int PUBLIC_BYTES = 32;
    public const int SIGNATURE_BYTES = 64;
    private const int SODIUM_SK_BYTES = 64;
    private const string PKCS8_ED25519_PREFIX_HEX = '302e020100300506032b657004220420';
    private const string SPKI_ED25519_PREFIX_HEX = '302a300506032b6570032100';

    public static function derivePublicKeyFromSeed(string $seed): string
    {
        if (function_exists('sodium_crypto_sign_seed_keypair')) {
            /** @var non-empty-string $seed */
            $kp = sodium_crypto_sign_seed_keypair($seed);

            return sodium_crypto_sign_publickey($kp);
        }

        $pkey = openssl_pkey_get_private(self::seedToPkcs8Pem($seed));
        $details = $pkey !== false ? openssl_pkey_get_details($pkey) : false;
        $pubPem = is_array($details) && isset($details['key']) ? (string) $details['key'] : '';
        $stripped = preg_replace('/-----[^-]+-----|\s+/', '', $pubPem) ?? '';
        $spkiDer = base64_decode($stripped, true);

        if ($spkiDer === false || strlen($spkiDer) < self::PUBLIC_BYTES) {
            throw ActorTokenConfigurationException::invalidEd25519KeyMaterial('Ed25519 public key derivation failed.');
        }

        return substr($spkiDer, -self::PUBLIC_BYTES);
    }

    public static function signDetached(string $message, string $seed): string
    {
        if (function_exists('sodium_crypto_sign_seed_keypair') && function_exists('sodium_crypto_sign_detached')) {
            /** @var non-empty-string $seed */
            $kp = sodium_crypto_sign_seed_keypair($seed);

            return sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($kp));
        }

        $pkey = openssl_pkey_get_private(self::seedToPkcs8Pem($seed));
        $signature = '';
        $ok = $pkey !== false && openssl_sign($message, $signature, $pkey, 0);
        if (!$ok || strlen($signature) !== self::SIGNATURE_BYTES) {
            throw ActorTokenConfigurationException::invalidEd25519KeyMaterial('OpenSSL Ed25519 signature failed.');
        }

        return $signature;
    }

    public static function verifyDetached(string $message, string $rawSig, string $rawPub): bool
    {
        if (function_exists('sodium_crypto_sign_verify_detached')) {
            /** @var non-empty-string $rawSig */
            /** @var non-empty-string $rawPub */
            return sodium_crypto_sign_verify_detached($rawSig, $message, $rawPub);
        }

        return openssl_verify($message, $rawSig, self::rawPublicToSpkiPem($rawPub), 0) === 1;
    }

    public static function normalizeOptionalPrivateSeed(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $len = strlen($raw);
        if ($len === self::SEED_BYTES) {
            return $raw;
        }
        if ($len === self::SODIUM_SK_BYTES) {
            return substr($raw, 0, self::SEED_BYTES);
        }

        throw ActorTokenConfigurationException::invalidEd25519KeyMaterial(
            'Private key must be a 32-byte seed or 64-byte Ed25519 secret key.'
        );
    }

    public static function validatePublicKeyBytes(string $pub): string
    {
        if (strlen($pub) !== self::PUBLIC_BYTES) {
            throw ActorTokenConfigurationException::invalidEd25519KeyMaterial('Public key must be 32 bytes.');
        }

        return $pub;
    }

    private static function seedToPkcs8Pem(string $seed): string
    {
        return self::wrapPemArmor('PRIVATE KEY', (string) hex2bin(self::PKCS8_ED25519_PREFIX_HEX) . $seed);
    }

    private static function rawPublicToSpkiPem(string $rawPub): string
    {
        return self::wrapPemArmor('PUBLIC KEY', (string) hex2bin(self::SPKI_ED25519_PREFIX_HEX) . $rawPub);
    }

    private static function wrapPemArmor(string $label, string $der): string
    {
        return sprintf(
            "-----BEGIN %s-----\n%s-----END %s-----\n",
            $label,
            chunk_split(base64_encode($der), 64, "\n"),
            $label
        );
    }
}
