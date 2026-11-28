<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /api/v1/engine/avatars/generate`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class GenerateAvatarRequestDto
{
    public const string DEFAULT_STYLE = 'animals';

    public function __construct(
        #[Trim]
        #[Length(min: 1, max: 64)]
        #[Regex('/^[a-zA-Z0-9_-]+$/D')]
        public string $style = self::DEFAULT_STYLE,
        #[Trim]
        #[Length(max: 128, skipOnEmpty: true)]
        public ?string $seed = null,
        #[Data('module_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $moduleId = null,
        #[Data('record_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $recordId = null,
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_.-]+$/D', skipOnEmpty: true)]
        public ?string $module = null,
    ) {
    }

    public function resolveSeed(): ?string
    {
        return ($this->seed !== null && $this->seed !== '') ? $this->seed : null;
    }
}
