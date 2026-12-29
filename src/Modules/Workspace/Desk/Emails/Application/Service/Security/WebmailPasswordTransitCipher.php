<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use JsonException;

/**
 * Short-lived Cross-Tier AEAD Transit Cipher (`AES-256-GCM` + `HKDF-SHA256`) for Queued Mailbox Password Changes.
 *
 * Derives its 256-bit key from the paired cluster node secret (`ClusterPeerKeyStore`) when configured
 * in Multi-Server topologies, falling back to `AppSecretKeyResolver` in Single-Server deployments.
 * Cryptographically binds `{tier}:{mailboxId}:{requestUuid}:{expiresAtUnix}` into GCM AAD.
 */
final readonly class WebmailPasswordTransitCipher
{
    public const int DEFAULT_TTL_SECONDS = 900;
    private const string CIPHER = 'aes-256-gcm';
    private const string HKDF_DOMAIN = 'ammonly-webmail-pwd-transit-v1';
    private const string ENVELOPE_PREFIX = 'wmpt:v1:';
    private const int IV_LENGTH = 12;
    private const int TAG_LENGTH = 16;

    private ClusterPeerKeyStore $peerKeyStore;

    public function __construct(
        ?ClusterPeerKeyStore $peerKeyStore = null,
        private ?string $explicitKeyMaterial = null,
    ) {
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore();
    }

    /**
     * Encrypts `{current_password, new_password}` for one-shot Control-Plane execution.
     *
     * @param array{current_password: string, new_password: string} $secrets
     */
    public function encryptForControlPlane(
        AppTier $sourceTier,
        int $mailboxId,
        string $requestUuid,
        int $expiresAtUnix,
        array $secrets,
    ): string {
        $cleanUuid = trim($requestUuid);
        if ($mailboxId <= 0 || $cleanUuid === '' || $expiresAtUnix <= 0) {
            throw EncryptionException::forEncryptionFailure('Invalid mailbox password transit metadata.');
        }

        $json = json_encode([
            'current_password' => $secrets['current_password'],
            'new_password'     => $secrets['new_password'],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $aad = self::buildAad($sourceTier->value, $mailboxId, $cleanUuid, $expiresAtUnix);
        $key = $this->deriveBinaryKey($sourceTier);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $json,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_LENGTH
        );
        if ($ciphertext === false) {
            throw EncryptionException::forEncryptionFailure('Failed to encrypt password transit envelope.');
        }

        return self::ENVELOPE_PREFIX
            . base64_encode($iv) . ':'
            . base64_encode($tag) . ':'
            . base64_encode($ciphertext);
    }

    /**
     * Verifies TTL & AAD and decrypts `{current_password, new_password}` on the Control Plane.
     *
     * @return array{current_password: string, new_password: string}
     */
    public function decryptOnControlPlane(
        AppTier $sourceTier,
        int $mailboxId,
        string $requestUuid,
        int $expiresAtUnix,
        string $envelope,
        ?int $nowUnix = null,
    ): array {
        $now = $nowUnix ?? time();
        if ($expiresAtUnix < $now) {
            throw EncryptionException::forDecryptionFailure('Queued password change envelope has expired.');
        }
        if (!str_starts_with($envelope, self::ENVELOPE_PREFIX)) {
            throw EncryptionException::forDecryptionFailure('Malformed password transit envelope prefix.');
        }

        $segments = explode(':', substr($envelope, strlen(self::ENVELOPE_PREFIX)), 3);
        if (count($segments) !== 3) {
            throw EncryptionException::forDecryptionFailure('Malformed password transit envelope structure.');
        }
        $iv = base64_decode($segments[0], true);
        $tag = base64_decode($segments[1], true);
        $ciphertext = base64_decode($segments[2], true);
        if (
            !is_string($iv) || strlen($iv) !== self::IV_LENGTH
            || !is_string($tag) || strlen($tag) !== self::TAG_LENGTH
            || !is_string($ciphertext) || $ciphertext === ''
        ) {
            throw EncryptionException::forDecryptionFailure('Corrupted password transit envelope segments.');
        }

        $aad = self::buildAad($sourceTier->value, $mailboxId, trim($requestUuid), $expiresAtUnix);
        $plaintext = $this->tryDecryptWithCandidateKeys($sourceTier, $ciphertext, $iv, $tag, $aad);

        try {
            $decoded = json_decode($plaintext, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw EncryptionException::forDecryptionFailure('Invalid decrypted password transit payload.');
        }

        $currentPwd = is_array($decoded) ? (string) ($decoded['current_password'] ?? '') : '';
        $newPwd = is_array($decoded) ? (string) ($decoded['new_password'] ?? '') : '';
        if ($newPwd === '') {
            throw EncryptionException::forDecryptionFailure('Decrypted password transit payload is empty.');
        }

        return [
            'current_password' => $currentPwd,
            'new_password'     => $newPwd,
        ];
    }

    public static function buildAad(
        string $tierName,
        int $mailboxId,
        string $requestUuid,
        int $expiresAtUnix,
    ): string {
        return sprintf(
            'webmail_pwd_v1:%s:%d:%s:%d',
            strtolower(trim($tierName)),
            $mailboxId,
            $requestUuid,
            $expiresAtUnix
        );
    }

    private function deriveBinaryKey(AppTier $sourceTier): string
    {
        $candidates = $this->resolveKeyMaterials($sourceTier);

        return hash_hkdf('sha256', $candidates[0], 32, self::HKDF_DOMAIN . ':' . $sourceTier->value);
    }

    private function tryDecryptWithCandidateKeys(
        AppTier $sourceTier,
        string $ciphertext,
        string $iv,
        string $tag,
        string $aad,
    ): string {
        foreach ($this->resolveKeyMaterials($sourceTier) as $material) {
            $key = hash_hkdf('sha256', $material, 32, self::HKDF_DOMAIN . ':' . $sourceTier->value);
            $plain = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
            if (is_string($plain)) {
                return $plain;
            }
        }

        throw EncryptionException::forDecryptionFailure('Password transit authentication tag mismatch.');
    }

    /** @return non-empty-list<string> */
    private function resolveKeyMaterials(AppTier $sourceTier): array
    {
        $materials = [];
        if ($this->explicitKeyMaterial !== null && trim($this->explicitKeyMaterial) !== '') {
            $materials[] = trim($this->explicitKeyMaterial);
        }
        $paired = $this->peerKeyStore->resolvePairedSigningKey($sourceTier);
        if ($paired !== null && trim($paired) !== '') {
            $materials[] = trim($paired);
        }
        $configuredTierKey = AppSecretKeyResolver::resolveConfiguredTierKey($sourceTier->value);
        if ($configuredTierKey !== null && trim($configuredTierKey) !== '') {
            $materials[] = trim($configuredTierKey);
        }
        $master = AppSecretKeyResolver::resolveMasterKey();
        if ($master !== null && trim($master) !== '') {
            $materials[] = trim($master);
        }
        if ($materials === []) {
            throw EncryptionException::forEncryptionFailure('No cluster or master key configured for transit cipher.');
        }

        return array_values(array_unique($materials));
    }
}
