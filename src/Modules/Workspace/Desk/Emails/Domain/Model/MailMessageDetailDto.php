<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Mail Message Detail Data Transfer Object.
 *
 * Encapsulates the complete message payload for isolated reading: sanitized HTML body,
 * fallback plain-text, attachments collection, and authentication inspection badges (SPF/DKIM/DMARC).
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailMessageDetailDto
{
    /**
     * MailMessageDetailDto constructor.
     *
     * @param MailMessageSummaryDto          $summary          Lightweight header summary.
     * @param string                         $htmlBody         Sanitized HTML body content.
     * @param string                         $textBody         Plain-text fallback body.
     * @param array<MailAttachmentDto>       $attachments      Parsed message attachments.
     * @param array<string, mixed>           $headers          Key-value raw email headers.
     * @param array<string>                  $replyTo          Reply-to address collection.
     * @param array<string>                  $bcc              BCC address collection.
     * @param string                         $spfStatus        SPF check status ('pass', 'fail', 'none').
     * @param string                         $dkimStatus       DKIM signature status ('pass', 'fail', 'none').
     * @param string                         $dmarcStatus      DMARC policy status ('pass', 'fail', 'none').
     * @param bool                           $hasBlockedImages Whether remote images were blocked.
     */
    public function __construct(
        public MailMessageSummaryDto $summary,
        public string $htmlBody = '',
        public string $textBody = '',
        public array $attachments = [],
        public array $headers = [],
        public array $replyTo = [],
        public array $bcc = [],
        public string $spfStatus = 'none',
        public string $dkimStatus = 'none',
        public string $dmarcStatus = 'none',
        public bool $hasBlockedImages = false,
        public ?string $smimeStatus = null,
        public ?string $smimeLabel = null,
    ) {
    }

    /**
     * Returns whether email passed both SPF and DKIM checks.
     *
     * @return bool True if fully authenticated.
     */
    public function isAuthentic(): bool
    {
        return $this->spfStatus === 'pass' && $this->dkimStatus === 'pass';
    }

    /**
     * Returns downloadable, non-inline attachments.
     *
     * @return array<MailAttachmentDto> Non-inline attachments.
     */
    public function getDownloadableAttachments(): array
    {
        return array_values(array_filter(
            $this->attachments,
            static fn (MailAttachmentDto $att): bool => !$att->isInline
        ));
    }
}
