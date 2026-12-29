<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Script\WorkflowSyncScriptRegistry;
use App\Core\Sync\Application\Service\SyncConditionEvaluator;
use App\Core\Sync\Domain\Service\DeclarativeTierMappingSerializer;
use App\Core\Sync\Domain\Service\SyncSpecialMechanismsCatalog;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowDagParser;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Service\WorkflowBlueprintCatalog;

/**
 * Builds a comprehensive, human-readable Workflow Summary (`Workflow Summary`).
 *
 * Inspects a `Workflow` aggregate along with `WorkflowSyncScriptRegistry` and `WorkflowDagParser` to extract:
 * - Source and target tiers + direction & conflict resolution
 * - Executed PHP synchronization scripts (`X, Y, Z`) with descriptions
 * - Unified field mappings table across all active modules/scripts
 * - Enabled special conversion mechanisms (`Contact -> User/co_owners`, authorship bridge, etc.)
 * - Filter conditions and Watermark historical scope (`new_only`, `from_date`, `from_record_id`, `all_historical`)
 * - Trigger and schedule summary
 * - n8n Static DAG Health Check (`health_check`), Pinned Node Data (`pin_data`), Error Policy (`settings`),
 *   and 1-Click Blueprints Gallery (`blueprints`)
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service
 */
