<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use PDO;

/**
 * Service responsible for encrypting mailbox and SMTP credentials during installation.
 */
class InstallerCredentialEncryptor
{
    /**
     * Encrypts plain-text mail accounts stored in SMTP and user mailbox tables without clobbering ciphertext.
     *
     * @param PDO                     $pdo
     * @param string                  $prefix
     * @param AesGcmEncryptionService $encryption
     * @param array<string, string>   $mailAccounts
     * @param string                  $defaultMailPass
     */
    public function encryptMailCredentials(
        PDO $pdo,
        string $prefix,
        AesGcmEncryptionService $encryption,
        array $mailAccounts,
        string $defaultMailPass
    ): void {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $this->encryptSmtpCredentials($pdo, $safePrefix, $encryption, $mailAccounts, $defaultMailPass);
        $this->encryptMailboxCredentials($pdo, $safePrefix, $encryption, $mailAccounts, $defaultMailPass);
    }

    /**
     * @param array<string, string> $mailAccounts
     */
    private function encryptSmtpCredentials(
        PDO $pdo,
        string $prefix,
        AesGcmEncryptionService $encryption,
        array $mailAccounts,
        string $defaultMailPass
    ): void {
        $rawTable = $prefix . 'mod_mail_smtp_records';
        if (!$this->tableExists($pdo, $rawTable)) {
            return;
        }

        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $smtpStmt = $pdo->query("SELECT `id`, `username`, `password` FROM {$quotedTable}");
        if ($smtpStmt === false) {
            return;
        }

        $smtpRows = $smtpStmt->fetchAll();
        $smtpUpd = $pdo->prepare("UPDATE {$quotedTable} SET `password` = :pwd WHERE `id` = :id");

        foreach ($smtpRows as $sRow) {
            $fullLogin = trim((string) $sRow['username']);
            $rawPass = $this->resolvePlaintextPassword(
                $fullLogin,
                (string) $sRow['password'],
                $encryption,
                $mailAccounts,
                $defaultMailPass
            );
            if ($rawPass === null) {
                continue;
            }
            $encrypted = $encryption->encrypt($rawPass);
            $smtpUpd->execute([':pwd' => $encrypted, ':id' => (int) $sRow['id']]);
        }
    }

    /**
     * @param array<string, string> $mailAccounts
     */
    private function encryptMailboxCredentials(
        PDO $pdo,
        string $prefix,
        AesGcmEncryptionService $encryption,
        array $mailAccounts,
        string $defaultMailPass
    ): void {
        $rawTable = $prefix . 'mod_user_mailboxes_records';
        if (!$this->tableExists($pdo, $rawTable)) {
            return;
        }

        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $mboxStmt = $pdo->query("SELECT `id`, `email`, `username`, `password` FROM {$quotedTable}");
        if ($mboxStmt === false) {
            return;
        }

        $mboxRows = $mboxStmt->fetchAll();
        $mboxUpd = $pdo->prepare(
            "UPDATE {$quotedTable} SET `password` = :pwd, `smtp_password` = :spwd, `sync_status` = 'ok' "
            . 'WHERE `id` = :id'
        );

        foreach ($mboxRows as $mRow) {
            $fullEmail = trim((string) $mRow['email']);
            $rawPass = $this->resolvePlaintextPassword(
                $fullEmail,
                (string) $mRow['password'],
                $encryption,
                $mailAccounts,
                $defaultMailPass
            );
            if ($rawPass === null) {
                continue;
            }
            $encrypted = $encryption->encrypt($rawPass);
            $mboxUpd->execute([
                ':pwd'  => $encrypted,
                ':spwd' => $encrypted,
                ':id'   => (int) $mRow['id'],
            ]);
        }
    }

    /**
     * Resolves plaintext password to encrypt, returning null when existing ciphertext must be preserved or empty.
     *
     * @param array<string, string> $mailAccounts
     */
    private function resolvePlaintextPassword(
        string $accountKey,
        string $storedPass,
        AesGcmEncryptionService $encryption,
        array $mailAccounts,
        string $defaultMailPass,
    ): ?string {
        $userPart = explode('@', $accountKey)[0];
        $explicit = $mailAccounts[$accountKey] ?? ($mailAccounts[$userPart] ?? null);
        if ($explicit !== null && $explicit !== '') {
            return $explicit;
        }
        if ($encryption->isEncrypted($storedPass)) {
            return null;
        }
        $candidate = $storedPass !== '' ? $storedPass : $defaultMailPass;

        return $candidate !== '' ? $candidate : null;
    }

    /**
     * Checks if a table exists in the database using strictly parameterized metadata queries.
     */
    private function tableExists(PDO $pdo, string $tableName): bool
    {
        SqlIdentifierValidator::assertIdentifier($tableName, 'table');
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1';
        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            return false;
        }
        $stmt->execute([':t' => $tableName]);
        $exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $exists;
    }
}
