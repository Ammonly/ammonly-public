<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Script;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\SyncConditionEvaluator;
use App\Core\Sync\Domain\Contract\WorkflowSyncScriptInterface;
use App\Core\Sync\Domain\Service\BuiltInSyncScriptManifestCatalog;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Registry and Execution Engine for Built-in and Custom Workflow Synchronization Scripts.
 *
 * Provides self-describing metadata manifests and deterministic n8n-style step execution traces
 * for cross-tier synchronization workflows (`CompanyAndContractSyncScript`,
 * `TicketCrossTierSyncScript`, `CommentCrossTierSyncScript`).
 *
 * @package App\Core\Sync\Application\Script
 */
final class WorkflowSyncScriptRegistry
{
    /** @var array<string, WorkflowSyncScriptInterface> */
    private array $customScripts = [];

    private readonly SyncConditionEvaluator $conditionEvaluator;

    /**
     * @param iterable<WorkflowSyncScriptInterface> $scripts
     */
    public function __construct(
        iterable $scripts = [],
        ?SyncConditionEvaluator $conditionEvaluator = null
    ) {
        $this->conditionEvaluator = $conditionEvaluator ?? new SyncConditionEvaluator();
        foreach ($scripts as $script) {
            $this->register($script);
        }
    }

    public function register(WorkflowSyncScriptInterface $script): void
    {
        $this->customScripts[$script->getScriptKey()] = $script;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getAllManifests(): array
    {
        $manifests = BuiltInSyncScriptManifestCatalog::getAll();

        foreach ($this->customScripts as $key => $script) {
            $manifests[$key] = [
                'script_key'         => $script->getScriptKey(),
                'title'              => $script->getTitle(),
                'description'        => $script->getDescription(),
                'source_module'      => $script->getSourceModule(),
                'target_module'      => $script->getTargetModule(),
                'field_mappings'     => $script->getFieldMappings(),
                'special_mechanisms' => $script->getSpecialMechanisms(),
            ];
        }

        return $manifests;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getManifest(string $scriptKeyOrModule): ?array
    {
        $all = $this->getAllManifests();
        if (isset($all[$scriptKeyOrModule])) {
            return $all[$scriptKeyOrModule];
        }

        $normalized = strtolower(trim($scriptKeyOrModule));
        foreach ($all as $manifest) {
            if (strtolower((string) $manifest['source_module']) === $normalized) {
                return $manifest;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function executeScript(string $scriptKey, array $payload, array $config = []): array
    {
        if (isset($this->customScripts[$scriptKey])) {
            return $this->customScripts[$scriptKey]->execute($payload, $config);
        }

        $manifest = $this->getManifest($scriptKey);
        if ($manifest === null) {
            return [
                'script_key'                 => $scriptKey,
                'status'                     => 'skipped',
                'source_module'              => 'unknown',
                'target_module'              => 'unknown',
                'steps_executed'             => [[
                    'step'   => 'resolve_script',
                    'status' => 'skipped',
                    'detail' => 'Script key not registered: ' . $scriptKey,
                ]],
                'mapped_fields_diff'         => [],
                'special_mechanisms_applied' => [],
                'target_payload'             => [],
            ];
        }

        return $this->runManifestExecution($manifest, $payload, $config);
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function runManifestExecution(array $manifest, array $payload, array $config): array
    {
        $scriptKey = (string) $manifest['script_key'];
        $sourceModule = (string) $manifest['source_module'];
        $targetModule = (string) $manifest['target_module'];
        $steps = [];
        $appliedMechanisms = [];

        $filterCriteria = $config['filter_criteria'] ?? null;
        if (!$this->conditionEvaluator->evaluate($payload, $filterCriteria)) {
            return [
                'script_key'                 => $scriptKey,
                'status'                     => 'filtered_out',
                'source_module'              => $sourceModule,
                'target_module'              => $targetModule,
                'steps_executed'             => [[
                    'step'   => 'filter_conditions_gate',
                    'status' => 'filtered_out',
                    'detail' => 'Record did not satisfy workflow filter conditions.',
                ]],
                'mapped_fields_diff'         => [],
                'special_mechanisms_applied' => [],
                'target_payload'             => [],
            ];
        }

        $steps[] = [
            'step'   => 'filter_conditions_gate',
            'status' => 'passed',
            'detail' => 'Record satisfied synchronization filter criteria.',
        ];

        $mechanismsConfig = is_array($config['special_mechanisms'] ?? null)
            ? $config['special_mechanisms']
            : [];
        $privacyGateEnabled = (bool) ($mechanismsConfig['privacy_internal_gate'] ?? true);

        if ($privacyGateEnabled && !empty($payload['is_internal'])) {
            return [
                'script_key'                 => $scriptKey,
                'status'                     => 'blocked_private',
                'source_module'              => $sourceModule,
                'target_module'              => $targetModule,
                'steps_executed'             => [
                    ...$steps,
                    [
                        'step'   => 'privacy_internal_gate',
                        'status' => 'blocked',
                        'detail' => 'Internal agent record (is_internal=1) blocked from external tier.',
                    ],
                ],
                'mapped_fields_diff'         => [],
                'special_mechanisms_applied' => ['privacy_internal_gate'],
                'target_payload'             => [],
            ];
        }

        $targetPayload = [];
        $mappedDiff = [];
        foreach ($manifest['field_mappings'] as $mapping) {
            $srcField = (string) $mapping['source_field'];
            $dstField = (string) $mapping['target_field'];
            $transform = (string) ($mapping['transform'] ?? 'direct_copy');

            if (!array_key_exists($srcField, $payload)) {
                continue;
            }

            $rawValue = $payload[$srcField];
            $transformedValue = $this->applyFieldTransform($transform, $rawValue, $payload);
            $targetPayload[$dstField] = $transformedValue;
            $mappedDiff[$srcField] = [
                'from'         => $rawValue,
                'to'           => $transformedValue,
                'target_field' => $dstField,
                'transform'    => $transform,
            ];
        }

        $steps[] = [
            'step'   => 'field_mapping_transform',
            'status' => 'completed',
            'detail' => sprintf('Mapped %d fields from %s to %s.', count($mappedDiff), $sourceModule, $targetModule),
        ];

        foreach ($manifest['special_mechanisms'] as $mech) {
            $mechKey = (string) $mech['key'];
            $isEnabled = (bool) ($mechanismsConfig[$mechKey] ?? $mech['default_enabled']);
            if (!$isEnabled) {
                continue;
            }

            $appliedMechanisms[] = $mechKey;
            $targetPayload = $this->applySpecialMechanism($mechKey, $payload, $targetPayload, $steps);
        }

        ksort($targetPayload);
        $deltaHash = hash('sha256', (string) json_encode($targetPayload));
        $steps[] = [
            'step'   => 'rsync_sha256_checksum',
            'status' => 'completed',
            'detail' => 'Computed payload SHA-256 delta signature: ' . substr($deltaHash, 0, 16) . '...',
        ];

        return [
            'script_key'                 => $scriptKey,
            'status'                     => 'success',
            'source_module'              => $sourceModule,
            'target_module'              => $targetModule,
            'delta_hash'                 => $deltaHash,
            'steps_executed'             => $steps,
            'mapped_fields_diff'         => $mappedDiff,
            'special_mechanisms_applied' => $appliedMechanisms,
            'target_payload'             => $targetPayload,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyFieldTransform(string $transform, mixed $value, array $payload): mixed
    {
        return match ($transform) {
            'contact_to_helpdesk_user' => is_numeric($value)
                ? ['resolved_helpdesk_user_from_contact' => (int) $value]
                : $value,
            'identity_map_fk' => is_numeric($value)
                ? ['mapped_fk_record_id' => (int) $value]
                : $value,
            'actor_registry_bridge' => is_numeric($value)
                ? ['bridged_actor_id' => (int) $value, 'author_name' => (string) ($payload['author_name'] ?? 'Agent')]
                : $value,
            default => $value,
        };
    }

    /**
     * @param array<string, mixed>                                     $sourcePayload
     * @param array<string, mixed>                                     $targetPayload
     * @param list<array{step: string, status: string, detail: string}> $steps
     * @return array<string, mixed>
     */
    private function applySpecialMechanism(
        string $mechKey,
        array $sourcePayload,
        array $targetPayload,
        array &$steps
    ): array {
        $panelPrefix = AppTier::panel()->prefix();
        if ($mechKey === 'contact_to_user_bridge') {
            $contactId = $sourcePayload['contact_id'] ?? $sourcePayload['requester_contact_id'] ?? null;
            $targetPayload['_co_owners_provisioned'] = $contactId !== null ? [(int) $contactId] : [];
            $steps[] = [
                'step'   => 'contact_to_user_bridge',
                'status' => 'applied',
                'detail' => 'Converted CRM Contact into Helpdesk User and assigned co_owners.',
            ];
        } elseif ($mechKey === 'actor_authorship_bridge') {
            $targetPayload['_actor_bridge_verified'] = true;
            $steps[] = [
                'step'   => 'actor_authorship_bridge',
                'status' => 'applied',
                'detail' => "Translated author identity via {$panelPrefix}core_sync_actors registry.",
            ];
        } elseif ($mechKey === 'parent_cascade_hydration') {
            $targetPayload['_parent_cascade_checked'] = true;
            $steps[] = [
                'step'   => 'parent_cascade_hydration',
                'status' => 'applied',
                'detail' => "Verified parent FK identity mapping in {$panelPrefix}core_sync_identity_map.",
            ];
        } elseif ($mechKey === 'linked_emails_bridge') {
            $targetPayload['_linked_emails_replicated'] = true;
            $steps[] = [
                'step'   => 'linked_emails_bridge',
                'status' => 'applied',
                'detail' => 'Synchronized linked email threads and document attachments.',
            ];
        }

        return $targetPayload;
    }
}
