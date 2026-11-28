<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Infrastructure\Crypto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Contract\ClusterCryptoProviderInterface;
use InvalidArgumentException;
use SodiumException;
use UnexpectedValueException;

/**
 * Native asymmetric cryptographic provider using libsodium Ed25519/X25519 with OpenSSL RSA-OAEP+AES-GCM fallback.
 *
 * @package App\Core\Tier\Infrastructure\Crypto
 */
final readonly class NativeClusterCryptoProvider implements ClusterCryptoProviderInterface
{
    public const string ALGO_ED25519 = 'ed25519';
    public const string ALGO_RSA_SHA256 = 'rsa-sha256';
    private const string CIPHER_AES_GCM = 'aes-256-gcm';
    private const int AES_GCM_IV_BYTES = 12;
    private const int AES_GCM_TAG_BYTES = 16;
    private const int ED25519_PUBLIC_KEY_BYTES = 32;
    private const int ED25519_SECRET_KEY_BYTES = 64;
    private const int ED25519_SIGNATURE_BYTES = 64;
    private const int SODIUM_BOX_SEAL_OVERHEAD_BYTES = 48;

    public function __construct(private ?bool $forceSodium = null) {}

    public function preferredAlgorithm(): string
    {
        return $this->isSodiumAvailable() ? self::ALGO_ED25519 : self::ALGO_RSA_SHA256;
    }

    public function generateKeypair(?string $algorithm = null): array
    {
        $resolvedAlgo = $this->normalizeAllowedAlgorithm($algorithm ?? $this->preferredAlgorithm());

        return $resolvedAlgo === self::ALGO_ED25519
            ? $this->generateEd25519Keypair()
            : $this->generateRsaKeypair();
    }

    public function computeFingerprint(string $publicKey, string $algorithm): string
    {
        $algo = $this->normalizeAllowedAlgorithm($algorithm);
        $trimmed = trim($publicKey);
        if ($algo === self::ALGO_ED25519) {
            $decoded = base64_decode($trimmed, true);
            $normalized = $decoded !== false && $decoded !== '' ? $decoded : $trimmed;
        } else {
            $normalized = preg_replace('/\s+/', '', $trimmed) ?? $trimmed;
        }

        $digest = hash('sha256', $normalized);

        return 'SHA256:' . implode(':', str_split($digest, 2));
    }

    public function sign(string $message, string $privateKey, string $algorithm): string
    {
        $algo = $this->normalizeAllowedAlgorithm($algorithm);
        if ($algo === self::ALGO_ED25519) {
            return $this->signEd25519($message, $privateKey);
        }

        $privObj = openssl_pkey_get_private(trim($privateKey));
        $signature = '';
        if ($privObj === false || !openssl_sign($message, $signature, $privObj, OPENSSL_ALGO_SHA256)) {
            throw new UnexpectedValueException('Failed to compute RSA-SHA256 signature.');
        }

        return base64_encode($signature);
    }

    public function verify(string $message, string $signatureBase64, string $publicKey, string $algorithm): bool
    {
        $algo = $this->normalizeAllowedAlgorithm($algorithm);
        $rawSig = base64_decode(trim($signatureBase64), true);
        if ($rawSig === false || $rawSig === '') {
            return false;
        }

        if ($algo === self::ALGO_ED25519) {
            return $this->verifyEd25519($message, $rawSig, $publicKey);
        }

        $pubObj = openssl_pkey_get_public(trim($publicKey));

        return $pubObj !== false && openssl_verify($message, $rawSig, $pubObj, OPENSSL_ALGO_SHA256) === 1;
    }

    public function seal(string $plaintext, string $recipientPublicKey, string $algorithm): string
    {
        $algo = $this->normalizeAllowedAlgorithm($algorithm);

        return $algo === self::ALGO_ED25519
            ? $this->sealEd25519($plaintext, $recipientPublicKey)
            : $this->sealRsaHybrid($plaintext, $recipientPublicKey);
    }

    public function unseal(
        string $envelopeBase64,
        string $publicKey,
        string $privateKey,
        string $algorithm
    ): ?string {
        $algo = $this->normalizeAllowedAlgorithm($algorithm);

        return $algo === self::ALGO_ED25519
            ? $this->unsealEd25519($envelopeBase64, $publicKey, $privateKey)
            : $this->unsealRsaHybrid($envelopeBase64, $privateKey);
    }

    private function normalizeAllowedAlgorithm(string $algorithm): string
    {
        $normalized = strtolower(trim($algorithm));
        if ($normalized !== self::ALGO_ED25519 && $normalized !== self::ALGO_RSA_SHA256) {
            throw new InvalidArgumentException(sprintf('Unsupported cluster cryptographic algorithm: %s.', $algorithm));
        }

        return $normalized;
    }

    private function signEd25519(string $message, string $privateKey): string
    {
        $rawSk = base64_decode(trim($privateKey), true);
        if (
            $rawSk === false
            || strlen($rawSk) !== self::ED25519_SECRET_KEY_BYTES
            || !$this->isSodiumAvailable()
        ) {
            throw new UnexpectedValueException('Invalid Ed25519 private key or ext-sodium unavailable.');
        }

        try {
            return base64_encode(sodium_crypto_sign_detached($message, $rawSk));
        } catch (SodiumException $e) {
            throw new UnexpectedValueException('Ed25519 signing failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function isSodiumAvailable(): bool
    {
        if ($this->forceSodium !== null) {
            return $this->forceSodium && function_exists('sodium_crypto_sign_keypair');
        }

        return function_exists('sodium_crypto_sign_keypair')
            && function_exists('sodium_crypto_box_seal')
            && function_exists('sodium_crypto_sign_ed25519_pk_to_curve25519');
    }

    /** @return array{algorithm: string, public_key: string, private_key: string, fingerprint: string} */
    private function generateEd25519Keypair(): array
    {
        if (!$this->isSodiumAvailable()) {
            throw new UnexpectedValueException('libsodium extension is required for Ed25519 cluster keys.');
        }

        try {
            $kp = sodium_crypto_sign_keypair();
            $pub = base64_encode(sodium_crypto_sign_publickey($kp));
            $priv = base64_encode(sodium_crypto_sign_secretkey($kp));
        } catch (SodiumException $e) {
            throw new UnexpectedValueException(
                'Failed to generate Ed25519 cluster keypair: ' . $e->getMessage(),
                0,
                $e
            );
        }

        return [
            'algorithm' => self::ALGO_ED25519, 'public_key' => $pub,
            'private_key' => $priv, 'fingerprint' => $this->computeFingerprint($pub, self::ALGO_ED25519),
        ];
    }

    /** @return array{algorithm: string, public_key: string, private_key: string, fingerprint: string} */
    private function generateRsaKeypair(): array
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $opensslConf = $this->resolveOpenSslConfigPath();
        if ($opensslConf !== null) {
            $options['config'] = $opensslConf;
        }

        $res = openssl_pkey_new($options);
        if ($res === false) {
            throw new UnexpectedValueException('Failed to generate RSA cluster keypair via OpenSSL.');
        }

        $privPem = '';
        $exportOpts = $opensslConf !== null ? ['config' => $opensslConf] : [];
        if (!openssl_pkey_export($res, $privPem, null, $exportOpts)) {
            throw new UnexpectedValueException('Failed to export RSA private key via OpenSSL.');
        }

        $details = openssl_pkey_get_details($res);
        $pubPem = is_array($details) && isset($details['key']) ? (string) $details['key'] : '';

        return [
            'algorithm' => self::ALGO_RSA_SHA256, 'public_key' => trim($pubPem),
            'private_key' => trim($privPem), 'fingerprint' => $this->computeFingerprint($pubPem, self::ALGO_RSA_SHA256),
        ];
    }

    private function resolveOpenSslConfigPath(): ?string
    {
        $envConf = getenv('OPENSSL_CONF');
        if (is_string($envConf) && $envConf !== '' && is_file($envConf)) {
            return $envConf;
        }

        $candidate = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras'
            . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';

        return is_file($candidate) ? $candidate : null;
    }

    private function verifyEd25519(string $message, string $rawSig, string $publicKey): bool
    {
        $rawPk = base64_decode(trim($publicKey), true);
        if (
            $rawPk === false
            || strlen($rawPk) !== self::ED25519_PUBLIC_KEY_BYTES
            || strlen($rawSig) !== self::ED25519_SIGNATURE_BYTES
            || !$this->isSodiumAvailable()
        ) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($rawSig, $message, $rawPk);
        } catch (SodiumException) {
            return false;
        }
    }

    private function sealEd25519(string $plaintext, string $recipientPublicKey): string
    {
        $rawPk = base64_decode(trim($recipientPublicKey), true);
        if (
            $rawPk === false
            || strlen($rawPk) !== self::ED25519_PUBLIC_KEY_BYTES
            || !$this->isSodiumAvailable()
        ) {
            throw new UnexpectedValueException('Invalid recipient Ed25519 public key for sealed box.');
        }

        try {
            $curvePk = sodium_crypto_sign_ed25519_pk_to_curve25519($rawPk);
            $sealed = sodium_crypto_box_seal($plaintext, $curvePk);
        } catch (SodiumException $e) {
            throw new UnexpectedValueException('Ed25519 sealed-box encryption failed: ' . $e->getMessage(), 0, $e);
        }

        return base64_encode($sealed);
    }

    private function unsealEd25519(string $envelopeBase64, string $publicKey, string $privateKey): ?string
    {
        $cipher = base64_decode(trim($envelopeBase64), true);
        $rawPk = base64_decode(trim($publicKey), true);
        $rawSk = base64_decode(trim($privateKey), true);
        if (
            $cipher === false
            || strlen($cipher) < self::SODIUM_BOX_SEAL_OVERHEAD_BYTES
            || $rawPk === false
            || strlen($rawPk) !== self::ED25519_PUBLIC_KEY_BYTES
            || $rawSk === false
            || strlen($rawSk) !== self::ED25519_SECRET_KEY_BYTES
            || !$this->isSodiumAvailable()
        ) {
            return null;
        }

        try {
            $curvePk = sodium_crypto_sign_ed25519_pk_to_curve25519($rawPk);
            $curveSk = sodium_crypto_sign_ed25519_sk_to_curve25519($rawSk);
            $boxKp = sodium_crypto_box_keypair_from_secretkey_and_publickey($curveSk, $curvePk);
            $opened = sodium_crypto_box_seal_open($cipher, $boxKp);
        } catch (SodiumException $e) {
            throw new UnexpectedValueException('Ed25519 sealed-box decryption failed: ' . $e->getMessage(), 0, $e);
        }

        return is_string($opened) ? $opened : null;
    }

    private function sealRsaHybrid(string $plaintext, string $recipientPublicKey): string
    {
        $pubObj = openssl_pkey_get_public(trim($recipientPublicKey));
        if ($pubObj === false) {
            throw new UnexpectedValueException('Invalid recipient RSA public key for cluster credentials.');
        }

        $symKey = random_bytes(32);
        $iv = random_bytes(self::AES_GCM_IV_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER_AES_GCM, $symKey, OPENSSL_RAW_DATA, $iv, $tag);
        $encryptedKey = '';
        $keyOk = openssl_public_encrypt($symKey, $encryptedKey, $pubObj, OPENSSL_PKCS1_OAEP_PADDING);

        if ($ciphertext === false || !$keyOk || strlen($tag) !== self::AES_GCM_TAG_BYTES) {
            throw new UnexpectedValueException('Failed to seal cluster credentials with RSA-OAEP + AES-256-GCM.');
        }

        $envelope = json_encode([
            'ek' => base64_encode($encryptedKey),
            'iv' => base64_encode($iv),
            'tg' => base64_encode($tag),
            'ct' => base64_encode($ciphertext),
        ], JSON_THROW_ON_ERROR);

        return base64_encode($envelope);
    }

    private function unsealRsaHybrid(string $envelopeBase64, string $privateKey): ?string
    {
        $parts = $this->decodeRsaEnvelope($envelopeBase64);
        if (
            $parts === null
            || strlen($parts['iv']) !== self::AES_GCM_IV_BYTES
            || strlen($parts['tg']) !== self::AES_GCM_TAG_BYTES
        ) {
            return null;
        }

        $privObj = openssl_pkey_get_private(trim($privateKey));
        $symKey = '';
        if (
            $privObj === false
            || !openssl_private_decrypt($parts['ek'], $symKey, $privObj, OPENSSL_PKCS1_OAEP_PADDING)
        ) {
            return null;
        }

        $plain = openssl_decrypt(
            $parts['ct'],
            self::CIPHER_AES_GCM,
            $symKey,
            OPENSSL_RAW_DATA,
            $parts['iv'],
            $parts['tg']
        );

        return is_string($plain) ? $plain : null;
    }

    /**
     * @return array{ek: string, iv: string, tg: string, ct: string}|null
     */
    private function decodeRsaEnvelope(string $envelopeBase64): ?array
    {
        $rawJson = base64_decode(trim($envelopeBase64), true);
        if ($rawJson === false || !json_validate($rawJson)) {
            return null;
        }

        /** @var array<string, mixed> $parts */
        $parts = json_decode($rawJson, true);
        $ek = base64_decode((string) ($parts['ek'] ?? ''), true);
        $iv = base64_decode((string) ($parts['iv'] ?? ''), true);
        $tg = base64_decode((string) ($parts['tg'] ?? ''), true);
        $ct = base64_decode((string) ($parts['ct'] ?? ''), true);

        return ($ek === false || $iv === false || $tg === false || $ct === false)
            ? null
            : ['ek' => $ek, 'iv' => $iv, 'tg' => $tg, 'ct' => $ct];
    }
}
