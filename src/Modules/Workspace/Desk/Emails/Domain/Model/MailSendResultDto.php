<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Mail Send Operation Result Data Transfer Object.
 *
 * Encapsulates delivery outcome, server response message, and assigned Message-ID.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailSendResultDto
{
    /**
     * MailSendResultDto constructor.
     *
     * @param bool        $isSuccess   Whether email was accepted for delivery.
     * @param string      $message     Descriptive status or error message.
     * @param string|null $messageId   Assigned RFC 822 Message-ID.
     * @param string|null $savedSentUid UID of the saved message in Sent folder.
     */
    public function __construct(
        public bool $isSuccess,
        public string $message,
        public ?string $messageId = null,
        public ?string $savedSentUid = null
    ) {
    }

    /**
     * Creates successful result.
     *
     * @param string      $messageId Assigned Message-ID.
     * @param string|null $sentUid   Saved Sent UID.
     * @return self Populated instance.
     */
    public static function success(string $messageId, ?string $sentUid = null): self
    {
        return new self(true, 'Message sent successfully.', $messageId, $sentUid);
    }

    /**
     * Creates failure result.
     *
     * @param string $errorMessage Error details.
     * @return self Populated instance.
     */
    public static function failure(string $errorMessage): self
    {
        return new self(false, $errorMessage);
    }
}
