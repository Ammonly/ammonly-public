<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for self-describing Cross-Tier Synchronization Scripts invoked by Workflow DAG nodes.
 *
 * Each script encapsulates both its runtime transformation logic and its declarative metadata
 * manifest (source/target modules, field mappings, and special conversion mechanisms) so the
 * Workflow Summary tab and n8n-style execution inspector can render complete transparency.
 *
 * @package App\Core\Sync\Domain\Contract
 */
interface WorkflowSyncScriptInterface
{
    /**
     * Unique script identifier referenced in workflow JSON/XML (e.g. 'TicketCrossTierSyncScript').
     */
    public function getScriptKey(): string;

    /**
     * Human-readable script title.
     */
    public function getTitle(): string;

    /**
     * Detailed description of what the script synchronizes and transforms.
     */
    public function getDescription(): string;

    /**
     * Source module machine name (e.g. 'tickets', 'companies', 'comments').
     */
    public function getSourceModule(): string;

    /**
     * Target module machine name (e.g. 'tickets', 'companies', 'comments').
     */
    public function getTargetModule(): string;

    /**
     * Declarative list of field mappings performed by this script.
     *
     * @return list<array{
     *     source_field: string,
     *     target_field: string,
     *     direction: string,
     *     transform: string,
     *     description: string
     * }>
     */
    public function getFieldMappings(): array;

    /**
     * Declarative list of special cross-tier mechanisms supported by this script.
     *
     * @return list<array{
     *     key: string,
     *     title: string,
     *     description: string,
     *     default_enabled: bool
     * }>
     */
    public function getSpecialMechanisms(): array;

    /**
     * Executes the synchronization script against the input record payload and returns
     * an n8n-style step-by-step execution trace and transformed target payload.
     *
     * @param array<string, mixed> $payload Input record data.
     * @param array<string, mixed> $config  Node/workflow configuration overrides.
     * @return array{
     *     script_key: string,
     *     status: string,
     *     source_module: string,
     *     target_module: string,
     *     steps_executed: list<array{step: string, status: string, detail: string}>,
     *     mapped_fields_diff: array<string, array{from: mixed, to: mixed, target_field: string}>,
     *     special_mechanisms_applied: list<string>,
     *     target_payload: array<string, mixed>
     * }
     */
    public function execute(array $payload, array $config = []): array;
}
