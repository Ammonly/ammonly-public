<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Service\WorkflowBlueprintCatalog;
use InvalidArgumentException;
use SimpleXMLElement;

/** n8n-Inspired Declarative Workflow Package Serializer (JSON & XML Import/Export, PinData, Blueprints). */
final readonly class WorkflowPackageSerializer
{
    public const string SCHEMA_VERSION = '2.0';
    public const string FORMAT_NAME = 'AmmonlyWorkflowSpec';

    /** @return array<string, mixed> */
    public function exportToArray(Workflow $workflow): array
    {
        $compiled = $this->decodeJson($workflow->compiledFlow);
        $graph = $this->decodeJson($workflow->graphData);
        if (isset($compiled['nodes']) && is_array($compiled['nodes']) && array_is_list($compiled['nodes'])) {
            [$nodes, $connections] = [$compiled['nodes'], (array) ($compiled['connections'] ?? [])];
        } else {
            [$nodes, $connections] = $this->extractNodesAndConnectionsFromDrawflow($graph);
        }

        return [
            'schema_version' => self::SCHEMA_VERSION, 'format' => self::FORMAT_NAME,
            'meta' => [
                'id' => $workflow->id, 'name' => $workflow->name,
                'description' => (string) ($workflow->description ?? ''),
                'target_module' => $workflow->targetModule, 'trigger_type' => $workflow->triggerType,
                'execution_frequency' => $workflow->executionFrequency,
                'execution_mode' => $workflow->executionMode, 'is_active' => $workflow->isActive,
                'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            'settings' => $compiled['settings'] ?? [
                'execution_order' => 'v1_topological', 'save_run_traces' => true, 'transactional' => true,
            ],
            'sync_specification' => $this->extractSyncSpecification($compiled, $nodes, $workflow),
            'nodes' => $nodes, 'connections' => $connections, 'pinData' => (array) ($compiled['pinData'] ?? []),
        ];
    }

    public function exportToJson(Workflow $workflow): string
    {
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        return (string) json_encode($this->exportToArray($workflow), $flags);
    }

    public function exportToXml(Workflow $workflow): string
    {
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><workflowPackage/>');
        $xml->addAttribute('schemaVersion', self::SCHEMA_VERSION);
        $xml->addAttribute('format', self::FORMAT_NAME);
        $this->appendArrayToXml($this->exportToArray($workflow), $xml);
        return (string) $xml->asXML();
    }

    /** @return array<string, mixed> */
    public function importFromString(string $rawContent, string $format = 'auto'): array
    {
        $trimmed = trim($rawContent);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Empty workflow import payload.');
        }
        $detected = $format === 'auto' ? $this->guessMarkupFormat($trimmed) : $format;
        return $this->normalizeImportedSpec(
            $detected === 'xml' ? $this->parseXmlToSpec($trimmed) : $this->parseJsonToSpec($trimmed)
        );
    }

    private function guessMarkupFormat(string $trimmed): string
    {
        return str_starts_with($trimmed, '<') ? 'xml' : 'json';
    }

    /** @return array<string, mixed> */
    public function updatePinData(Workflow $workflow, string $nodeId, ?array $pinnedPayload): array
    {
        $spec = $this->exportToArray($workflow);
        $pinData = is_array($spec['pinData'] ?? null) ? $spec['pinData'] : [];
        if ($pinnedPayload === null || $pinnedPayload === []) {
            unset($pinData[$nodeId]);
        } else {
            $pinData[$nodeId] = $pinnedPayload;
        }
        $spec['pinData'] = $pinData;
        return $this->normalizeImportedSpec($spec);
    }

    /** @return array<string, mixed> */
    public function buildFromBlueprint(string $blueprintKey): array
    {
        $bp = WorkflowBlueprintCatalog::findByKey($blueprintKey);
        if ($bp === null) {
            throw new InvalidArgumentException('Unknown workflow blueprint key: ' . $blueprintKey);
        }
        if (isset($bp['wizard_preset']) && is_array($bp['wizard_preset'])) {
            return $this->buildFromWizardPayload($bp['wizard_preset']);
        }
        return isset($bp['spec']) && is_array($bp['spec'])
            ? $this->normalizeImportedSpec($bp['spec'])
            : throw new InvalidArgumentException('Invalid blueprint configuration: ' . $blueprintKey);
    }

    /** @return array<string, mixed> */
    public function buildFromWizardPayload(array $w): array
    {
        [$src, $dst] = [(string) ($w['source_tier'] ?? 'workspace'), (string) ($w['target_tier'] ?? 'cms')];
        [$dir, $trig] = [(string) ($w['direction'] ?? 'bidirectional'), (string) ($w['trigger_type'] ?? 'after_save')];
        [$wmMode, $wmVal] = [(string) ($w['watermark_mode'] ?? 'new_only'), (string) ($w['watermark_value'] ?? '')];
        [$onErr, $retries] = [(string) ($w['on_error'] ?? 'stop'), max(0, min(5, (int) ($w['retry_count'] ?? 0)))];
        $defaultScripts = in_array($dst, ['cms', 'shop'], true)
            ? ['ShopCatalogSyncScript', 'ShopCustomerAndOrderSyncScript']
            : ['CompanyAndContractSyncScript', 'TicketCrossTierSyncScript', 'CommentCrossTierSyncScript'];
        $scripts = isset($w['scripts']) && is_array($w['scripts'])
            ? array_values(array_filter(array_map('strval', $w['scripts']))) : $defaultScripts;
        $declRules = isset($w['declarative_rules']) && is_array($w['declarative_rules'])
            ? array_values(array_filter(array_map('strval', $w['declarative_rules']))) : [];
        $mechs = is_array($w['special_mechanisms'] ?? null) ? $w['special_mechanisms'] : [
            'contact_to_user_bridge' => true, 'actor_authorship_bridge' => true,
            'parent_cascade_hydration' => true, 'linked_emails_bridge' => true, 'privacy_internal_gate' => true,
        ];
        $conds = is_array($w['filter_conditions'] ?? null)
            ? $w['filter_conditions'] : ['logic' => 'AND', 'rules' => []];
        $r0 = is_array($conds['rules'][0] ?? null) ? $conds['rules'][0] : [];
        $nodes = [
            ['id' => '1', 'type' => 'trigger_Event', 'label' => 'Start: ' . $trig, 'position' => [80, 180],
                'parameters' => ['node_type' => 'trigger_Event', 'trigger_type' => $trig,
                    'source_tier' => $src, 'target_tier' => $dst]],
            ['id' => '2', 'type' => 'condition_if', 'position' => [380, 180],
                'label' => 'Condition & Watermark Gate (' . $wmMode . ')',
                'parameters' => ['node_type' => 'condition_if',
                    'field_key' => (string) ($r0['field'] ?? 'special_access'),
                    'operator' => (string) ($r0['operator'] ?? 'equals'),
                    'expected_value' => (string) ($r0['value'] ?? '1'), 'filter_criteria' => $conds,
                    'watermark_mode' => $wmMode, 'watermark_value' => $wmVal]],
        ];
        $connections = ['1' => ['output_1' => [['node' => '2', 'input' => 'input_1']]]];
        $prevNodeId = '2';
        foreach ($scripts as $idx => $scriptKey) {
            $nodeId = (string) ($idx + 3);
            $nodes[] = ['id' => $nodeId, 'type' => 'action_sync_script', 'label' => 'Script: ' . $scriptKey,
                'position' => [680 + ($idx * 300), 180],
                'parameters' => ['node_type' => 'action_sync_script', 'script_key' => $scriptKey,
                    'source_tier' => $src, 'target_tier' => $dst, 'direction' => $dir,
                    'special_mechanisms' => $mechs, 'filter_criteria' => $conds, 'watermark_mode' => $wmMode,
                    'watermark_value' => $wmVal, 'on_error' => $onErr, 'retry_count' => $retries]];
            $connections[$prevNodeId] = ['output_1' => [['node' => $nodeId, 'input' => 'input_1']]];
            $prevNodeId = $nodeId;
        }
        $interval = (int) ($w['sync_interval_minutes'] ?? 5);
        return $this->normalizeImportedSpec([
            'schema_version' => self::SCHEMA_VERSION, 'format' => self::FORMAT_NAME,
            'meta' => ['name' => trim((string) ($w['name'] ?? 'Cross-Tier Synchronization Workflow')),
                'description' => (string) ($w['description'] ?? ''), 'trigger_type' => $trig,
                'target_module' => (string) ($w['target_module'] ?? 'tickets'), 'is_active' => true,
                'execution_frequency' => (string) ($w['execution_frequency'] ?? 'always')],
            'settings' => ['execution_order' => 'v1_topological', 'save_run_traces' => true, 'transactional' => true,
                'sync_interval_minutes' => $interval, 'on_error' => $onErr, 'retry_count' => $retries,
                'error_workflow_id' => isset($w['error_workflow_id']) ? (int) $w['error_workflow_id'] : 0],
            'sync_specification' => ['is_sync_workflow' => true, 'source_tier' => $src, 'target_tier' => $dst,
                'direction' => $dir, 'conflict_resolution' => (string) ($w['conflict_resolution'] ?? 'crm_wins'),
                'scripts' => $scripts, 'declarative_rules' => $declRules, 'special_mechanisms' => $mechs,
                'filter_conditions' => $conds, 'watermark_mode' => $wmMode, 'watermark_value' => $wmVal,
                'sync_interval_minutes' => $interval],
            'nodes' => $nodes, 'connections' => $connections, 'pinData' => (array) ($w['pinData'] ?? []),
        ]);
    }

    /** @return array<string, mixed> */
    public function compileToDrawflowGraph(array $spec): array
    {
        $nodes = is_array($spec['nodes'] ?? null) ? $spec['nodes'] : [];
        $connections = is_array($spec['connections'] ?? null) ? $spec['connections'] : [];
        $drawflowData = [];
        foreach ($nodes as $idx => $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = (string) ($node['id'] ?? ($idx + 1));
            $type = (string) ($node['type'] ?? 'action_sync_script');
            $rawParams = is_array($node['parameters'] ?? null) ? $node['parameters'] : [];
            $pos = is_array($node['position'] ?? null) ? $node['position'] : [100 + ($idx * 260), 180];
            $outputs = $this->compileNodeOutputs($type, (array) ($connections[$id] ?? []));
            $drawflowData[$id] = [
                'id' => (int) $id, 'name' => $type, 'data' => array_merge($rawParams, ['node_type' => $type]),
                'class' => $type, 'html' => (string) ($node['label'] ?? $type), 'typenode' => false,
                'inputs' => str_starts_with($type, 'trigger') ? [] : ['input_1' => ['connections' => []]],
                'outputs' => $outputs, 'pos_x' => (int) ($pos[0] ?? 100), 'pos_y' => (int) ($pos[1] ?? 180),
            ];
        }
        return ['drawflow' => ['Home' => ['data' => $drawflowData]]];
    }

    /** @param array<string, mixed> $nodeConnections */
    private function compileNodeOutputs(string $type, array $nodeConnections): array
    {
        $outputs = ['output_1' => ['connections' => []]];
        if (str_contains($type, 'condition')) {
            $outputs['output_2'] = ['connections' => []];
        }
        foreach ($nodeConnections as $portName => $targets) {
            $portConns = [];
            foreach ((array) $targets as $target) {
                if (is_array($target) && isset($target['node'])) {
                    $portConns[] = [
                        'node' => (string) $target['node'], 'output' => (string) ($target['input'] ?? 'input_1'),
                    ];
                }
            }
            $outputs[(string) $portName] = ['connections' => $portConns];
        }
        return $outputs;
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} */
    private function extractNodesAndConnectionsFromDrawflow(array $graph): array
    {
        $rawNodes = $graph['drawflow']['Home']['data'] ?? $graph['nodes'] ?? [];
        if (!is_array($rawNodes)) {
            return [[], []];
        }
        [$nodes, $connections] = [[], []];
        foreach ($rawNodes as $key => $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = (string) ($node['id'] ?? $key);
            $type = (string) ($node['name'] ?? ($node['data']['node_type'] ?? 'action_set_field'));
            $nodes[] = [
                'id' => $id, 'type' => $type, 'label' => $type,
                'position' => [(int) ($node['pos_x'] ?? 100), (int) ($node['pos_y'] ?? 180)],
                'parameters' => is_array($node['data'] ?? null) ? $node['data'] : [],
            ];
            $extracted = $this->extractNodeOutgoingMap((array) ($node['outputs'] ?? []));
            if ($extracted !== []) {
                $connections[$id] = $extracted;
            }
        }
        return [$nodes, $connections];
    }

    /** @return array<string, list<array{node: string, input: string}>> */
    private function extractNodeOutgoingMap(array $outputs): array
    {
        $map = [];
        foreach ($outputs as $port => $portData) {
            foreach ((array) ($portData['connections'] ?? []) as $c) {
                if (is_array($c) && isset($c['node'])) {
                    $map[(string) $port][] = [
                        'node' => (string) $c['node'], 'input' => (string) ($c['output'] ?? 'input_1'),
                    ];
                }
            }
        }
        return $map;
    }

    /** @return array<string, mixed> */
    private function extractSyncSpecification(array $compiled, array $nodes, Workflow $workflow): array
    {
        if (isset($compiled['sync_specification']) && is_array($compiled['sync_specification'])) {
            return $compiled['sync_specification'];
        }
        [$scripts, $rules, $src, $dst, $mechs] = [[], [], 'workspace', 'cms', []];
        $conds = ['logic' => 'AND', 'rules' => []];
        foreach ($nodes as $node) {
            $p = is_array($node['parameters'] ?? null) ? $node['parameters'] : [];
            if (($node['type'] ?? '') === 'action_sync_script' && !empty($p['script_key'])) {
                $scripts[] = (string) $p['script_key'];
                [$src, $dst] = [(string) ($p['source_tier'] ?? $src), (string) ($p['target_tier'] ?? $dst)];
                $mechs = array_merge($mechs, (array) ($p['special_mechanisms'] ?? []));
                $conds = is_array($p['filter_criteria'] ?? null) ? $p['filter_criteria'] : $conds;
                $rules = array_merge($rules, (array) ($p['declarative_rules'] ?? []));
            }
        }
        return [
            'is_sync_workflow' => $scripts !== [], 'source_tier' => $src, 'target_tier' => $dst,
            'direction' => 'bidirectional', 'conflict_resolution' => 'crm_wins',
            'scripts' => array_values(array_unique($scripts)),
            'declarative_rules' => array_values(array_unique(array_map('strval', $rules))),
            'special_mechanisms' => $mechs, 'filter_conditions' => $conds,
            'watermark_mode' => 'new_only', 'watermark_value' => '', 'target_module' => $workflow->targetModule,
        ];
    }

    /** @return array<string, mixed> */
    private function parseJsonToSpec(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : throw new InvalidArgumentException('Invalid JSON workflow package.');
    }

    /** @return array<string, mixed> */
    private function parseXmlToSpec(string $xmlString): array
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            throw new InvalidArgumentException('Invalid XML workflow package.');
        }
        $decoded = json_decode((string) json_encode($xml), true);
        $result = [];
        foreach ((is_array($decoded) ? $this->unwrapXmlItems($decoded) : []) as $k => $v) {
            $result[(string) $k] = $v;
        }
        return $result;
    }

    /** @return array<string|int, mixed> */
    private function unwrapXmlItems(array $data): array
    {
        if (isset($data['item']) && count($data) === 1 && is_array($data['item'])) {
            return array_is_list($data['item'])
                ? array_map($this->unwrapXmlNode(...), $data['item']) : [$this->unwrapXmlItems($data['item'])];
        }
        $result = [];
        foreach ($data as $k => $v) {
            if ($k !== '@attributes') {
                $result[$k] = $this->unwrapXmlNode($v);
            }
        }
        return $result;
    }

    private function unwrapXmlNode(mixed $value): mixed
    {
        return is_array($value) ? $this->unwrapXmlItems($value) : $value;
    }

    /** @return array<string, mixed> */
    private function normalizeImportedSpec(array $spec): array
    {
        $m = is_array($spec['meta'] ?? null) ? $spec['meta'] : $spec;
        $isActive = ($m['is_active'] ?? true) !== false && ($m['is_active'] ?? true) !== 'false';
        $defaultMode = $isActive ? 'automatic' : 'disabled';
        return [
            'name' => $this->scalarOrDefault($m['name'] ?? null, 'Imported Workflow'),
            'target_module' => $this->scalarOrDefault($m['target_module'] ?? null, 'tickets'),
            'trigger_type' => $this->scalarOrDefault($m['trigger_type'] ?? null, 'after_create'),
            'execution_frequency' => $this->scalarOrDefault($m['execution_frequency'] ?? null, 'always'),
            'execution_mode' => $this->scalarOrDefault($m['execution_mode'] ?? null, $defaultMode),
            'is_active' => $isActive,
            'description' => is_scalar($m['description'] ?? null) ? (string) $m['description'] : '',
            'graph_data' => (string) json_encode($this->compileToDrawflowGraph($spec), JSON_UNESCAPED_UNICODE),
            'compiled_flow' => (string) json_encode($spec, JSON_UNESCAPED_UNICODE), 'spec' => $spec,
        ];
    }

    private function scalarOrDefault(mixed $v, string $def): string
    {
        $t = is_scalar($v) ? trim((string) $v) : '';
        return $t !== '' ? $t : $def;
    }

    /** @param array<string|int, mixed> $data */
    private function appendArrayToXml(array $data, SimpleXMLElement $xml): void
    {
        foreach ($data as $key => $value) {
            $tagName = $this->resolveXmlTagName($key);
            if (is_array($value)) {
                $child = $xml->addChild($tagName);
                if ($child !== null) {
                    $this->appendArrayToXml($value, $child);
                }
            } else {
                $strVal = is_bool($value) ? var_export($value, true) : (string) $value;
                $xml->addChild($tagName, htmlspecialchars($strVal, ENT_XML1 | ENT_COMPAT, 'UTF-8'));
            }
        }
    }

    private function resolveXmlTagName(int|string $key): string
    {
        $sanitized = is_numeric($key) ? '' : (string) preg_replace('/\W/', '_', (string) $key);
        $tag = $sanitized !== '' ? $sanitized : 'item';
        return is_numeric($tag[0] ?? '') ? 'node_' . $tag : $tag;
    }

    /** @return array<string, mixed> */
    private function decodeJson(?string $raw): array
    {
        $decoded = ($raw !== null && trim($raw) !== '') ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }
}
