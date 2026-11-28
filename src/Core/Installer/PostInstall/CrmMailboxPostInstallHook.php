<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\Contract\PostInstallHookInterface;
use PDO;
use PDOException;

/**
 * Configures default system mailbox for the primary CRM user after CRM tier installation.
 *
 * @package App\Core\Installer\PostInstall
 */
final class CrmMailboxPostInstallHook implements PostInstallHookInterface
{
    /**
     * {@inheritdoc}
     */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void
    {
        unset($tierConfig);
        SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $targetUser = (string) ($options['crm_user'] ?? $options['user'] ?? 'crm');
        $targetEmail = (string) ($options['crm_email'] ?? $options['email'] ?? 'crm@localhost.localdomain');

        $usersTable = SqlIdentifierValidator::quote($prefix . 'mod_users_records');
        $userLookup = $pdo->prepare(
            "SELECT `id` FROM {$usersTable} WHERE `username` = :u LIMIT 1"
        );
        $userLookup->execute([':u' => $targetUser]);
        $userId = (int) $userLookup->fetchColumn();

        if ($userId <= 0) {
            return;
        }

        $mailboxTable = SqlIdentifierValidator::quote($prefix . 'mod_user_mailboxes_records');
        try {
            $checkTable = $pdo->query("SELECT 1 FROM {$mailboxTable} LIMIT 1");
            if ($checkTable === false) {
                return;
            }
        } catch (PDOException $e) {
            error_log('[CrmMailboxPostInstallHook] Mailbox table unavailable: ' . $e->getMessage());
            return;
        }

        $resetStmt = $pdo->prepare(
            "UPDATE {$mailboxTable} SET `is_default` = 0 WHERE `owner` = :uid AND `email` <> :email"
        );
        $resetStmt->execute([':uid' => $userId, ':email' => $targetEmail]);

        $stmt = $pdo->prepare(
            "UPDATE {$mailboxTable} "
            . 'SET `is_default` = 1, `owner` = :uid, `default_for_users` = :uids, '
            . "`status` = 'active', `special_access` = 1 "
            . 'WHERE `email` = :email'
        );
        $stmt->execute([
            ':uid'   => $userId,
            ':uids'  => json_encode([$userId]),
            ':email' => $targetEmail,
        ]);
    }
}
