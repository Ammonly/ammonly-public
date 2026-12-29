<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated immutable DTO for storefront post-authentication `return_url` parameter hydration.
 */
final readonly class CmsReturnUrlDto
{
    public function __construct(
        #[Trim]
        #[Length(max: 2048, skipOnEmpty: true, greaterThanMaxMessage: 'Return URL is too long.')]
        public string $returnUrl = '',
    ) {
    }
}
