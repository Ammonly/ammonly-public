<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/kanban/{id}/status`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class KanbanStatusUpdateRequestDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Length(min: 1, max: 120)]
        public string $status = '',
        #[Data('transition_reason')]
        #[Trim]
        #[Length(max: 500, skipOnEmpty: true)]
        public ?string $transitionReason = null,
    ) {
    }
}
