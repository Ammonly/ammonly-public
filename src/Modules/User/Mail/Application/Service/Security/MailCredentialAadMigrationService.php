<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Exception;
use PDO;

/**
 * Idempotently upgrades legacy empty-AAD or plaintext mailbox and SMTP secrets to row-bound AAD
 * during post-update finalization and immediately re-binds newly persisted CRUD password columns.
 */
final readonly class MailCredentialAadMigrationService
{
    private const array MAILBOX_SECRET_COLUMNS = [
        'password',
        'smtp_password',
        'oauth_access_token_encrypted',
        'oauth_refresh_token_encrypted',
        'smime_private_key_encrypted',
        'smime_passphrase_encrypted',
    ];

    private const array SMTP_SECRET_COLUMNS = [
        'password',
    ];

    /**
     * Re-binds empty-AAD envelopes written by `PasswordInputTransformer` immediately after CRUD create/update.
     *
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
        $hasRelevantWrite = $writtenData === [];
        foreach ($targetCols as $col) {
            if (array_key_exists($col, $writtenData) && $writtenData[$col] !== null && $writtenData[$col] !== '') {
                $hasRelevantWrite = true;
                break;
            }
        }
        if (!$hasRelevantWrite) {
            return;
        }

        $prefix = TierRegistry::extractTablePrefix($lowerTable) ?? AppTier::crm()->prefix();
        $entity = $isMailbox ? 'mailbox' : 'smtp';
        try {
            $enc = new AesGcmEncryptionService();
            self::migrateTableRows($pdo, $lowerTable, $prefix, $entity, $targetCols, [$enc], $recordId);
        } catch (Exception $e) {
            error_log('[MailCredentialAadMigrationService] CRUD AAD rebind notice: ' . $e->getMessage());
        }
    }

    /**
     * Migrates all locally hosted tiers (`p_`, `h_`, `c_`, `s_`) to row-bound AAD ciphertext.
     *
     * @param list<AppTier> $tiers
     */
    public static function migrateHostedTiers(PDO $pdo, string $projectRoot, array $tiers): int
    {
        $updatedRows = 0;
        foreach ($tiers as $tier) {
            $prefix = $tier->prefix();
            $ciphers = self::resolveTierEncryptionCandidates($projectRoot, $tier);
            if ($ciphers === []) {
                continue;
            }
            $updatedRows += self::migrateTableIfPresent(
                $pdo,
                $prefix . 'mod_user_mailboxes_records',
                $prefix,
                'mailbox',
                self::MAILBOX_SECRET_COLUMNS,
                $ciphers
            );
            $updatedRows += self::migrateTableIfPresent(
                $pdo,
                $prefix . 'mod_mail_smtp_records',
                $prefix,
                'smtp',
                self::SMTP_SECRET_COLUMNS,
                $ciphers
            );
        }

        return $updatedRows;
    }

    /**
     * @param list<string>                  $candidateCols
     * @param list<AesGcmEncryptionService> $ciphers
     */
    private static function migrateTableIfPresent(
        PDO $pdo,
        string $tableName,
        string $prefix,
        string $entity,
        array $candidateCols,
        array $ciphers,
    ): int {
        $existingCols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        if ($existingCols === []) {
            return 0;
        }
        $colNames = array_keys($existingCols);
        $activeCols = array_values(array_intersect($candidateCols, $colNames));

        return $activeCols !== []
            ? self::migrateTableRows($pdo, $tableName, $prefix, $entity, $activeCols, $ciphers, null)
            : 0;
    }

    /**
     * @param list<string>                  $columns
     * @param list<AesGcmEncryptionService> $ciphers
     */
    private static function migrateTableRows(
        PDO $pdo,
        string $tableName,
        string $prefix,
        string $entity,
        array $columns,
        array $ciphers,
        ?int $onlyId,
    ): int {
        $existingCols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        $cols = $existingCols !== [] ? array_values(array_intersect($columns, array_keys($existingCols))) : $columns;
        if ($cols === []) {
            return 0;
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $selectCols = '`id`, ' . implode(', ', array_map(
            static fn(string $c): string => SqlIdentifierValidator::quote($c),
            $cols
        ));
        $where = $onlyId !== null ? ' WHERE `id` = :id' : '';
        $stmt = $pdo->prepare("SELECT {$selectCols} FROM {$quotedTable}{$where}");
        if ($stmt === false) {
            return 0;
        }
        $stmt->execute($onlyId !== null ? [':id' => $onlyId] : []);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $migratedCount = 0;
        foreach ($rows as $row) {
            if (self::migrateSingleRow($pdo, $quotedTable, $prefix, $entity, $row, $cols, $ciphers)) {
                $migratedCount++;
            }
        }

        return $migratedCount;
    }

    /**
     * @param array<string, mixed>          $row
     * @param list<string>                  $cols
     * @param list<AesGcmEncryptionService> $ciphers
     */
    private static function migrateSingleRow(
        PDO $pdo,
        string $quotedTable,
        string $prefix,
        string $entity,
        array $row,
        array $cols,
        array $ciphers,
    ): bool {
        $recordId = (int) ($row['id'] ?? 0);
        if ($recordId <= 0) {
            return false;
        }
        $aad = $entity === 'smtp'
            ? MailboxSecretCipher::buildSmtpAad($prefix, $recordId)
            : MailboxSecretCipher::buildAad($prefix, $recordId);

        $updates = [];
        $params = [':id' => $recordId];
        foreach ($cols as $idx => $col) {
            $raw = (string) ($row[$col] ?? '');
            if ($raw === '') {
                continue;
            }
            $rebound = self::rebindValue($raw, $aad, $ciphers);
            if ($rebound !== null && $rebound !== $raw) {
                $paramName = ':c' . $idx;
                $updates[] = SqlIdentifierValidator::quote($col) . ' = ' . $paramName;
                $params[$paramName] = $rebound;
            }
        }
        if ($updates === []) {
            return false;
        }

        $updSql = "UPDATE {$quotedTable} SET " . implode(', ', $updates) . ' WHERE `id` = :id';
        $updStmt = $pdo->prepare($updSql);

        return $updStmt !== false && $updStmt->execute($params);
    }

    /** @param list<AesGcmEncryptionService> $ciphers */
    private static function rebindValue(string $raw, string $aad, array $ciphers): ?string
    {
        $rebound = null;
        foreach ($ciphers as $cipher) {
            [$handled, $candidate] = self::tryRebindWithCipher($raw, $aad, $cipher);
            if ($handled) {
                $rebound = $candidate;
                break;
            }
        }

        return $rebound;
    }

    /** @return array{0: bool, 1: ?string} */
    private static function tryRebindWithCipher(string $raw, string $aad, AesGcmEncryptionService $cipher): array
    {
        if (!$cipher->isEncrypted($raw)) {
            return [true, $cipher->encrypt($raw, $aad)];
        }
        $result = [false, null];
        try {
            $cipher->decrypt($raw, $aad);
            $result = [true, null];
        } catch (EncryptionException) {
            try {
                $result = [true, $cipher->encrypt($cipher->decrypt($raw, ''), $aad)];
            } catch (EncryptionException) {
                $result = [false, null];
            }
        }

        return $result;
    }

    /** @return list<AesGcmEncryptionService> */
    private static function resolveTierEncryptionCandidates(string $projectRoot, AppTier $tier): array
    {
        $candidates = [];
        $securityFile = InstanceConfigPaths::securityFile($projectRoot);
        $securityCfg = is_file($securityFile) ? require $securityFile : [];
        $fileKey = is_array($securityCfg) ? trim((string) ($securityCfg['app_key'] ?? '')) : '';
        $baseKey = $fileKey;
        if ($baseKey === '') {
            try {
                $baseKey = AppSecretKeyResolver::resolveMasterKey();
            } catch (Exception) {
                $baseKey = '';
            }
        }
        if ($baseKey === '') {
            return [];
        }

        $installedFile = InstanceConfigPaths::installedFile($projectRoot);
        $installedCfg = is_file($installedFile) ? require $installedFile : [];
        $activeProfile = is_array($installedCfg) ? strtolower(trim((string) ($installedCfg['profile'] ?? ''))) : '';
        if ($tier !== AppTier::panel() && $activeProfile === 'panel') {
            $derived = bin2hex(hash_hkdf('sha256', $baseKey, 32, 'ammonly-tier-app-key:' . $tier->profileName()));
            $candidates[] = new AesGcmEncryptionService($derived);
        }
        $candidates[] = new AesGcmEncryptionService($baseKey);

        return $candidates;
    }
}
