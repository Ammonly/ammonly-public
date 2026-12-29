<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for updating workflow execution mode (`disabled`, `manual`, `automatic`).
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\DTO
 */
final readonly class UpdateWorkflowModeRequestDto
{
    public function __construct(
        #[Required(message: 'Execution mode is required.')]
        #[In(
            values: ['disabled', 'manual', 'automatic'],
            message: 'Execution mode must be disabled, manual, or automatic.'
        )]
        public string $executionMode = '',
    ) {
    }
}
