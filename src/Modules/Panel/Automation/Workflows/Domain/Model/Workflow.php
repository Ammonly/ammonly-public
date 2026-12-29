<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Workflow Domain Aggregate Root.
 *
 * Represents a business process graph (DAG) with triggers, conditions, and actions.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Model
 */
final readonly class Workflow
{
    /**
     * Workflow constructor.
     *
     * @param int|null    $id                 Primary key identifier.
     * @param string      $name               Workflow title.
     * @param string      $targetModule       Target module machine name.
     * @param string      $triggerType        Primary trigger stage or event.
     * @param string      $executionFrequency Frequency rule ('always', 'once', 'on_change').
     * @param bool        $isActive           Whether workflow is currently enabled.
     * @param string|null $description        Optional workflow explanation.
     * @param string|null $graphData          Raw Drawflow graph JSON.
     * @param string|null $compiledFlow       Optimized execution DAG JSON.
     * @param int         $totalRuns          Total execution counter.
     * @param string|null $lastRunAt          Last execution timestamp.
     * @param int         $owner              Owner user ID.
     * @param int         $createdBy          Creator user ID.
     * @param string      $executionMode      Execution mode ('disabled', 'manual', 'automatic').
     */
    public function __construct(
        public ?int    $id,
        public string  $name,
        public string  $targetModule,
        public string  $triggerType = 'after_create',
        public string  $executionFrequency = 'always',
        public bool    $isActive = true,
        public ?string $description = null,
        public ?string $graphData = null,
        public ?string $compiledFlow = null,
        public int     $totalRuns = 0,
        public ?string $lastRunAt = null,
        public int     $owner = 1,
        public int     $createdBy = 1,
        public string  $executionMode = 'automatic',
        public int     $specialAccess = 1
    ) {
    }

    /**
     * Creates an instance from a database associative array.
     *
     * @param array<string, mixed> $row Database record.
     * @return self Hydrated Workflow entity.
     */
    public static function fromRow(array $row): self
    {
        $specialAccess = isset($row['special_access']) ? (int) $row['special_access'] : 1;
        $resolvedMode = WorkflowExecutionMode::fromRowValues(
            $row['execution_mode'] ?? null,
            $row['status'] ?? 'active',
            $row['is_active'] ?? null,
            $specialAccess
        );

        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            name: (string) ($row['name'] ?? ''),
            targetModule: (string) ($row['target_module'] ?? ''),
            triggerType: (string) ($row['trigger_type'] ?? 'after_create'),
            executionFrequency: (string) ($row['execution_frequency'] ?? 'always'),
            isActive: $resolvedMode->isRunnable(),
            description: isset($row['description']) ? (string) $row['description'] : null,
            graphData: isset($row['graph_data']) ? (string) $row['graph_data'] : null,
            compiledFlow: isset($row['compiled_flow']) ? (string) $row['compiled_flow'] : null,
            totalRuns: isset($row['total_runs']) ? (int) $row['total_runs'] : 0,
            lastRunAt: isset($row['last_run_at']) ? (string) $row['last_run_at'] : null,
            owner: isset($row['owner']) ? (int) $row['owner'] : 1,
            createdBy: isset($row['created_by']) ? (int) $row['created_by'] : 1,
            executionMode: $resolvedMode->value,
            specialAccess: $specialAccess
        );
    }
}
