<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for posting customer replies on `/cms/account/tickets/{id}/reply`
 * and `POST /api/v1/cms/account/tickets/{id}/comments`.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\DTO
 */
final readonly class CmsCustomerTicketReplyDto
{
    public function __construct(
        #[Trim]
        #[Required(message: 'Reply message is required.')]
        #[Length(min: 2, max: 6000, lessThanMinMessage: 'Reply message must be at least 2 characters long.')]
        public string $message = '',
    ) {
    }
}
