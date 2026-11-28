<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/{id}/relations/{target}/link`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class LinkRelationMmRequestDto
{
    public function __construct(
        #[Data('target_id')]
        #[Required]
        #[Integer(min: 1)]
        public int $targetId = 0,
    ) {
    }
}
