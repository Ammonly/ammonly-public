<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;

/**
 * Validated DTO for triggering an immediate or dry-run workflow execution.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\DTO
 */
final readonly class RunWorkflowRequestDto
{
    public function __construct(
        #[Integer(min: 0, lessThanMinMessage: 'Record ID must be zero or a positive integer.', skipOnEmpty: true)]
        public ?int $recordId = null,
        public bool $dryRun = false,
    ) {
    }
}
