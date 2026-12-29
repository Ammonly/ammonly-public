<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * User and Business Mailbox Aggregate Model.
 *
 * Encapsulates incoming protocol (IMAP/JMAP), dedicated outgoing SMTP transport,
 * special folder mappings, and synchronization sequence metadata.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class UserMailbox
{
    /**
     * UserMailbox constructor.
     *
     * @param int         $id                Primary ID.
     * @param string      $name              Mailbox label / account name.
     * @param string      $email             Email address.
     * @param string      $fromName          Display sender name.
     * @param int         $mailServerId      Associated MailServer ID.
     * @param string      $protocolType      Protocol type ('imap', 'jmap', 'exchange').
     * @param string      $username          Login username.
     * @param string      $password          AEAD encrypted password.
     * @param string|null $smtpHost          Dedicated SMTP hostname or null for server fallback.
     * @param int|null    $smtpPort          Dedicated SMTP port or null for server fallback.
     * @param string      $smtpEncryption    Dedicated SMTP encryption ('ssl', 'tls', 'starttls', 'none').
     * @param string      $smtpAuthMethod    Dedicated SMTP auth method ('login', 'plain', 'cram-md5').
     * @param string|null $smtpUsername      Dedicated SMTP username or null for mailbox fallback.
     * @param string|null $smtpPassword      Dedicated AEAD encrypted SMTP password or null for fallback.
     * @param string|null $smtpFromEmail     Dedicated SMTP sender email or null for mailbox fallback.
     * @param string|null $smtpFromName      Dedicated SMTP sender name or null for mailbox fallback.
     * @param string|null $smtpReplyToEmail  Dedicated reply-to email.
     * @param string      $folderInbox       Mapped Inbox folder name.
     * @param string|null $folderSent        Mapped Sent folder name.
     * @param string|null $folderDrafts      Mapped Drafts folder name.
     * @param string|null $folderTrash       Mapped Trash folder name.
     * @param string|null $folderSpam        Mapped Spam folder name.
     * @param string|null $folderArchive     Mapped Archive folder name.
     * @param string|null $signatureHtml     Configured HTML signature or null.
     * @param array<string, mixed>|null $folderOrder Custom folder ordering.
     * @param array<string, mixed>|null $cachedFolders Cached folder tree hierarchy.
     * @param int|null    $highestModseq     IMAP CONDSTORE highest modification sequence.
     * @param int|null    $uidNext           IMAP UIDNEXT expected next message UID.
     * @param int|null    $uidValidity       IMAP UIDVALIDITY mailbox identifier.
     * @param bool        $isShared          Whether shared among team members.
     * @param bool        $isDefault         Whether this is the default/primary mailbox.
     * @param bool        $showBadge         Whether unread count is included in topbar badge.
     * @param bool        $notifyNewMail     Whether new mail triggers desktop notifications.
     * @param int         $sortOrder         Display ordering sequence.
     * @param string      $syncStatus        Status: ok, auth_error, connection_error, pending.
     * @param string|null $lastSyncAt        Last successful sync timestamp.
     * @param bool        $isActive          Active flag.
     * @param int         $owner             Owner user ID.
     * @param array<int>  $coOwners          List of co-owner user IDs.
     * @param array<int>  $defaultForUsers   List of user IDs for whom this mailbox is default.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public string $fromName,
        public int $mailServerId,
        public string $protocolType = 'imap',
        public string $username = '',
        public string $password = '',
        public ?string $smtpHost = null,
        public ?int $smtpPort = 465,
        public string $smtpEncryption = 'ssl',
        public string $smtpAuthMethod = 'login',
        public ?string $smtpUsername = null,
        public ?string $smtpPassword = null,
        public ?string $smtpFromEmail = null,
        public ?string $smtpFromName = null,
        public ?string $smtpReplyToEmail = null,
        public string $folderInbox = 'INBOX',
        public ?string $folderSent = null,
        public ?string $folderDrafts = null,
        public ?string $folderTrash = null,
        public ?string $folderSpam = null,
        public ?string $folderArchive = null,
        public ?string $signatureHtml = null,
        public ?array $folderOrder = null,
        public ?array $cachedFolders = null,
        public ?int $highestModseq = null,
        public ?int $uidNext = null,
        public ?int $uidValidity = null,
        public bool $isShared = false,
        public bool $isDefault = false,
        public bool $showBadge = true,
        public bool $notifyNewMail = true,
        public int $sortOrder = 0,
        public string $syncStatus = 'ok',
        public ?string $lastSyncAt = null,
        public bool $isActive = true,
        public int $owner = 1,
        public array $coOwners = [],
        public array $defaultForUsers = [],
        public string $authMethod = 'password',
        public ?int $oauthIntegrationId = null,
        public ?string $oauthAccessTokenEncrypted = null,
        public ?string $oauthRefreshTokenEncrypted = null,
        public ?string $oauthTokenExpiresAt = null,
        public ?string $smimeCertPem = null,
        public ?string $smimePrivateKeyEncrypted = null,
        public ?string $smimePassphraseEncrypted = null,
        public bool $smimeSignDefault = false,
        public bool $requireMfaUnlock = false,
        public ?string $pendingPasswordRequestUuid = null,
        public ?string $pendingPasswordExpiresAt = null,
    ) {
    }

    /**
     * Extracts a nullable string from array if set and not empty.
     *
     * @param array<string, mixed> $row Database record.
     * @param string               $key Field key.
     * @return string|null Non-empty string or null.
     */
    private static function stringOrNull(array $row, string $key): ?string
    {
        return isset($row[$key]) && $row[$key] !== '' ? (string) $row[$key] : null;
    }

    /**
     * Safely decodes a JSON or array field from database row.
     *
     * @param mixed $value Raw field value.
     * @return array<string, mixed>|null Decoded array or null.
     */
    private static function decodeJsonArray(mixed $value): ?array
    {
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : null;
        }

        return is_array($value) ? $value : null;
    }

    /**
     * Instantiates UserMailbox from database row.
     *
     * @param array<string, mixed> $row Database record.
     * @param array<int>           $coOwners Optional co-owner user IDs.
     * @return self Populated instance.
     */
    public static function fromRow(array $row, array $coOwners = []): self
    {
        $defaultForUsers = [];
        if (isset($row['default_for_users'])) {
            $decoded = self::decodeJsonArray($row['default_for_users']);
            if (is_array($decoded)) {
                $defaultForUsers = array_map('intval', array_values($decoded));
            }
        }

        return new self(
            id: (int) ($row['id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            email: (string) ($row['email'] ?? ''),
            fromName: (string) ($row['from_name'] ?? ''),
            mailServerId: (int) ($row['mail_server_id'] ?? 0),
            protocolType: (string) ($row['protocol_type'] ?? 'imap'),
            username: (string) ($row['username'] ?? ''),
            password: (string) ($row['password'] ?? ''),
            smtpHost: self::stringOrNull($row, 'smtp_host'),
            smtpPort: isset($row['smtp_port']) ? (int) $row['smtp_port'] : null,
            smtpEncryption: (string) ($row['smtp_encryption'] ?? 'ssl'),
            smtpAuthMethod: (string) ($row['smtp_auth_method'] ?? 'login'),
            smtpUsername: self::stringOrNull($row, 'smtp_username'),
            smtpPassword: self::stringOrNull($row, 'smtp_password'),
            smtpFromEmail: self::stringOrNull($row, 'smtp_from_email'),
            smtpFromName: self::stringOrNull($row, 'smtp_from_name'),
            smtpReplyToEmail: self::stringOrNull($row, 'smtp_reply_to_email'),
            folderInbox: (string) ($row['folder_inbox'] ?? 'INBOX'),
            folderSent: self::stringOrNull($row, 'folder_sent'),
            folderDrafts: self::stringOrNull($row, 'folder_drafts'),
            folderTrash: self::stringOrNull($row, 'folder_trash'),
            folderSpam: self::stringOrNull($row, 'folder_spam'),
            folderArchive: self::stringOrNull($row, 'folder_archive'),
            signatureHtml: self::stringOrNull($row, 'signature_html'),
            folderOrder: self::decodeJsonArray($row['folder_order'] ?? null),
            cachedFolders: self::decodeJsonArray($row['cached_folders'] ?? null),
            highestModseq: isset($row['highest_modseq']) ? (int) $row['highest_modseq'] : null,
            uidNext: isset($row['uid_next']) ? (int) $row['uid_next'] : null,
            uidValidity: isset($row['uid_validity']) ? (int) $row['uid_validity'] : null,
            isShared: (bool) ($row['is_shared'] ?? false),
            isDefault: (bool) ($row['is_default'] ?? false),
            showBadge: (bool) ($row['show_badge'] ?? true),
            notifyNewMail: (bool) ($row['notify_new_mail'] ?? true),
            sortOrder: (int) ($row['sort_order'] ?? 0),
            syncStatus: (string) ($row['sync_status'] ?? 'ok'),
            lastSyncAt: self::stringOrNull($row, 'last_sync_at'),
            isActive: (($row['status'] ?? 'active') === 'active')
                && ((int) ($row['special_access'] ?? 1) === 1),
            owner: (int) ($row['owner'] ?? 1),
            coOwners: $coOwners,
            defaultForUsers: $defaultForUsers,
            authMethod: (string) ($row['auth_method'] ?? 'password'),
            oauthIntegrationId: !empty($row['oauth_integration_id']) ? (int) $row['oauth_integration_id'] : null,
            oauthAccessTokenEncrypted: self::stringOrNull($row, 'oauth_access_token_encrypted'),
            oauthRefreshTokenEncrypted: self::stringOrNull($row, 'oauth_refresh_token_encrypted'),
            oauthTokenExpiresAt: self::stringOrNull($row, 'oauth_token_expires_at'),
            smimeCertPem: self::stringOrNull($row, 'smime_cert_pem'),
            smimePrivateKeyEncrypted: self::stringOrNull($row, 'smime_private_key_encrypted'),
            smimePassphraseEncrypted: self::stringOrNull($row, 'smime_passphrase_encrypted'),
            smimeSignDefault: !empty($row['smime_sign_default']),
            requireMfaUnlock: !empty($row['require_mfa_unlock']),
            pendingPasswordRequestUuid: self::stringOrNull($row, 'pending_password_request_uuid'),
            pendingPasswordExpiresAt: self::stringOrNull($row, 'pending_password_expires_at'),
        );
    }

    /** Returns whether this mailbox uses OAuth 2.0 (`XOAUTH2`) SASL authentication. */
    public function isOAuth2(): bool
    {
        return strtolower(trim($this->authMethod)) === 'xoauth2';
    }

    /**
     * Checks if this mailbox is configured as default for the given user ID.
     *
     * @param int $userId Target user ID.
     * @return bool True if mailbox is marked default for user.
     */
    public function isDefaultForUser(int $userId): bool
    {
        return in_array($userId, $this->defaultForUsers, true);
    }

    /**
     * Checks if credentials are saved and configured for autologin.
     *
     * @return bool True if password is set and not empty.
     */
    public function hasAutoLogin(): bool
    {
        if ($this->isOAuth2()) {
            $token = $this->oauthRefreshTokenEncrypted
                ?? $this->oauthAccessTokenEncrypted
                ?? $this->password;

            return trim($token) !== '';
        }

        return trim($this->password) !== '';
    }

    /**
     * Creates a mutated clone of this mailbox with updated properties.
     *
     * @param array<string, mixed> $overrides Overridden properties.
     */
    private function copyWith(array $overrides): self
    {
        $props = get_object_vars($this);
        foreach ($overrides as $key => $value) {
            $props[$key] = $value;
        }

        return new self(...$props);
    }

    /**
     * Returns a clone of this mailbox with updated isDefault flag.
     *
     * @param bool $isDefault New default flag status for the requesting user context.
     * @return self New instance with updated isDefault flag.
     */
    public function withIsDefault(bool $isDefault): self
    {
        return $this->copyWith(['isDefault' => $isDefault]);
    }

    /**
     * Returns a clone of this mailbox with a decrypted password for protocol connections.
     *
     * @param string $plainPassword Plaintext decrypted password.
     * @return self New instance with decrypted password.
     */
    public function withDecryptedPassword(string $plainPassword): self
    {
        return $this->copyWith(['password' => $plainPassword]);
    }
}
