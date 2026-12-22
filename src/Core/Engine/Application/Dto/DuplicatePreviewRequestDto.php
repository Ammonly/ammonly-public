<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for live single-field duplicate preview during record creation and editing
 * (`POST /api/v1/engine/{module}/duplicates-preview`).
 *
 * @package App\Core\Engine\Application\Dto
 */
final readonly class DuplicatePreviewRequestDto
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        #[Data('field_key')]
        #[Trim]
        #[Required(message: 'Field key is required.')]
        #[Length(min: 1, max: 64)]
        #[Regex(pattern: '/^[a-zA-Z_]\w{0,63}$/', message: 'Invalid field key identifier.')]
        public string $fieldKey = '',
        #[Trim]
        #[Length(max: 512, skipOnEmpty: true)]
        public string $value = '',
        #[Data('exclude_record_id')]
        #[Integer(min: 0, skipOnEmpty: true)]
        public ?int $excludeRecordId = null,
        public array $context = [],
    ) {
    }
}
