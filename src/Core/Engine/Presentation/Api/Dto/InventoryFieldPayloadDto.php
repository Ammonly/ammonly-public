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
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for creating and updating inventory line-item fields.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class InventoryFieldPayloadDto
{
    public function __construct(
        #[Data('field_key')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', skipOnEmpty: true)]
        public ?string $fieldKey = null,
        #[Trim]
        #[Length(max: 120, skipOnEmpty: true)]
        public ?string $label = null,
        #[Data('uitype_id')]
        #[Integer(min: 1, max: 9999, skipOnEmpty: true)]
        public ?int $uitypeId = null,
        #[Data('is_mandatory')]
        #[In([0, 1], skipOnEmpty: true)]
        public ?int $isMandatory = null,
        #[Data('sort_order')]
        #[Integer(min: 0, max: 10000, skipOnEmpty: true)]
        public ?int $sortOrder = null,
        #[Data('default_value')]
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $defaultValue = null,
        #[Data('special_access')]
        #[In([0, 1, 2, 3], skipOnEmpty: true)]
        public ?int $specialAccess = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayloadArray(): array
    {
        $map = [
            'field_key'      => $this->fieldKey,
            'label'          => $this->label,
            'uitype_id'      => $this->uitypeId,
            'is_mandatory'   => $this->isMandatory,
            'sort_order'     => $this->sortOrder,
            'default_value'  => $this->defaultValue,
            'special_access' => $this->specialAccess,
        ];

        return array_filter($map, static fn(mixed $v): bool => $v !== null);
    }
}
