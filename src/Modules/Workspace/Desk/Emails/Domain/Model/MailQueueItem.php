<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Outgoing Email Queue Record Aggregate Model.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailQueueItem
{
    /**
     * MailQueueItem constructor.
     *
     * @param int                    $id              Queue item ID.
     * @param int|null               $templateId      Originating template ID.
     * @param int                    $smtpId          SMTP server ID to use.
     * @param string                 $recipientEmail  Recipient email address.
     * @param string|null            $recipientName   Optional recipient name.
     * @param string|null            $ccEmails        Optional CC addresses (comma-separated).
     * @param string|null            $bccEmails       Optional BCC addresses (comma-separated).
     * @param string                 $subject         Email subject.
     * @param string                 $bodyHtml        HTML body.
     * @param string|null            $bodyText        Plain text body.
     * @param array<int, string>     $attachments     File attachment paths.
     * @param string                 $status          Queue status (pending, processing, sent, failed, cancelled).
     * @param string                 $priority        Priority (urgent, high, normal).
     * @param string                 $dispatchMode    Dispatch mode (automatic, manual).
     * @param int                    $attemptsCount   Current execution attempts count.
     * @param int                    $maxAttempts     Maximum delivery attempts.
     * @param string|null            $lastError       Last delivery error message.
     * @param DateTimeImmutable|null $scheduledAt     Scheduled send time.
     * @param DateTimeImmutable|null $sentAt          Actual sent timestamp.
     * @param array<string, string>  $headers         Optional custom RFC 5322 / RFC 8058 MIME headers.
     */
    public function __construct(
        public int $id,
        public ?int $templateId,
        public int $smtpId,
        public string $recipientEmail,
        public ?string $recipientName = null,
        public ?string $ccEmails = null,
        public ?string $bccEmails = null,
        public string $subject = '',
        public string $bodyHtml = '',
        public ?string $bodyText = null,
        public array $attachments = [],
        public string $status = 'pending',
        public string $priority = 'normal',
        public string $dispatchMode = 'automatic',
        public int $attemptsCount = 0,
        public int $maxAttempts = 3,
        public ?string $lastError = null,
        public ?DateTimeImmutable $scheduledAt = null,
        public ?DateTimeImmutable $sentAt = null,
        public array $headers = [],
    ) {
    }

    /**
     * Instantiates MailQueueItem from database record.
     *
     * @param array<string, mixed> $row Database associative row.
     * @return self Populated MailQueueItem instance.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int)($row['id'] ?? 0),
            templateId: self::extractNullableInt($row, 'template_id'),
            smtpId: (int)($row['smtp_id'] ?? 0),
            recipientEmail: (string)($row['recipient_email'] ?? ''),
            recipientName: self::extractNullableString($row, 'recipient_name'),
            ccEmails: self::extractNullableString($row, 'cc_emails'),
            bccEmails: self::extractNullableString($row, 'bcc_emails'),
            subject: (string)($row['subject'] ?? ''),
            bodyHtml: (string)($row['body_html'] ?? ''),
            bodyText: self::extractNullableString($row, 'body_text'),
            attachments: self::extractAttachments($row),
            status: (string)($row['status'] ?? 'pending'),
            priority: (string)($row['priority'] ?? 'normal'),
            dispatchMode: (string)($row['dispatch_mode'] ?? 'automatic'),
            attemptsCount: (int)($row['attempts_count'] ?? 0),
            maxAttempts: (int)($row['max_attempts'] ?? 3),
            lastError: self::extractNullableString($row, 'last_error'),
            scheduledAt: self::extractNullableDateTime($row, 'scheduled_at'),
            sentAt: self::extractNullableDateTime($row, 'sent_at'),
            headers: self::extractHeaders($row)
        );
    }

    /**
     * Extracts nullable string from associative row.
     *
     * @param array<string, mixed> $row Database row.
     * @param string               $key Target key name.
     * @return string|null Extracted non-empty string or null.
     */
    private static function extractNullableString(array $row, string $key): ?string
    {
        $val = $row[$key] ?? null;
        return (is_string($val) && $val !== '') ? $val : null;
    }

    /**
     * Extracts positive nullable integer from row.
     *
     * @param array<string, mixed> $row Database row.
     * @param string               $key Target key name.
     * @return int|null Extracted integer ID or null.
     */
    private static function extractNullableInt(array $row, string $key): ?int
    {
        $val = (int)($row[$key] ?? 0);
        return $val > 0 ? $val : null;
    }

    /**
     * Extracts nullable DateTimeImmutable from row.
     *
     * @param array<string, mixed> $row Database row.
     * @param string               $key Target key name.
     * @return DateTimeImmutable|null Parsed datetime or null.
     */
    private static function extractNullableDateTime(array $row, string $key): ?DateTimeImmutable
    {
        $val = $row[$key] ?? null;
        return (is_string($val) && $val !== '') ? new DateTimeImmutable($val) : null;
    }

    /**
     * Extracts attachments list from row JSON string.
     *
     * @param array<string, mixed> $row Database row.
     * @return array<int, string> Array of valid string paths.
     */
    private static function extractAttachments(array $row): array
    {
        $raw = $row['attachments_json'] ?? '[]';
        $decoded = is_string($raw) ? (array)json_decode($raw, true) : [];
        return array_values(array_filter(array_map('strval', $decoded)));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function extractHeaders(array $row): array
    {
        $raw = $row['headers_json'] ?? null;
        $decoded = null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
        } elseif (is_array($raw)) {
            $decoded = $raw;
        }
        if (!is_array($decoded)) {
            return [];
        }
        $headers = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k) && trim($k) !== '' && is_scalar($v)) {
                $headers[trim($k)] = trim((string) $v);
            }
        }

        return $headers;
    }
}
