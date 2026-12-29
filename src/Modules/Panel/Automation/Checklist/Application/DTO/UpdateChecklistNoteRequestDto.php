<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Validated DTO for saving or clearing an execution note on a Checklist relation row.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\DTO
 */
final readonly class UpdateChecklistNoteRequestDto
{
    public function __construct(
        #[Length(max: 500, skipOnEmpty: true)]
        public ?string $note = null,
    ) {
    }
}
