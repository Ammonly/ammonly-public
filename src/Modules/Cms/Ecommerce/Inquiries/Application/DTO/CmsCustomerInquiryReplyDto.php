<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Inquiries\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for customer replies inside `/cms/account/inquiries/{id}`.
 *
 * @package App\Modules\Cms\Ecommerce\Inquiries\Application\DTO
 */
final class CmsCustomerInquiryReplyDto
{
    #[Required(message: 'Reply message is required.')]
    #[Length(min: 2, max: 4000, lessThanMinMessage: 'Reply message must be at least 2 characters long.')]
    public string $message;

    public function __construct(string $message = '')
    {
        $this->message = trim($message);
    }
}
