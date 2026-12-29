<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * SMTP Server Configuration Aggregate Model.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailSmtp
{
    /**
     * MailSmtp constructor.
     *
     * @param int         $id             Primary ID.
     * @param string      $name           Server display name.
     * @param string      $host           Host address.
     * @param int         $port           Port number (25, 465, 587).
     * @param string      $security       Security protocol (none, tls, ssl, starttls).
     * @param string      $authMethod     Authentication method (login, plain, cram-md5).
     * @param string      $username       SMTP login username.
     * @param string      $password       SMTP password.
     * @param string      $fromEmail      Default sender email.
     * @param string      $fromName       Default sender name.
     * @param string|null $replyToEmail   Optional reply-to email.
     * @param int         $timeoutSeconds Socket timeout in seconds.
     * @param bool        $isDefault      Whether server is system default.
     * @param bool        $isActive       Whether server is active.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $host,
        public int $port,
        public string $security,
        public string $authMethod,
        public string $username,
        public string $password,
        public string $fromEmail,
        public string $fromName,
        public ?string $replyToEmail = null,
        public int $timeoutSeconds = 30,
        public bool $isDefault = false,
        public bool $isActive = true,
        public ?int $mailServerId = null
    ) {
    }

    /**
     * Instantiates MailSmtp from database row.
     *
     * @param array<string, mixed> $row Database associative record.
     * @return self Populated MailSmtp instance.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int)($row['id'] ?? 0),
            name: (string)($row['name'] ?? ''),
            host: (string)($row['host'] ?? ''),
            port: (int)($row['port'] ?? 587),
            security: (string)($row['security'] ?? 'tls'),
            authMethod: (string)($row['auth_method'] ?? 'login'),
            username: (string)($row['username'] ?? ''),
            password: (string)($row['password'] ?? ''),
            fromEmail: (string)($row['from_email'] ?? ''),
            fromName: (string)($row['from_name'] ?? ''),
            replyToEmail: isset($row['reply_to_email']) && (string)$row['reply_to_email'] !== ''
                ? (string)$row['reply_to_email']
                : null,
            timeoutSeconds: (int)($row['timeout_seconds'] ?? 30),
            isDefault: (bool)($row['is_default'] ?? false),
            isActive: ((int) ($row['special_access'] ?? ($row['is_active'] ?? 1))) === 1,
            mailServerId: isset($row['mail_server_id']) && $row['mail_server_id'] !== ''
                ? (int)$row['mail_server_id']
                : null
        );
    }
}
