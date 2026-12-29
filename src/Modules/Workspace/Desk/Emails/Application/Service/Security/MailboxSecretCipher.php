<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;

/**
 * Fail-close AAD-bound cipher for mailbox and SMTP secrets across tiers (`p_`, `h_`, `c_`, `s_`).
 *
 * Binds secrets (IMAP/SMTP passwords, XOAUTH2 tokens, S/MIME private keys, and tier SMTP server
 * credentials) strictly to `{tier}:{entity}:{recordId}:{purpose}` Additional Authenticated Data (AAD),
 * rejecting plaintext values, empty-AAD envelopes, and non-positive record IDs.
 */
final readonly class MailboxSecretCipher
{
    public static function buildAad(string $tierPrefix, int $mailboxId, string $purpose = 'credentials'): string
    {
        return self::formatEntityAad('mailbox', $tierPrefix, $mailboxId, $purpose);
    }

    public static function buildSmtpAad(string $tierPrefix, int $smtpId, string $purpose = 'credentials'): string
    {
        return self::formatEntityAad('smtp', $tierPrefix, $smtpId, $purpose);
    }

    public static function encrypt(
        EncryptionServiceInterface $encryption,
        string $plaintext,
        string $tierPrefix,
        int $mailboxId,
        string $purpose = 'credentials'
    ): string {
        return self::encryptForEntity('mailbox', $encryption, $plaintext, $tierPrefix, $mailboxId, $purpose);
    }

    public static function decrypt(
        EncryptionServiceInterface $encryption,
        string $payload,
        string $tierPrefix,
        int $mailboxId,
        string $purpose = 'credentials'
    ): string {
        return self::decryptForEntity('mailbox', $encryption, $payload, $tierPrefix, $mailboxId, $purpose);
    }

    public static function encryptSmtp(
        EncryptionServiceInterface $encryption,
        string $plaintext,
        string $tierPrefix,
        int $smtpId,
        string $purpose = 'credentials'
    ): string {
        return self::encryptForEntity('smtp', $encryption, $plaintext, $tierPrefix, $smtpId, $purpose);
    }

    public static function decryptSmtp(
        EncryptionServiceInterface $encryption,
        string $payload,
        string $tierPrefix,
        int $smtpId,
        string $purpose = 'credentials'
    ): string {
        return self::decryptForEntity('smtp', $encryption, $payload, $tierPrefix, $smtpId, $purpose);
    }

    private static function formatEntityAad(string $entity, string $tierPrefix, int $recordId, string $purpose): string
    {
        if ($recordId <= 0) {
            throw EncryptionException::forEncryptionFailure(
                sprintf('Positive %s record ID is required for AAD binding.', $entity)
            );
        }
        $cleanPrefix = rtrim(strtolower(trim($tierPrefix)), '_');

        return sprintf('%s:%s:%d:%s', $cleanPrefix !== '' ? $cleanPrefix : 'c', $entity, $recordId, $purpose);
    }

    private static function encryptForEntity(
        string $entity,
        EncryptionServiceInterface $encryption,
        string $plaintext,
        string $tierPrefix,
        int $recordId,
        string $purpose
    ): string {
        if ($plaintext === '') {
            return '';
        }
        $aad = self::formatEntityAad($entity, $tierPrefix, $recordId, $purpose);

        return $encryption instanceof AesGcmEncryptionService
            ? $encryption->encrypt($plaintext, $aad)
            : $encryption->encrypt($plaintext);
    }

    private static function decryptForEntity(
        string $entity,
        EncryptionServiceInterface $encryption,
        string $payload,
        string $tierPrefix,
        int $recordId,
        string $purpose
    ): string {
        $aad = self::formatEntityAad($entity, $tierPrefix, $recordId, $purpose);
        if ($encryption instanceof AesGcmEncryptionService) {
            if ($payload === '') {
                return '';
            }
            if (!$encryption->isEncrypted($payload)) {
                throw EncryptionException::forDecryptionFailure(
                    sprintf('Plaintext or unauthenticated %s secret rejected.', $entity)
                );
            }

            return $encryption->decrypt($payload, $aad);
        }

        return $encryption->decrypt($payload);
    }
}
