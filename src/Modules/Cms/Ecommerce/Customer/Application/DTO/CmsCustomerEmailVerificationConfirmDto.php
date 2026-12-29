<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for confirming storefront e-mail ownership with the e-mailed token.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\DTO
 */
final class CmsCustomerEmailVerificationConfirmDto
{
    #[Required(message: 'Confirmation token is required.')]
    #[Regex(pattern: '/^[a-f0-9]{64}$/', message: 'Invalid confirmation token.')]
    public string $token = '';

    public function __construct(string $token = '')
    {
        $this->token = trim($token);
    }
}
