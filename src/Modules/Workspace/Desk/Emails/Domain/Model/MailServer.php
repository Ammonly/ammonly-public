<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Mail Server Infrastructure Node Aggregate Model.
 *
 * Encapsulates incoming (IMAP) and outgoing (SMTP) server hostnames, ports,
 * TLS policies, and domain verification statuses (SPF, DKIM, DMARC).
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailServer
{
    /**
     * MailServer constructor.
     *
     * @param int         $id                  Primary ID.
     * @param string      $name                Server display name.
     * @param string      $code                Unique machine code.
     * @param string      $imapHost            IMAP server hostname.
     * @param int         $imapPort            IMAP port (default 993).
     * @param string      $imapEncryption      IMAP encryption (ssl, tls, starttls, none).
     * @param string      $smtpHost            SMTP server hostname.
     * @param int         $smtpPort            SMTP port (default 465).
     * @param string      $smtpEncryption      SMTP encryption (ssl, tls, starttls, none).
     * @param bool        $requireTls          Whether TLS is mandatory.
     * @param bool        $allowSelfSigned     Whether self-signed certificates are accepted.
     * @param bool        $isPublicForUsers  Whether accessible to User profile.
     * @param bool        $isDefault           Whether system default server.
     * @param string      $spfStatus           SPF record check status.
     * @param string      $dkimStatus          DKIM signature check status.
     * @param string      $dmarcStatus         DMARC policy status.
     * @param string|null $description         Optional server notes.
     * @param bool        $isActive            Active status flag.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $code,
        public string $imapHost,
        public int $imapPort,
        public string $imapEncryption,
        public string $smtpHost,
        public int $smtpPort,
        public string $smtpEncryption,
        public bool $requireTls = true,
        public bool $allowSelfSigned = false,
        public bool $isPublicForUsers = true,
        public bool $isDefault = false,
        public string $spfStatus = 'valid',
        public string $dkimStatus = 'valid',
        public string $dmarcStatus = 'valid',
        public ?string $description = null,
        public bool $isActive = true,
        public bool $sieveEnabled = false,
        public ?string $sieveHost = null,
        public int $sievePort = 4190,
        public ?int $oauthIntegrationId = null,
        public string $sieveEncryption = 'starttls',
        public ?int $passwordIntegrationId = null,
        public bool $passwordChangeEnabled = false,
    ) {
    }

    /**
     * Instantiates MailServer from database row.
     *
     * @param array<string, mixed> $row Database associative record.
     * @return self Populated MailServer instance.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            code: (string) ($row['code'] ?? ''),
            imapHost: (string) ($row['imap_host'] ?? ''),
            imapPort: (int) ($row['imap_port'] ?? 993),
            imapEncryption: (string) ($row['imap_encryption'] ?? 'ssl'),
            smtpHost: (string) ($row['smtp_host'] ?? ''),
            smtpPort: (int) ($row['smtp_port'] ?? 465),
            smtpEncryption: (string) ($row['smtp_encryption'] ?? 'ssl'),
            requireTls: (bool) ($row['require_tls'] ?? true),
            allowSelfSigned: (bool) ($row['allow_self_signed'] ?? false),
            isPublicForUsers: (bool) ($row['is_public_for_users'] ?? true),
            isDefault: (bool) ($row['is_default'] ?? false),
            spfStatus: (string) ($row['spf_status'] ?? 'valid'),
            dkimStatus: (string) ($row['dkim_status'] ?? 'valid'),
            dmarcStatus: (string) ($row['dmarc_status'] ?? 'valid'),
            description: isset($row['description']) && (string) $row['description'] !== ''
                ? (string) $row['description']
                : null,
            isActive: ((int) ($row['special_access'] ?? ($row['is_active'] ?? 1))) === 1,
            sieveEnabled: !empty($row['sieve_enabled']),
            sieveHost: isset($row['sieve_host']) && trim((string) $row['sieve_host']) !== ''
                ? trim((string) $row['sieve_host'])
                : null,
            sievePort: isset($row['sieve_port']) && (int) $row['sieve_port'] > 0 ? (int) $row['sieve_port'] : 4190,
            oauthIntegrationId: !empty($row['oauth_integration_id']) ? (int) $row['oauth_integration_id'] : null,
            sieveEncryption: isset($row['sieve_encryption']) && trim((string) $row['sieve_encryption']) !== ''
                ? strtolower(trim((string) $row['sieve_encryption']))
                : 'starttls',
            passwordIntegrationId: !empty($row['password_integration_id'])
                ? (int) $row['password_integration_id']
                : null,
            passwordChangeEnabled: !empty($row['password_change_enabled'])
                || !empty($row['password_integration_id']),
        );
    }
}
