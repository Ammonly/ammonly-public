<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;

/**
 * Binds mailbox secrets (IMAP/SMTP passwords, XOAUTH2 tokens, S/MIME private keys)
 * to tier and mailbox primary-key Additional Authenticated Data (AAD) so ciphertext
 * cannot be transplanted across rows or tiers, while supporting lazy legacy-row fallback.
 */
final readonly class MailboxSecretCipher
{
    public static function buildAad(string $tierPrefix, int $mailboxId, string $purpose = 'credentials'): string
    {
        $cleanPrefix = rtrim($tierPrefix, '_');
        return sprintf('%s:mailbox:%d:%s', $cleanPrefix !== '' ? $cleanPrefix : 'c', $mailboxId, $purpose);
    }

    public static function encrypt(
        EncryptionServiceInterface $encryption,
        string $plaintext,
        string $tierPrefix,
        int $mailboxId,
        string $purpose = 'credentials'
    ): string {
        if ($plaintext === '') {
            return '';
        }

        if ($encryption instanceof AesGcmEncryptionService && $mailboxId > 0) {
            return $encryption->encrypt($plaintext, self::buildAad($tierPrefix, $mailboxId, $purpose));
        }

        return $encryption->encrypt($plaintext);
    }

    public static function decrypt(
        EncryptionServiceInterface $encryption,
        string $payload,
        string $tierPrefix,
        int $mailboxId,
        string $purpose = 'credentials'
    ): string {
        if ($encryption instanceof AesGcmEncryptionService) {
            if ($payload === '' || !$encryption->isEncrypted($payload)) {
                return $payload;
            }
            if ($mailboxId > 0) {
                $aad = self::buildAad($tierPrefix, $mailboxId, $purpose);
                try {
                    $decrypted = $encryption->decrypt($payload, $aad);
                } catch (EncryptionException) {
                    $decrypted = $encryption->decrypt($payload, '');
                }
                return $decrypted;
            }
        }

        return $encryption->decrypt($payload);
    }
}
