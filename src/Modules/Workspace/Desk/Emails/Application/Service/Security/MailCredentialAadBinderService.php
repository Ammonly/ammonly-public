<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailInfrastructureProbeRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailInfrastructureProbeRepository;
use Exception;
use PDO;

/**
 * Binds empty-AAD envelopes written by `PasswordInputTransformer` to row-scoped AES-256-GCM AAD
 * immediately after Universal CRUD create/update on `user_mailboxes` and `mail_smtp`.
 */
final readonly class MailCredentialAadBinderService
{
    private const array MAILBOX_SECRET_COLUMNS = [
        'password',
        'smtp_password',
        'oauth_access_token_encrypted',
        'oauth_refresh_token_encrypted',
        'smime_private_key_encrypted',
        'smime_passphrase_encrypted',
    ];

    private const array SMTP_SECRET_COLUMNS = ['password'];

    /**
     * @param array<string, mixed> $writtenData
     */
    public static function rebindCrudRecordIfNeeded(
        ?PDO $pdo,
        string $tableName,
        int $recordId,
        array $writtenData = [],
        ?MailInfrastructureProbeRepositoryInterface $probeRepo = null,
    ): void {
        $lowerTable = strtolower(trim($tableName));
        $isMailbox = str_ends_with($lowerTable, 'mod_user_mailboxes_records');
        $isSmtp = str_ends_with($lowerTable, 'mod_mail_smtp_records');
        if (($pdo === null && $probeRepo === null) || $recordId <= 0 || (!$isMailbox && !$isSmtp)) {
            return;
        }

        $targetCols = $isMailbox ? self::MAILBOX_SECRET_COLUMNS : self::SMTP_SECRET_COLUMNS;
        if (!self::hasRelevantWrite($writtenData, $targetCols)) {
            return;
        }

        $prefix = TierRegistry::extractTablePrefix($lowerTable) ?? AppTier::workspace()->prefix();
        $aad = $isSmtp
            ? MailboxSecretCipher::buildSmtpAad($prefix, $recordId)
            : MailboxSecretCipher::buildAad($prefix, $recordId);
        $cipher = new AesGcmEncryptionService();
        $repository = $probeRepo ?? new SqlMailInfrastructureProbeRepository($pdo);

        try {
            $repository->rebindRecordSecretColumns(
                $lowerTable,
                $recordId,
                $targetCols,
                static fn(string $raw): ?string => self::bindSingleValue($raw, $aad, $cipher)
            );
        } catch (Exception $e) {
            error_log('[MailCredentialAadBinderService] CRUD AAD bind notice: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $writtenData
     * @param list<string>         $targetCols
     */
    private static function hasRelevantWrite(array $writtenData, array $targetCols): bool
    {
        if ($writtenData === []) {
            return true;
        }
        foreach ($targetCols as $col) {
            if (array_key_exists($col, $writtenData) && $writtenData[$col] !== null && $writtenData[$col] !== '') {
                return true;
            }
        }

        return false;
    }

    private static function bindSingleValue(string $raw, string $aad, AesGcmEncryptionService $cipher): ?string
    {
        if (!$cipher->isEncrypted($raw)) {
            return $cipher->encrypt($raw, $aad);
        }
        $rebound = null;
        try {
            $cipher->decrypt($raw, $aad);
        } catch (EncryptionException) {
            try {
                $rebound = $cipher->encrypt($cipher->decrypt($raw, ''), $aad);
            } catch (EncryptionException) {
                $rebound = null;
            }
        }

        return $rebound;
    }
}
