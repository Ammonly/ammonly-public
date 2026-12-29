<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Validated DTO for toggling a Checklist item (`completed = true|false`) with an optional note.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\DTO
 */
final readonly class ToggleChecklistItemRequestDto
{
    public function __construct(
        public bool $completed = true,
        #[Length(max: 500, skipOnEmpty: true)]
        public ?string $note = null,
    ) {
    }
}
