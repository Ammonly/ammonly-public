<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for confirming a single-use Back-in-Stock Double Opt-In token (`POST /shop/stock-alert/confirm`).
 */
final readonly class CmsStockAlertConfirmDto
{
    public function __construct(
        #[Trim]
        #[Required(message: 'Confirmation token is required.')]
        #[Regex(pattern: '/^[a-fA-F0-9]{64}$/', message: 'Invalid confirmation token format.')]
        public string $token = ''
    ) {
    }
}
