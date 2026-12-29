<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Thrown when an active workflow execution is cooperatively aborted by operator request.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Exception
 */
final class WorkflowAbortedException extends RuntimeException
{
    public static function byOperator(int $workflowId, int $runId): self
    {
        return new self(sprintf('Workflow #%d execution (run #%d) was aborted by operator.', $workflowId, $runId));
    }
}
