<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for `DELETE /api/v1/engine/picklists/{id}/values/{valId}`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class DeletePicklistValueRequestDto
{
    public function __construct(
        #[Data('reassign_to_value_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $reassignToValueId = null,
    ) {
    }
}
