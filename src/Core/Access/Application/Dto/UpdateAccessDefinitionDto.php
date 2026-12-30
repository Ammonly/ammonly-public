<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `PUT`/`PATCH /api/v1/access-definitions/{id}`.
 *
 * Validates explicitly supplied fields while preserving omitted attributes during partial updates.
 *
 * @package App\Core\Access\Application\Dto
 */
final readonly class UpdateAccessDefinitionDto
{
    public function __construct(
        #[Trim]
        #[Length(min: 1, max: 128, skipOnEmpty: new WhenNull())]
        public ?string $name = null,
        #[Trim]
        #[Length(max: 64, skipOnEmpty: new WhenNull())]
        public ?string $code = null,
        #[Trim]
        #[Length(max: 255, skipOnEmpty: new WhenNull())]
        public ?string $description = null,
        #[Trim]
        #[In(
            CreateAccessDefinitionDto::ALLOWED_STATUSES,
            skipOnEmpty: new WhenNull(),
            message: 'Invalid status value.'
        )]
        public ?string $status = null,
        #[Trim]
        #[Callback([UpdateModuleAccessLevelDto::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $tier = null,
        #[Trim]
        #[Callback([UpdateModuleAccessLevelDto::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $level = null,
        #[Trim]
        #[Callback([UpdateModuleAccessLevelDto::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $scope = null,
    ) {
    }

    public function resolveRequestedTier(): ?string
    {
        foreach ([$this->tier, $this->level, $this->scope] as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $payload = [];
        if ($this->name !== null) {
            $payload['name'] = $this->name;
        }
        if ($this->code !== null) {
            $payload['code'] = $this->code;
        }
        if ($this->description !== null) {
            $payload['description'] = $this->description;
        }
        if ($this->status !== null) {
            $payload['status'] = $this->status;
        }

        return $payload;
    }
}
