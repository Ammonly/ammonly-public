<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for posting an operator reply or internal note on a CRM Inquiry.
 */
final class InquiriesReplyRequestDto
{
    #[Required(message: 'Reply message is required.')]
    #[Length(min: 2, max: 10000, lessThanMinMessage: 'Reply message must be at least 2 characters long.')]
    public string $message;

    public bool $isInternal;
    public bool $isPublicFaq;

    public function __construct(
        string $message = '',
        #[Data('is_internal')] mixed $isInternal = false,
        #[Data('is_public_faq')] mixed $isPublicFaq = false,
    ) {
        $this->message = trim($message);
        $this->isInternal = self::toBool($isInternal);
        $this->isPublicFaq = self::toBool($isPublicFaq);
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
