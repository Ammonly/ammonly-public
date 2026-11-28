<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Auth;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Mail\Domain\Exception\WebmailAuthException;
use App\Modules\Mail\Domain\Model\UserMailbox;
use PDO;

/**
 * Enterprise Mailbox Settings & Ordering Manager across tiers (p_, h_, c_, s_).
 */
final readonly class MailboxSettingsManager
{
    private const string TABLE_MAILBOXES = 'mod_user_mailboxes_records';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?EncryptionServiceInterface $encryption = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * @param array<UserMailbox> $mailboxes
     * @return array<UserMailbox>
     */
    public function resolveDefaultMailboxesForUser(array $mailboxes, int $userId): array
    {
        if ($mailboxes === []) {
            return [];
        }
        if (count($mailboxes) === 1) {
            return [$mailboxes[0]->withIsDefault(true)];
        }

        $defaultIndex = array_find_key(
            $mailboxes,
            static fn(UserMailbox $mbox): bool => $mbox->isDefaultForUser($userId)
        ) ?? array_find_key(
            $mailboxes,
            static fn(UserMailbox $mbox): bool => $mbox->isDefault && $mbox->owner === $userId
        ) ?? 0;

        $result = [];
        foreach ($mailboxes as $idx => $mbox) {
            $result[] = $mbox->withIsDefault($idx === $defaultIndex);
        }

        return $result;
    }

    /**
     * @param array<UserMailbox>   $userMailboxes
     * @param array<string, mixed> $data
     */
    public function updateMailboxSettings(
        array $userMailboxes,
        int $mailboxId,
        int $userId,
        array $data,
        ?PermissionContext $ctx = null,
    ): bool {
        $targetMailbox = $this->findUserMailbox($userMailboxes, $mailboxId);
        if ($targetMailbox === null) {
            return false;
        }
        if (!$this->canEditGlobalMailboxSettings($targetMailbox, $userId, $ctx)) {
            return $this->handleRestrictedSettingsUpdate($userMailboxes, $targetMailbox, $mailboxId, $userId, $data);
        }

        $isDefault = $this->parseToggleSetting($data, 'is_default', 0);
        if ($isDefault === 1) {
            $this->resetOtherDefaultMailboxes($userMailboxes, $mailboxId, $userId);
        }

        $table = $this->tablePrefix . self::TABLE_MAILBOXES;
        $params = [
            ':id'                  => $mailboxId,
            ':from_name'           => trim((string) ($data['from_name'] ?? '')),
            ':smtp_reply_to_email' => $this->parseNullableString($data, 'smtp_reply_to_email'),
            ':folder_sent'         => $this->parseNullableString($data, 'folder_sent'),
            ':folder_drafts'       => $this->parseNullableString($data, 'folder_drafts'),
            ':folder_trash'        => $this->parseNullableString($data, 'folder_trash'),
            ':folder_spam'         => $this->parseNullableString($data, 'folder_spam'),
            ':folder_archive'      => $this->parseNullableString($data, 'folder_archive'),
            ':signature_html'      => !empty($data['signature_html'])
                ? HtmlSanitizerService::sanitizeOutgoingEmail((string) $data['signature_html'])
                : null,
            ':is_default'          => $isDefault,
            ':default_for_users'   => $this->computeTargetDefaultUsers($targetMailbox, $userId, $isDefault),
            ':show_badge'          => $this->parseToggleSetting($data, 'show_badge', 1),
            ':notify_new_mail'     => $this->parseToggleSetting($data, 'notify_new_mail', 1),
        ];

        $smimeSql = $this->appendSmimeUpdateBindings($table, $mailboxId, $data, $params);
        $sql = "UPDATE `{$table}` SET "
            . '`from_name` = :from_name, `smtp_reply_to_email` = :smtp_reply_to_email, '
            . '`folder_sent` = :folder_sent, `folder_drafts` = :folder_drafts, '
            . '`folder_trash` = :folder_trash, `folder_spam` = :folder_spam, '
            . '`folder_archive` = :folder_archive, `signature_html` = :signature_html, '
            . '`is_default` = :is_default, `default_for_users` = :default_for_users, '
            . '`show_badge` = :show_badge, `notify_new_mail` = :notify_new_mail'
            . $smimeSql
            . ', `updated_at` = CURRENT_TIMESTAMP(6) WHERE `id` = :id LIMIT 1';

        return $this->pdo->prepare($sql)->execute($params);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $params
     */
    private function appendSmimeUpdateBindings(
        string $rawTable,
        int $mailboxId,
        array $data,
        array &$params
    ): string {
        $hasSmimeInput = array_key_exists('smime_cert_pem', $data)
            || array_key_exists('smime_private_key', $data)
            || array_key_exists('smime_sign_default', $data);
        if (!$hasSmimeInput) {
            return '';
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $cols = $driver === 'mysql' ? ['smime_cert_pem'] : SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        if ($driver !== 'mysql' && !in_array('smime_cert_pem', $cols, true)) {
            return '';
        }

        $clauses = [
            '`smime_cert_pem` = :smime_cert_pem',
            '`smime_sign_default` = :smime_sign_default',
        ];
        $params[':smime_cert_pem'] = $this->parseNullableString($data, 'smime_cert_pem');
        $params[':smime_sign_default'] = $this->parseToggleSetting($data, 'smime_sign_default', 0);

        $rawKey = trim((string) ($data['smime_private_key'] ?? ''));
        if ($rawKey !== '' && $this->encryption !== null) {
            $clauses[] = '`smime_private_key_encrypted` = :smime_key_enc';
            $params[':smime_key_enc'] = MailboxSecretCipher::encrypt(
                $this->encryption, $rawKey, $this->tablePrefix, $mailboxId
            );
        }
        $rawPass = trim((string) ($data['smime_passphrase'] ?? ''));
        if ($rawPass !== '' && $this->encryption !== null) {
            $clauses[] = '`smime_passphrase_encrypted` = :smime_pass_enc';
            $params[':smime_pass_enc'] = MailboxSecretCipher::encrypt(
                $this->encryption, $rawPass, $this->tablePrefix, $mailboxId
            );
        }

        return ', ' . implode(', ', $clauses);
    }

    private function canEditGlobalMailboxSettings(
        UserMailbox $mailbox,
        int $userId,
        ?PermissionContext $ctx
    ): bool {
        if ($mailbox->owner === $userId) {
            return true;
        }
        if ($ctx === null || !$ctx->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($ctx, 'edit', 'user_mailboxes');
    }

    /**
     * @param array<UserMailbox>   $userMailboxes
     * @param array<string, mixed> $data
     */
    private function handleRestrictedSettingsUpdate(
        array $userMailboxes,
        UserMailbox $targetMailbox,
        int $mailboxId,
        int $userId,
        array $data
    ): bool {
        if ($this->hasGlobalColumnMutation($targetMailbox, $data)) {
            throw new WebmailAuthException('Permission denied: cannot modify global settings of a shared mailbox.');
        }

        $isDefault = $this->parseToggleSetting($data, 'is_default', 0);
        if ($isDefault === 1) {
            $this->resetOtherDefaultMailboxes($userMailboxes, $mailboxId, $userId);
        }

        $targetUsers = $targetMailbox->defaultForUsers;
        if ($isDefault === 1 && !in_array($userId, $targetUsers, true)) {
            $targetUsers[] = $userId;
        } elseif ($isDefault === 0) {
            $targetUsers = array_values(array_filter($targetUsers, static fn(int $id): bool => $id !== $userId));
        }
        $this->saveDefaultForUsers($mailboxId, $targetUsers);

        return true;
    }

    /** @param array<string, mixed> $data */
    private function hasGlobalColumnMutation(UserMailbox $mailbox, array $data): bool
    {
        if (!empty($data['smime_private_key']) || !empty($data['smime_passphrase'])) {
            return true;
        }
        $globalFields = [
            'from_name'           => $mailbox->fromName,
            'smtp_reply_to_email' => $mailbox->smtpReplyToEmail ?? '',
            'signature_html'      => $mailbox->signatureHtml ?? '',
            'folder_sent'         => $mailbox->folderSent ?? '',
            'folder_trash'        => $mailbox->folderTrash ?? '',
            'folder_drafts'       => $mailbox->folderDrafts ?? '',
            'folder_spam'         => $mailbox->folderSpam ?? '',
            'folder_archive'      => $mailbox->folderArchive ?? '',
            'smime_cert_pem'      => $mailbox->smimeCertPem ?? '',
        ];

        foreach ($globalFields as $key => $currentValue) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $rawVal = (string) ($data[$key] ?? '');
            $incoming = $key === 'signature_html' ? $rawVal : trim($rawVal);
            if ($incoming !== $currentValue) {
                return true;
            }
        }

        return false;
    }

    /** @param array<UserMailbox> $mailboxes */
    public function findUserMailbox(array $mailboxes, int $mailboxId): ?UserMailbox
    {
        return array_find($mailboxes, static fn(UserMailbox $mbox): bool => $mbox->id === $mailboxId);
    }

    /** @param array<UserMailbox> $mailboxes */
    public function resetOtherDefaultMailboxes(array $mailboxes, int $mailboxId, int $userId): void
    {
        $table = $this->tablePrefix . self::TABLE_MAILBOXES;
        $this->pdo->prepare("UPDATE `{$table}` SET `is_default` = 0 WHERE `owner` = :user_id")
            ->execute([':user_id' => $userId]);

        foreach ($mailboxes as $otherMbox) {
            if ($otherMbox->id !== $mailboxId && $otherMbox->isDefaultForUser($userId)) {
                $otherUsers = array_values(array_filter(
                    $otherMbox->defaultForUsers,
                    static fn(int $id): bool => $id !== $userId
                ));
                $this->saveDefaultForUsers($otherMbox->id, $otherUsers);
            }
        }
    }

    public function computeTargetDefaultUsers(UserMailbox $targetMailbox, int $userId, int $isDefault): ?string
    {
        $targetUsers = $targetMailbox->defaultForUsers;
        $hasUser = in_array($userId, $targetUsers, true);
        if ($isDefault === 1 && !$hasUser) {
            $targetUsers[] = $userId;
        } elseif ($isDefault === 0 && $hasUser) {
            $targetUsers = array_values(array_filter($targetUsers, static fn(int $id): bool => $id !== $userId));
        }

        return empty($targetUsers) ? null : json_encode(array_values(array_unique($targetUsers)));
    }

    /** @param array<int> $users */
    public function saveDefaultForUsers(int $mailboxId, array $users): void
    {
        $encoded = empty($users) ? null : json_encode(array_values(array_unique($users)));
        $table = $this->tablePrefix . self::TABLE_MAILBOXES;
        $this->pdo->prepare("UPDATE `{$table}` SET `default_for_users` = :val WHERE `id` = :id LIMIT 1")
            ->execute([':val' => $encoded, ':id' => $mailboxId]);
    }

    /**
     * @param array<UserMailbox> $userMailboxes
     * @param array<int>         $mailboxIds
     */
    public function reorderMailboxes(array $userMailboxes, array $mailboxIds): bool
    {
        $allowedIds = array_map(static fn(UserMailbox $m): int => $m->id, $userMailboxes);
        $order = 10;
        $table = $this->tablePrefix . self::TABLE_MAILBOXES;
        $stmt = $this->pdo->prepare("UPDATE `{$table}` SET `sort_order` = :order WHERE `id` = :id LIMIT 1");
        foreach ($mailboxIds as $rawId) {
            $mboxId = (int) $rawId;
            if (in_array($mboxId, $allowedIds, true)) {
                $stmt->execute([':order' => $order, ':id' => $mboxId]);
                $order += 10;
            }
        }
        return true;
    }

    /**
     * @param array<UserMailbox> $userMailboxes
     * @return array<int>|null
     */
    public function computeMovedMailboxIds(array $userMailboxes, int $mailboxId, string $direction): ?array
    {
        $ids = array_map(static fn(UserMailbox $m): int => $m->id, $userMailboxes);
        $currentIndex = array_search($mailboxId, $ids, true);
        if ($currentIndex === false) {
            return null;
        }
        $targetIndex = $direction === 'up' ? $currentIndex - 1 : $currentIndex + 1;
        if ($targetIndex < 0 || $targetIndex >= count($ids)) {
            return null;
        }
        $temp = $ids[$currentIndex];
        $ids[$currentIndex] = $ids[$targetIndex];
        $ids[$targetIndex] = $temp;

        return $ids;
    }

    /** @param array<UserMailbox> $userMailboxes */
    public function moveMailbox(array $userMailboxes, int $mailboxId, string $direction): bool
    {
        $newIds = $this->computeMovedMailboxIds($userMailboxes, $mailboxId, $direction);
        return $newIds !== null && $this->reorderMailboxes($userMailboxes, $newIds);
    }

    /** @param array<string, mixed> $data */
    public function parseToggleSetting(array $data, string $key, int $default = 1): int
    {
        if (!isset($data[$key])) {
            return $default;
        }

        return !empty($data[$key]) ? 1 : 0;
    }

    /** @param array<string, mixed> $data */
    public function parseNullableString(array $data, string $key): ?string
    {
        return !empty($data[$key]) ? trim((string) $data[$key]) : null;
    }
}
