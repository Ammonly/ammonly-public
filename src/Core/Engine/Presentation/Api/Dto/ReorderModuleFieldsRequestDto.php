<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;

/**
 * Validated request DTO for `PUT /api/v1/engine/{moduleId}/fields/reorder`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class ReorderModuleFieldsRequestDto
{
    /**
     * @param list<mixed>|null $items
     * @param list<mixed>|null $sections
     * @param list<mixed>|null $order
     * @param list<mixed>|null $fieldIds
     */
    public function __construct(
        public ?array $items = null,
        public ?array $sections = null,
        public ?array $order = null,
        #[Data('field_ids')]
        public ?array $fieldIds = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toReorderPayload(): array
    {
        $map = [
            'items'     => $this->items,
            'sections'  => $this->sections,
            'order'     => $this->order,
            'field_ids' => $this->fieldIds,
        ];

        return array_filter($map, static fn(mixed $v): bool => $v !== null);
    }
}
