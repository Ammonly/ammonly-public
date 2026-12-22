<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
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
    ): void {
        $lowerTable = strtolower(trim($tableName));
        $isMailbox = str_ends_with($lowerTable, 'mod_user_mailboxes_records');
        $isSmtp = str_ends_with($lowerTable, 'mod_mail_smtp_records');
        if ($pdo === null || $recordId <= 0 || (!$isMailbox && !$isSmtp)) {
            return;
        }

        $targetCols = $isMailbox ? self::MAILBOX_SECRET_COLUMNS : self::SMTP_SECRET_COLUMNS;
        if (!self::hasRelevantWrite($writtenData, $targetCols)) {
            return;
        }

        $prefix = TierRegistry::extractTablePrefix($lowerTable) ?? AppTier::crm()->prefix();
        $aad = $isSmtp
            ? MailboxSecretCipher::buildSmtpAad($prefix, $recordId)
            : MailboxSecretCipher::buildAad($prefix, $recordId);

        try {
            self::bindRecordColumns($pdo, $lowerTable, $recordId, $targetCols, $aad, new AesGcmEncryptionService());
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

    /**
     * @param list<string> $candidateCols
     */
    private static function bindRecordColumns(
        PDO $pdo,
        string $tableName,
        int $recordId,
        array $candidateCols,
        string $aad,
        AesGcmEncryptionService $cipher,
    ): void {
        $existingCols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        $cols = $existingCols !== []
            ? array_values(array_intersect($candidateCols, array_keys($existingCols)))
            : $candidateCols;
        if ($cols === []) {
            return;
        }

        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $selectCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $stmt = $pdo->prepare("SELECT {$selectCols} FROM {$quotedTable} WHERE `id` = :id");
        if ($stmt === false || !$stmt->execute([':id' => $recordId])) {
            return;
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }

        $updates = [];
        $params = [':id' => $recordId];
        foreach ($cols as $idx => $col) {
            $raw = (string) ($row[$col] ?? '');
            $rebound = $raw !== '' ? self::bindSingleValue($raw, $aad, $cipher) : null;
            if ($rebound !== null && $rebound !== $raw) {
                $param = ':c' . $idx;
                $updates[] = SqlIdentifierValidator::quote($col) . ' = ' . $param;
                $params[$param] = $rebound;
            }
        }
        if ($updates !== []) {
            $upd = $pdo->prepare("UPDATE {$quotedTable} SET " . implode(', ', $updates) . ' WHERE `id` = :id');
            if ($upd !== false) {
                $upd->execute($params);
            }
        }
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
