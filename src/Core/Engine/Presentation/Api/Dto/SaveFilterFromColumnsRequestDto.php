<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/filters/save-from-columns`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class SaveFilterFromColumnsRequestDto
{
    /**
     * @param array<string, mixed>|null $columnFilters
     */
    public function __construct(
        #[Trim]
        #[Required]
        #[Length(min: 1, max: 120)]
        public string $label = '',
        #[Data('column_filters')]
        public ?array $columnFilters = null,
        #[Data('source_filter_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $sourceFilterId = null,
        #[Data('is_shared')]
        public bool $isShared = false,
        #[Data('sort_by')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $sortBy = null,
        #[Data('sort_order')]
        #[Trim]
        #[In(['ASC', 'DESC', 'asc', 'desc'], skipOnEmpty: true)]
        public ?string $sortOrder = null,
    ) {
    }
}
