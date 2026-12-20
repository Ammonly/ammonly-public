<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Encryption;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use InvalidArgumentException;

/**
 * Enterprise Authenticated Encryption Service (AES-256-GCM) with HKDF, AEAD AAD, and Key Rotation.
 *
 * Implements authenticated encryption with associated data (AEAD) using AES-256-GCM cipher,
 * HKDF-SHA256 key derivation (NIST SP 800-56C), multi-version key rings, and zero-downtime rotation.
 *
 * @package App\Core\Security\Encryption
 */
final readonly class AesGcmEncryptionService implements EncryptionServiceInterface
{
    /** @var string Cipher algorithm. */
    private const string CIPHER = 'aes-256-gcm';

    /** @var string Version 1 payload prefix format (v1 SHA-256 derivation). */
    private const string PREFIX_V1 = 'enc:v1:';

    /** @var string Current payload prefix format (v2 HKDF-SHA256 derivation). */
    private const string PREFIX_V2 = 'enc:v2:';

    /** @var string HKDF domain separation context info. */
    private const string HKDF_INFO = 'ammonly-aes-256-gcm-key';

    /** @var int IV length in bytes for GCM. */
    private const int IV_LENGTH = 12;

    /** @var int Tag length in bytes. */
    private const int TAG_LENGTH = 16;

    /** @var list<string> List of 32-byte binary keys for v2 HKDF-derived encryption. */
    private array $v2Keys;

    /** @var list<string> List of 32-byte binary keys for v1 SHA-256 encryption. */
    private array $v1Keys;

    /**
     * AesGcmEncryptionService constructor.
     *
     * @param string|null  $secretKey    Active master encryption key or passphrase.
     * @param list<string> $previousKeys Optional list of retired keys for decryption and rotation.
     * @throws InvalidArgumentException When key is empty.
     */
    public function __construct(?string $secretKey = null, array $previousKeys = [])
    {
        $rawKey = $this->resolveMasterKey($secretKey);
        if (trim($rawKey) === '') {
            throw new InvalidArgumentException('Master encryption key cannot be empty.');
        }

        $allRawKeys = array_merge([$rawKey], $this->resolvePreviousKeys($previousKeys));
        $v2Keys = [];
        $v1Keys = [];

        foreach ($allRawKeys as $keyCandidate) {
            $candidate = trim($keyCandidate);
            if ($candidate !== '') {
                $v2Keys[] = hash_hkdf('sha256', $candidate, 32, self::HKDF_INFO);
                $v1Keys[] = hash('sha256', $candidate, true);
            }
        }

        $this->v2Keys = $v2Keys;
        $this->v1Keys = $v1Keys;
    }

    /**
     * Resolves an encryption service instance using environment or persistent security settings.
     */
    public static function fromEnvironment(): self
    {
        return new self();
    }

    /**
     * Encrypts plaintext string using authenticated encryption (AES-256-GCM) with optional AAD.
     */
    public function encrypt(string $plaintext, string $aad = ''): string
    {
        if ($plaintext === '') {
            return '';
        }

        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->v2Keys[0],
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_LENGTH
        );

        if ($ciphertext === false) {
            throw EncryptionException::forEncryptionFailure();
        }

        return self::PREFIX_V2
            . base64_encode($iv) . ':'
            . base64_encode($tag) . ':'
            . base64_encode($ciphertext);
    }

    /**
     * Decrypts encrypted payload back to original plaintext string, verifying optional AAD.
     */
    public function decrypt(string $payload, string $aad = ''): string
    {
        if ($payload === '' || !$this->isEncrypted($payload)) {
            return $payload;
        }

        $isV2 = str_starts_with($payload, self::PREFIX_V2);
        $prefix = $isV2 ? self::PREFIX_V2 : self::PREFIX_V1;
        $candidateKeys = $isV2 ? $this->v2Keys : $this->v1Keys;
        [$iv, $tag, $ciphertext] = $this->unpackEnvelopeSegments(substr($payload, strlen($prefix)));

        foreach ($candidateKeys as $key) {
            $plaintext = openssl_decrypt(
                $ciphertext,
                self::CIPHER,
                $key,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                $aad
            );

            if ($plaintext !== false) {
                return $plaintext;
            }
        }

        throw EncryptionException::forDecryptionFailure();
    }

    /** {@inheritdoc} */
    public function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX_V2) || str_starts_with($value, self::PREFIX_V1);
    }

    /**
     * Re-encrypts payload using active key version while preserving optional AAD binding.
     */
    public function reEncrypt(string $payload, string $aad = ''): string
    {
        if ($payload === '' || !$this->isEncrypted($payload)) {
            return $payload;
        }

        $plaintext = $this->decrypt($payload, $aad);

        return $this->encrypt($plaintext, $aad);
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function unpackEnvelopeSegments(string $encodedBody): array
    {
        $parts = explode(':', $encodedBody);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Invalid encrypted payload structure.');
        }

        $iv = base64_decode($parts[0], true);
        $tag = base64_decode($parts[1], true);
        $ciphertext = base64_decode($parts[2], true);

        if ($iv === false || $tag === false || $ciphertext === false) {
            throw new InvalidArgumentException('Corrupted base64 segments in payload.');
        }

        if (strlen($iv) !== self::IV_LENGTH || strlen($tag) !== self::TAG_LENGTH) {
            throw EncryptionException::forDecryptionFailure('Invalid IV or authentication tag length.');
        }

        return [$iv, $tag, $ciphertext];
    }

    private function resolveMasterKey(?string $secretKey): string
    {
        if ($secretKey !== null) {
            return $secretKey;
        }

        $resolved = AppSecretKeyResolver::resolveMasterKey();
        if ($resolved !== null && trim($resolved) !== '') {
            return $resolved;
        }

        return $this->resolvePersistentKey();
    }

    /**
     * @param list<string> $previousKeys
     * @return list<string>
     */
    private function resolvePreviousKeys(array $previousKeys): array
    {
        if ($previousKeys !== []) {
            return $previousKeys;
        }

        return AppSecretKeyResolver::resolvePreviousKeys();
    }

    /**
     * Fails closed when no master key is configured in env or read-only `config/settings/security.php`.
     *
     * Runtime web requests must never silently write executable PHP into `config/settings/security.php`;
     * keys must be provisioned explicitly by the installer (`bin/install`) or `APP_KEY`/`AMMONLY_APP_KEY`.
     */
    private function resolvePersistentKey(): string
    {
        throw new EncryptionException(
            'Master encryption key is missing. Runtime requests must not write config/settings/security.php; '
            . 'configure APP_KEY/AMMONLY_APP_KEY or run the installer (bin/install) before starting containers.'
        );
    }
}
