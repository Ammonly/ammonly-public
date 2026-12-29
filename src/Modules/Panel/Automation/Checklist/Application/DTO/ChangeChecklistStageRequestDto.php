<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for advancing or switching a record's stage from the Checklist widget.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\DTO
 */
final readonly class ChangeChecklistStageRequestDto
{
    public function __construct(
        #[Required(message: 'Stage field is required.')]
        #[Regex(pattern: '/^[a-z0-9_]{1,64}$/', message: 'Stage field contains invalid characters.')]
        public string $stageField = '',
        #[Required(message: 'Stage value is required.')]
        #[Length(max: 64)]
        public string $stageValue = '',
        public bool $confirmWarnings = false,
    ) {
    }
}
