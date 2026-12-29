<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Service\WorkflowNodeTypeRegistry;

/** Workflow DAG Canvas Graph Parser, Spec Normalizer, PinData Extractor, and Static DAG Validator. */
final readonly class WorkflowDagParser
{
    public const string TRIGGER_PREFIX = 'trigger_';
    public const string TRIGGER_NAME = 'trigger';

    /** @return array<string, array<string, mixed>> */
    public function parseGraphNodes(Workflow $workflow): array
    {
        $raw = $workflow->compiledFlow ?? $workflow->graphData;
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $nodes = $this->extractNodesFromJson($raw);
        if ($nodes === [] && $workflow->graphData !== null && $workflow->graphData !== $raw) {
            return $this->extractNodesFromJson($workflow->graphData);
        }

        return $nodes;
    }

    /** @return array<string, array<string, mixed>> */
    public function extractNodesFromJson(string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $homeData = $decoded['drawflow']['Home']['data'] ?? null;
        if (is_array($homeData)) {
            return $this->indexArrayNodes($homeData);
        }

        return isset($decoded['nodes']) && is_array($decoded['nodes'])
            ? $this->normalizeSpecNodes($decoded['nodes'], (array) ($decoded['connections'] ?? []))
            : [];
    }

    /** @return array<string, array<string, mixed>> */
    public function extractPinData(Workflow $workflow): array
    {
        foreach ([$workflow->compiledFlow, $workflow->graphData] as $raw) {
            if ($raw === null || trim($raw) === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['pinData']) && is_array($decoded['pinData'])) {
                $pins = [];
                foreach ($decoded['pinData'] as $nodeId => $data) {
                    if (is_array($data)) {
                        $pins[(string) $nodeId] = $data;
                    }
                }

                return $pins;
            }
        }

        return [];
    }

    /** @return array<string, mixed> */
    public function extractSettings(Workflow $workflow): array
    {
        foreach ([$workflow->compiledFlow, $workflow->graphData] as $raw) {
            if ($raw === null || trim($raw) === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['settings']) && is_array($decoded['settings'])) {
                return $decoded['settings'];
            }
        }

        return ['execution_order' => 'v1_topological', 'save_run_traces' => true, 'transactional' => true];
    }

    /** @param array<string, array<string, mixed>> $nodes */
    public function findTriggerNodeId(array $nodes): ?string
    {
        foreach ($nodes as $id => $node) {
            $name = (string) ($node['name'] ?? ($node['type'] ?? ''));
            if (WorkflowNodeTypeRegistry::isTrigger($name) || str_starts_with($name, self::TRIGGER_PREFIX)) {
                return (string) $id;
            }
        }
        $keys = array_keys($nodes);

        return isset($keys[0]) ? (string) $keys[0] : null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, bool>  $visited
     * @param list<string>         $queue
     */
    public function enqueueNextNodes(array $node, string $branchToFollow, array $visited, array &$queue): void
    {
        $connections = $node['outputs'][$branchToFollow]['connections'] ?? null;
        if (!is_array($connections)) {
            return;
        }
        foreach ($connections as $conn) {
            $targetNode = (string) ($conn['node'] ?? '');
            if ($targetNode !== '' && !isset($visited[$targetNode])) {
                $queue[] = $targetNode;
            }
        }
    }

    /**
     * @return array{
     *     is_valid: bool, node_count: int, has_trigger: bool,
     *     unreachable_nodes: list<string>, cycles_detected: bool, warnings: list<string>
     * }
     */
    public function validateGraph(Workflow $workflow): array
    {
        $nodes = $this->parseGraphNodes($workflow);
        if ($nodes === []) {
            return [
                'is_valid' => false, 'node_count' => 0, 'has_trigger' => false,
                'unreachable_nodes' => [], 'cycles_detected' => false,
                'warnings' => ['Workflow graph contains no nodes.'],
            ];
        }

        $hasExplicitTrigger = $this->hasExplicitTriggerNode($nodes);
        [$reachable, $cyclesDetected] = $this->traceReachabilityAndCycles($nodes, $this->findTriggerNodeId($nodes));
        [$unreachable, $warnings, $hasUnsupported] = $this->collectValidationWarnings(
            $nodes,
            $reachable,
            $hasExplicitTrigger,
            $cyclesDetected
        );

        return [
            'is_valid'          => !$cyclesDetected && $unreachable === [] && !$hasUnsupported,
            'node_count'        => count($nodes),
            'has_trigger'       => $hasExplicitTrigger,
            'unreachable_nodes' => $unreachable,
            'cycles_detected'   => $cyclesDetected,
            'warnings'          => $warnings,
        ];
    }

    /** @param array<string, array<string, mixed>> $nodes */
    private function hasExplicitTriggerNode(array $nodes): bool
    {
        foreach ($nodes as $n) {
            $name = (string) ($n['name'] ?? ($n['type'] ?? ''));
            if (WorkflowNodeTypeRegistry::isTrigger($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @return array{0: array<string, bool>, 1: bool}
     */
    private function traceReachabilityAndCycles(array $nodes, ?string $triggerId): array
    {
        if ($triggerId === null) {
            return [[], false];
        }

        $reachable = [];
        $cyclesDetected = false;
        $stack = [[$triggerId, [$triggerId => true]]];

        while ($stack !== []) {
            [$curr, $path] = array_pop($stack);
            $reachable[$curr] = true;
            foreach ($this->extractOutgoingTargets($nodes[$curr] ?? []) as $next) {
                if (!isset($nodes[$next])) {
                    continue;
                }
                if (isset($path[$next])) {
                    $cyclesDetected = true;
                } elseif (!isset($reachable[$next])) {
                    $stack[] = [$next, $path + [$next => true]];
                }
            }
        }

        return [$reachable, $cyclesDetected];
    }

    /**
     * @param array<string, mixed> $node
     * @return list<string>
     */
    private function extractOutgoingTargets(array $node): array
    {
        $targets = [];
        foreach ((array) ($node['outputs'] ?? []) as $portData) {
            foreach ((array) ($portData['connections'] ?? []) as $conn) {
                $next = is_array($conn) ? (string) ($conn['node'] ?? '') : '';
                if ($next !== '') {
                    $targets[] = $next;
                }
            }
        }

        return $targets;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, bool>                 $reachable
     * @return array{0: list<string>, 1: list<string>, 2: bool}
     */
    private function collectValidationWarnings(
        array $nodes,
        array $reachable,
        bool $hasExplicitTrigger,
        bool $cyclesDetected
    ): array {
        $unreachable = [];
        $hasUnsupported = false;
        $warnings = $hasExplicitTrigger ? [] : ['No explicit trigger node found; execution starts at first node.'];

        foreach ($nodes as $id => $node) {
            $strId = (string) $id;
            if (!isset($reachable[$strId])) {
                $unreachable[] = $strId;
                $warnings[] = sprintf('Node #%s is unreachable (disconnected from trigger).', $strId);
            }
            $type = (string) ($node['name'] ?? ($node['data']['node_type'] ?? ''));
            if ($type === '' || !WorkflowNodeTypeRegistry::isSupported($type)) {
                $hasUnsupported = true;
                $warnings[] = sprintf('Node #%s uses unsupported workflow node type "%s".', $strId, $type);
            }
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            if ($type === 'action_set_field' && empty($data['field_key'])) {
                $warnings[] = sprintf('Node #%s (action_set_field) is missing field_key.', $strId);
            }
        }
        if ($cyclesDetected) {
            $warnings[] = 'Cycle detected in workflow graph; cycle guard will prevent infinite loop.';
        }

        return [$unreachable, $warnings, $hasUnsupported];
    }

    /**
     * @param array<int|string, mixed> $items
     * @return array<string, array<string, mixed>>
     */
    private function indexArrayNodes(array $items): array
    {
        $indexed = [];
        foreach ($items as $k => $v) {
            if (is_array($v)) {
                $indexed[(string) $k] = $v;
            }
        }

        return $indexed;
    }

    /**
     * @param array<int|string, mixed> $rawNodes
     * @param array<string, mixed>     $connections
     * @return array<string, array<string, mixed>>
     */
    private function normalizeSpecNodes(array $rawNodes, array $connections): array
    {
        if (!array_is_list($rawNodes)) {
            return $this->indexArrayNodes($rawNodes);
        }

        $indexed = [];
        foreach ($rawNodes as $idx => $node) {
            if (is_array($node)) {
                $normalized = $this->normalizeSingleSpecNode($idx, $node, $connections);
                $indexed[$normalized['id']] = $normalized;
            }
        }

        return $indexed;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $connections
     * @return array<string, mixed>
     */
    private function normalizeSingleSpecNode(int|string $idx, array $node, array $connections): array
    {
        $id = (string) ($node['id'] ?? ((int) $idx + 1));
        $type = (string) ($node['name'] ?? ($node['type'] ?? 'action_set_field'));
        $params = [];
        if (is_array($node['data'] ?? null)) {
            $params = $node['data'];
        } elseif (is_array($node['parameters'] ?? null)) {
            $params = $node['parameters'];
        }
        $params['node_type'] = $type;

        $outputs = is_array($node['outputs'] ?? null) ? $node['outputs'] : [];
        if ($outputs === [] && isset($connections[$id]) && is_array($connections[$id])) {
            $outputs = $this->normalizeNodeConnections($connections[$id]);
        }

        return [
            'id'      => $id,
            'name'    => $type,
            'label'   => (string) ($node['label'] ?? $type),
            'data'    => $params,
            'outputs' => $outputs,
        ];
    }

    /**
     * @param array<string, mixed> $nodeConnections
     * @return array<string, array{connections: list<array{node: string, output: string}>}>
     */
    private function normalizeNodeConnections(array $nodeConnections): array
    {
        $outputs = [];
        foreach ($nodeConnections as $portName => $targets) {
            $portConns = [];
            foreach ((array) $targets as $target) {
                if (is_array($target) && isset($target['node'])) {
                    $portConns[] = [
                        'node'   => (string) $target['node'],
                        'output' => (string) ($target['input'] ?? ($target['output'] ?? 'input_1')),
                    ];
                }
            }
            $outputs[(string) $portName] = ['connections' => $portConns];
        }

        return $outputs;
    }
}
