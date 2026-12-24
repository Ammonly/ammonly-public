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
 * Validated request DTO for `POST /api/v1/engine/avatar/upload`.
 *
 * Accepts target module and record identifiers from multipart form body or query parameters.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class UploadAvatarRequestDto
{
    public function __construct(
        #[Data('module_id')]
        #[Integer(min: 1, max: 2_147_483_647, skipOnEmpty: true)]
        public int|string|null $moduleId = null,
        #[Data('record_id')]
        #[Integer(min: 1, max: 2_147_483_647, skipOnEmpty: true)]
        public int|string|null $recordId = null,
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_.-]+$/D', skipOnEmpty: true)]
        public ?string $module = null,
    ) {
    }

    public function resolvedModuleId(): ?int
    {
        return (is_numeric($this->moduleId) && (int) $this->moduleId > 0) ? (int) $this->moduleId : null;
    }

    public function resolvedRecordId(): ?int
    {
        return (is_numeric($this->recordId) && (int) $this->recordId > 0) ? (int) $this->recordId : null;
    }

    public function resolvedModule(): ?string
    {
        return ($this->module !== null && $this->module !== '') ? $this->module : null;
    }
}
