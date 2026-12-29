<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Validated DTO for cooperatively aborting or force-stopping a hung workflow execution.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\DTO
 */
final readonly class AbortWorkflowRequestDto
{
    public function __construct(
        public bool $force = false,
    ) {
    }
}