final readonly class WorkflowSummaryBuilder
{
    private WorkflowPackageSerializer $serializer;
    private WorkflowSyncScriptRegistry $scriptRegistry;
    private SyncConditionEvaluator $conditionEvaluator;
    private WorkflowDagParser $dagParser;

    public function __construct(
        ?WorkflowPackageSerializer $serializer = null,
        ?WorkflowSyncScriptRegistry $scriptRegistry = null,
        ?SyncConditionEvaluator $conditionEvaluator = null,
        ?WorkflowDagParser $dagParser = null
    ) {
        $this->serializer = $serializer ?? new WorkflowPackageSerializer();
        $this->scriptRegistry = $scriptRegistry ?? new WorkflowSyncScriptRegistry();
        $this->conditionEvaluator = $conditionEvaluator ?? new SyncConditionEvaluator();
        $this->dagParser = $dagParser ?? new WorkflowDagParser();
    }

    /**
     * Builds the structured summary array for the Workflow Summary detail tab and API.
     *
     * @return array<string, mixed>
     */
    public function buildSummary(Workflow $workflow): array
    {
        $spec = $this->serializer->exportToArray($workflow);
        $syncSpec = is_array($spec['sync_specification'] ?? null) ? $spec['sync_specification'] : [];
        $nodes = is_array($spec['nodes'] ?? null) ? $spec['nodes'] : [];

        $scriptKeys = is_array($syncSpec['scripts'] ?? null) ? $syncSpec['scripts'] : [];
        $isSyncWorkflow = (bool) ($syncSpec['is_sync_workflow'] ?? ($scriptKeys !== []));

        $srcTierSlug = strtolower((string) ($syncSpec['source_tier'] ?? 'workspace'));
        $dstTierSlug = strtolower((string) ($syncSpec['target_tier'] ?? 'cms'));
        $initialRules = is_array($syncSpec['declarative_rules'] ?? null)
            ? array_values(array_filter(array_map('strval', $syncSpec['declarative_rules'])))
            : [];
        [$scriptsPipeline, $fieldMappings, $declarativeRules] = $this->collectScriptsAndMappings(
            $scriptKeys,
            $initialRules,
            $srcTierSlug,
            $dstTierSlug
        );
        $mappingSerializer = new DeclarativeTierMappingSerializer();
        $configuredMechanisms = is_array($syncSpec['special_mechanisms'] ?? null)
            ? $syncSpec['special_mechanisms']
            : [];
        $specialMechanisms = $this->buildSpecialMechanismsSummary($configuredMechanisms, $isSyncWorkflow);

        $normalizedConditions = $this->conditionEvaluator->normalizeCriteria(
            $syncSpec['filter_conditions'] ?? null
        );
        if ($normalizedConditions['rules'] === []) {
            $normalizedConditions = $this->extractConditionsFromNodes($nodes);
        }

        $watermarkMode = (string) ($syncSpec['watermark_mode'] ?? 'new_only');
        $watermarkValue = (string) ($syncSpec['watermark_value'] ?? '');
        $direction = (string) ($syncSpec['direction'] ?? 'bidirectional');

        return [
            'workflow_id'        => $workflow->id,
            'name'               => $workflow->name,
            'description'        => (string) ($workflow->description ?? ''),
            'is_active'          => $workflow->isActive,
            'execution_mode'     => $workflow->executionMode,
            'is_sync_workflow'   => $isSyncWorkflow,
            'target_module'      => $workflow->targetModule,
            'topology'           => [
                'source_tier'         => strtoupper((string) ($syncSpec['source_tier'] ?? 'workspace')),
                'target_tier'         => strtoupper((string) ($syncSpec['target_tier'] ?? 'cms')),
                'direction'           => $direction,
                'direction_label'     => $this->resolveDirectionLabel($direction, $srcTierSlug, $dstTierSlug),
                'conflict_resolution' => (string) ($syncSpec['conflict_resolution'] ?? 'crm_wins'),
            ],
            'scripts_pipeline'         => $scriptsPipeline,
            'declarative_rules'        => $declarativeRules,
            'declarative_mapping_json' => $mappingSerializer->toJson(
                $declarativeRules,
                $srcTierSlug,
                $dstTierSlug,
                $workflow->targetModule
            ),
            'declarative_mapping_xml'  => $mappingSerializer->toXml(
                $declarativeRules,
                $srcTierSlug,
                $dstTierSlug,
                $workflow->targetModule
            ),
            'field_mappings'           => $fieldMappings,
            'special_mechanisms' => $specialMechanisms,
            'filter_conditions'  => $normalizedConditions,
            'watermark_scope'    => [
                'mode'  => $watermarkMode,
                'value' => $watermarkValue,
                'label' => $this->resolveWatermarkLabel($watermarkMode, $watermarkValue),
            ],
            'schedule'           => [
                'trigger_type'          => $workflow->triggerType,
                'trigger_label'         => $this->resolveTriggerLabel($workflow->triggerType),
                'execution_frequency'   => $workflow->executionFrequency,
                'sync_interval_minutes' => (int) ($syncSpec['sync_interval_minutes'] ?? 5),
                'total_runs'            => $workflow->totalRuns,
                'last_run_at'           => $workflow->lastRunAt,
            ],
            'nodes_summary'         => $this->buildNodesSummary($nodes),
            'health_check'          => $this->dagParser->validateGraph($workflow),
            'pin_data'              => $this->dagParser->extractPinData($workflow),
            'settings'              => $this->dagParser->extractSettings($workflow),
            'blueprints'            => array_values(WorkflowBlueprintCatalog::getAll()),
            'all_available_scripts' => array_values($this->scriptRegistry->getAllManifests()),
        ];
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @return array{logic: string, rules: list<array{field: string, operator: string, value: mixed}>}
     */
    private function extractConditionsFromNodes(array $nodes): array
    {
        $rules = [];
        foreach ($nodes as $node) {
            $type = (string) ($node['type'] ?? '');
            $params = is_array($node['parameters'] ?? null) ? $node['parameters'] : [];
            if (str_contains($type, 'condition') && !empty($params['field_key'])) {
                $rules[] = [
                    'field'    => (string) $params['field_key'],
                    'operator' => (string) ($params['operator'] ?? 'equals'),
                    'value'    => $params['expected_value'] ?? ($params['value'] ?? ''),
                ];
            }
        }

        return ['logic' => 'AND', 'rules' => $rules];
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    private function buildNodesSummary(array $nodes): array
    {
        $summary = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = (string) ($node['type'] ?? 'node');
            $category = $this->resolveNodeCategory($type);

            $summary[] = [
                'id'         => (string) ($node['id'] ?? ''),
                'type'       => $type,
                'category'   => $category,
                'label'      => (string) ($node['label'] ?? $type),
                'parameters' => is_array($node['parameters'] ?? null) ? $node['parameters'] : [],
            ];
        }

        return $summary;
    }

    /**
     * @param array<int, mixed> $scriptKeys
     * @param list<string>      $declarativeRules
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<string>}
     */
    private function collectScriptsAndMappings(
        array $scriptKeys,
        array $declarativeRules,
        string $srcTierSlug,
        string $dstTierSlug
    ): array {
        $scriptsPipeline = [];
        $fieldMappings = [];
        foreach ($scriptKeys as $scriptKey) {
            $manifest = $this->scriptRegistry->getManifest((string) $scriptKey);
            if ($manifest === null) {
                continue;
            }
            $scriptsPipeline[] = [
                'script_key'        => $manifest['script_key'],
                'title'             => $manifest['title'],
                'description'       => $manifest['description'],
                'source_module'     => $manifest['source_module'],
                'target_module'     => $manifest['target_module'],
                'declarative_rules' => $manifest['declarative_rules'] ?? [],
            ];
            $declarativeRules = $this->appendUniqueRules(
                $declarativeRules,
                (array) ($manifest['declarative_rules'] ?? [])
            );
            $fieldMappings = array_merge(
                $fieldMappings,
                $this->formatManifestFieldMappings($manifest, $srcTierSlug, $dstTierSlug)
            );
        }

        return [$scriptsPipeline, $fieldMappings, $declarativeRules];
    }

    /**
     * @param list<string>       $existing
     * @param array<int, mixed>  $candidates
     * @return list<string>
     */
    private function appendUniqueRules(array $existing, array $candidates): array
    {
        foreach ($candidates as $ruleExpr) {
            if (is_string($ruleExpr) && !in_array($ruleExpr, $existing, true)) {
                $existing[] = $ruleExpr;
            }
        }

        return $existing;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<array<string, mixed>>
     */
    private function formatManifestFieldMappings(array $manifest, string $srcTierSlug, string $dstTierSlug): array
    {
        $mappings = [];
        foreach ($manifest['field_mappings'] as $mapping) {
            $expr = (string) ($mapping['expression'] ?? sprintf(
                '%s.%s.%s <-> %s.%s.%s',
                $srcTierSlug,
                (string) $manifest['source_module'],
                (string) $mapping['source_field'],
                $dstTierSlug,
                (string) $manifest['target_module'],
                (string) $mapping['target_field']
            ));
            $mappings[] = [
                'expression'    => $expr,
                'script_key'    => $manifest['script_key'],
                'source_module' => $manifest['source_module'],
                'target_module' => $manifest['target_module'],
                'source_field'  => $mapping['source_field'],
                'target_field'  => $mapping['target_field'],
                'direction'     => $mapping['direction'],
                'transform'     => $mapping['transform'],
                'description'   => $mapping['description'],
            ];
        }

        return $mappings;
    }

    /**
     * @param array<string, mixed> $configuredMechanisms
     * @return list<array<string, mixed>>
     */
    private function buildSpecialMechanismsSummary(array $configuredMechanisms, bool $isSyncWorkflow): array
    {
        $specialMechanisms = [];
        foreach (SyncSpecialMechanismsCatalog::getAll() as $item) {
            $key = (string) $item['key'];
            $defaultEnabled = $isSyncWorkflow ? (bool) $item['default_enabled'] : false;
            $specialMechanisms[] = [
                'key'         => $key,
                'title'       => $item['title'],
                'description' => $item['description'],
                'badge'       => $item['badge'],
                'icon'        => $item['icon'],
                'enabled'     => (bool) ($configuredMechanisms[$key] ?? $defaultEnabled),
            ];
        }

        return $specialMechanisms;
    }

    private function resolveNodeCategory(string $type): string
    {
        if (str_starts_with($type, 'trigger')) {
            return 'trigger';
        }

        return (str_contains($type, 'condition') || $type === 'node_switch') ? 'condition' : 'action';
    }

    private function formatTierDisplayName(string $tierSlug): string
    {
        return match (strtolower($tierSlug)) {
            'workspace'   => 'Workspace',
            'cms', 'shop' => 'CMS',
            'panel'       => 'Panel',
            default       => strtoupper($tierSlug),
        };
    }

    private function resolveDirectionLabel(string $direction, string $srcTierSlug, string $dstTierSlug): string
    {
        $srcLabel = $this->formatTierDisplayName($srcTierSlug);
        $dstLabel = $this->formatTierDisplayName($dstTierSlug);

        return match ($direction) {
            'crm_to_helpdesk' => 'One-Way (CRM -> Helpdesk)',
            'helpdesk_to_crm' => 'One-Way (Helpdesk -> CRM)',
            'crm_to_shop', 'source_to_target', 'one_way' => sprintf('One-Way (%s -> %s)', $srcLabel, $dstLabel),
            'shop_to_crm', 'target_to_source' => sprintf('One-Way (%s -> %s)', $dstLabel, $srcLabel),
            default => sprintf('Bidirectional (%s <-> %s)', $srcLabel, $dstLabel),
        };
    }

    private function resolveWatermarkLabel(string $mode, string $value): string
    {
        return match ($mode) {
            'from_date'      => 'From date (' . ($value !== '' ? $value : 'configured date') . ')',
            'from_record_id' => 'From record ID >= ' . ($value !== '' ? $value : '1'),
            'all_historical' => 'Full historical backfill (all records)',
            default          => 'New and modified records since activation (Watermark)',
        };
    }

    private function resolveTriggerLabel(string $trigger): string
    {
        return match ($trigger) {
            'before_create' => 'Before Record Create (Validation Guard)',
            'after_create'  => 'After Record Created (Transactional Outbox)',
            'before_update' => 'Before Record Update',
            'after_update'  => 'After Record Updated (SHA-256 Delta)',
            'after_save'    => 'After Record Save + Scheduled CRON',
            'manual'        => 'Manual or REST API Trigger',
            default         => $trigger,
        };
    }
}
