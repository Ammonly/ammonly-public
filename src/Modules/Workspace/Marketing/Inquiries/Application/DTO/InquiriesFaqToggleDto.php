<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for toggling public FAQ publication on a CRM Inquiry.
 */
final class InquiriesFaqToggleDto
{
    public bool $isPublicFaq;

    #[Length(max: 10000)]
    public string $publicAnswer;

    #[Number(min: 1, skipOnEmpty: true)]
    public ?int $messageId;

    public function __construct(
        #[Data('is_public_faq')] mixed $isPublicFaq = false,
        #[Data('public_answer')] string $publicAnswer = '',
        #[Data('message_id')] mixed $messageId = null,
    ) {
        $this->isPublicFaq = is_bool($isPublicFaq)
            ? $isPublicFaq
            : in_array(strtolower(trim((string) $isPublicFaq)), ['1', 'true', 'yes', 'on'], true);
        $this->publicAnswer = trim($publicAnswer);
        $this->messageId = (is_numeric($messageId) && (int) $messageId > 0) ? (int) $messageId : null;
    }
}
