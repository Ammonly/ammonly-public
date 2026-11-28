<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Workflow Validation Domain Exception.
 *
 * Thrown when a synchronous before-save workflow rule halts execution
 * or aborts saving with a custom user-defined validation message.
 *
 * @package App\Core\Engine\Domain\Exception
 */
final class WorkflowValidationException extends \RuntimeException
{
    /**
     * WorkflowValidationException constructor.
     *
     * @param string $workflowName Name of the triggering workflow.
     * @param string $userMessage  User-defined error message explaining the failure.
     */
    public function __construct(
        public readonly string $workflowName,
        public readonly string $userMessage
    ) {
        parent::__construct(sprintf('[Workflow: %s] %s', $workflowName, $userMessage));
    }
}
