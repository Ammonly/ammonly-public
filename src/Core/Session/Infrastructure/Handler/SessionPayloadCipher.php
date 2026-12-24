<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Infrastructure\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Exception\SystemConfigurationException;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use InvalidArgumentException;

/**
 * Quantum-resistant authenticated session payload cipher (`AES-256-GCM` + `HKDF-SHA256`, NIST CNSA 2.0).
 *
 * Binds stored `{prefix}mod_user_sessions.data` columns cryptographically to `{tier}:session:{sessionId}`
 * Additional Authenticated Data (AAD) so ciphertext rows cannot be transplanted across tiers or session IDs,
 * while transparently reading legacy pre-encryption plaintext rows during rolling upgrades.
 */
final readonly class SessionPayloadCipher
{
    private const string ENVELOPE_V1 = 'enc:v1:';
    private const string ENVELOPE_V2 = 'enc:v2:';

    public static function buildAad(string $tablePrefix, string $sessionId): string
    {
        $cleanTier = rtrim(strtolower(trim($tablePrefix)), '_');

        return sprintf('%s:session:%s', $cleanTier !== '' ? $cleanTier : 'p', $sessionId);
    }

    public static function isEncryptedEnvelope(string $payload): bool
    {
        return str_starts_with($payload, self::ENVELOPE_V2) || str_starts_with($payload, self::ENVELOPE_V1);
    }

    public static function seal(
        string $plaintext,
        string $tablePrefix,
        string $sessionId,
        ?AesGcmEncryptionService $cipher = null,
    ): string {
        if ($plaintext === '' || $sessionId === '') {
            return $plaintext;
        }
        $activeCipher = $cipher ?? self::resolveAmbientCipher();
        if ($activeCipher === null) {
            throw new SystemConfigurationException(
                'Session payload encryption key is not configured and config/settings/security.php is missing.'
            );
        }

        return $activeCipher->encrypt($plaintext, self::buildAad($tablePrefix, $sessionId));
    }

    /**
     * Opens an encrypted session payload verifying tier+SID AAD, or returns null on MAC/AAD tampering.
     */
    public static function open(
        string $storedPayload,
        string $tablePrefix,
        string $sessionId,
        ?AesGcmEncryptionService $cipher = null,
    ): ?string {
        if ($storedPayload === '' || !self::isEncryptedEnvelope($storedPayload)) {
            return $storedPayload;
        }
        $activeCipher = $cipher ?? self::resolveAmbientCipher();
        if ($activeCipher === null || $sessionId === '') {
            return null;
        }

        $decrypted = null;
        try {
            $decrypted = $activeCipher->decrypt($storedPayload, self::buildAad($tablePrefix, $sessionId));
        } catch (EncryptionException | InvalidArgumentException) {
            $decrypted = null;
        }

        return $decrypted;
    }

    private static function resolveAmbientCipher(): ?AesGcmEncryptionService
    {
        $masterKey = AppSecretKeyResolver::resolveMasterKey();
        if ($masterKey === null || trim($masterKey) === '') {
            return null;
        }

        return new AesGcmEncryptionService($masterKey);
    }
}
