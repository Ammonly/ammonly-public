<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for customer authentication in the storefront.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\DTO
 */
final class CmsCustomerLoginDto
{
    #[Required(message: 'Email address is required.')]
    #[Email(message: 'Invalid email address format.')]
    public string $email;

    #[Required(message: 'Password is required.')]
    public string $password;

    public function __construct(string $email = '', string $password = '')
    {
        $this->email = strtolower(trim($email));
        $this->password = $password;
    }
}
