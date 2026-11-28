<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Count;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/{id}/merge`.
 *
 * @package App\Core\Engine\Application\Dto
 */
final readonly class MergeDuplicateRecordsRequestDto
{
    /**
     * @param array<int|string, mixed>|string $mergedIds
     * @param array<string, mixed>            $fieldOverrides
     */
    public function __construct(
        #[Count(min: 1, max: 500)]
        #[Data('merged_ids')]
        public array|string $mergedIds = [],
        #[Count(max: 200)]
        #[Data('field_overrides')]
        public array $fieldOverrides = [],
    ) {
    }
}
