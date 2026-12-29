<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowActionExecutor;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowDagParser;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use App\Modules\Panel\Automation\Workflows\Domain\Service\WorkflowNodeTypeRegistry;
use InvalidArgumentException;

/**
 * Parses, normalizes, and authorizes `#65 Workflows` DAG definitions via `WorkflowDagParser` AST (`#173`).
 *
 * - Rejects malformed JSON or conflicting `name` vs `type` / `data.node_type` / `parameters.node_type` declarations.
 * - Strips protected security columns from `pinData` / `pin_data`.
 * - Enforces Panel `/system/profiles` capabilities (`workflows` `manage` action `#75`, cross-module permissions,
 *   and field write permissions) across all parsed nodes, `sync_specification`, and `settings.error_workflow_id`.
 * - Returns canonical normalized JSON so downstream persistence never stores unparsed escape sequences.
 */
final readonly class WorkflowGraphDefinitionGuard
{
    public const string WORKFLOWS_MODULE = 'workflows';

    /** @var list<string> System, sync, sub-workflow, and broadcast node types requiring `workflows.manage`. */
    public const array PRIVILEGED_NODE_TYPES = [
        'action_sync_script', 'action_execute_sync_pipeline', 'action_domain_lifecycle',
        'evaluate_ticket_sla', 'action_evaluate_ticket_sla',
        'recalculate_contract_budget', 'action_recalculate_contract_budget',
        'sync_account_lockout', 'action_sync_account_lockout',
        'provision_sold_items', 'action_provision_sold_items',
        'apply_stage_completion_fields', 'action_apply_stage_completion_fields',
        'execute_workflow', 'action_execute_workflow', 'node_sub_workflow', 'node_execute_workflow',
        'action_assign_round_robin', 'assign_round_robin', 'action_send_newsletter',
        'action_newsletter_resolve_contact', 'action_newsletter_evaluate_campaign',
        'action_newsletter_link_campaign_mm', 'action_newsletter_finalize_status',
        'action_convert_record', 'action_materialize_form_submission',
    ];

    /** @var array<string, array{0: string, 1: string}> Node type -> [targetModule, requiredActionOrView]. */
    private const array CROSS_MODULE_NODE_REQUIREMENTS = [
        'action_create_ticket' => ['tickets', 'create'], 'action_set_pending_timer' => ['tickets', 'edit'],
        'action_pause_resume_sla' => ['tickets', 'edit'], 'action_lock_ticket' => ['tickets', 'edit'],
        'action_append_email_to_ticket' => ['tickets', 'edit'], 'action_lookup_contact' => ['contacts', 'view'],
        'action_create_comment' => ['comments', 'create'], 'action_archive_to_documents' => ['documents', 'create'],
        'action_send_notification' => ['notifications', 'view'], 'cadence_step' => ['calendar', 'create'],
        'action_send_email_template' => ['mail_templates', 'view'], 'action_cadence_step' => ['calendar', 'create'],
        'action_send_email' => ['mail_templates', 'view'], 'action_send_email_pdf' => ['mail_templates', 'view'],
        'action_send_email_with_pdf' => ['mail_templates', 'view'],
        'action_newsletter_resolve_contact' => ['contacts', 'create'],
        'action_newsletter_evaluate_campaign' => ['campaigns', 'view'],
        'action_newsletter_link_campaign_mm' => ['campaigns', 'edit'],
        'action_newsletter_finalize_status' => ['forms', 'edit'],
        'action_materialize_form_submission' => ['forms', 'view'],
    ];

    private WorkflowDagParser $parser;

    public function __construct(
        private ?PermissionGuard $guard = null,
        private ?WorkflowRepositoryInterface $workflowRepo = null,
        ?WorkflowDagParser $parser = null,
    ) {
        $this->parser = $parser ?? new WorkflowDagParser();
    }

    /**
     * Validates, authorizes, and returns canonical normalized JSON for a workflow graph or compiled spec.
     *
     * @throws InvalidArgumentException  When JSON or node type declarations are malformed (`422`).
     * @throws PermissionDeniedException When actor lacks `/system/profiles` authorization (`403`).
     */
    public function validateAndNormalize(
        mixed $rawGraph,
        PermissionContext $context,
        string $targetModule = '',
    ): string {
        $decoded = $this->decodeGraphPayload($rawGraph);
        $collectedNodes = $this->canonicalizeContainerNodes($decoded);
        $this->sanitizeEmbeddedPinMaps($decoded);

        $canonicalJson = (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $parsedNodes = $this->parser->extractNodesFromJson($canonicalJson);
        foreach ($parsedNodes as $nodeId => $parsedNode) {
            $collectedNodes[(string) $nodeId] = $parsedNode;
        }

        $this->authorizeGraphAst($decoded, $collectedNodes, $context, trim($targetModule));

        return $canonicalJson;
    }

    /** Strips protected security columns from a single node's `pin_data` array. */
    public static function sanitizePinPayload(?array $pinPayload): ?array
    {
        if ($pinPayload === null) {
            return null;
        }
        foreach (array_keys($pinPayload) as $key) {
            if (in_array(strtolower((string) $key), WorkflowActionExecutor::PROTECTED_COLUMNS, true)) {
                unset($pinPayload[$key]);
            }
        }

        return $pinPayload;
    }

    /** @return array<string, mixed> */
    private function decodeGraphPayload(mixed $rawGraph): array
    {
        if (is_array($rawGraph)) {
            return $rawGraph;
        }
        if (!is_string($rawGraph) || trim($rawGraph) === '') {
            throw new InvalidArgumentException('Workflow graph payload must be a valid JSON object.');
        }
        $decoded = json_decode($rawGraph, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new InvalidArgumentException('Malformed workflow graph JSON payload.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $decoded
     * @return array<string, array<string, mixed>>
     */
    private function canonicalizeContainerNodes(array &$decoded): array
    {
        $collected = [];
        if (isset($decoded['drawflow']['Home']['data']) && is_array($decoded['drawflow']['Home']['data'])) {
            $collected = $this->canonicalizeNodeMap($decoded['drawflow']['Home']['data'], true, 'df_');
        }
        if (isset($decoded['nodes']) && is_array($decoded['nodes'])) {
            $collected += $this->canonicalizeNodeMap($decoded['nodes'], false, 'sp_');
        }

        return $collected;
    }

    /**
     * @param array<int|string, mixed> $nodeMap
     * @return array<string, array<string, mixed>>
     */
    private function canonicalizeNodeMap(array &$nodeMap, bool $isDrawflow, string $prefix): array
    {
        $collected = [];
        foreach ($nodeMap as $key => &$node) {
            if (!is_array($node)) {
                continue;
            }
            $type = $this->assertAndCanonicalizeNode($node, $isDrawflow);
            $params = is_array($node['data'] ?? null) ? $node['data'] : (array) ($node['parameters'] ?? []);
            $collected[$prefix . $key] = ['name' => $type, 'data' => $params];
        }
        unset($node);

        return $collected;
    }

    /** @param array<string, mixed> $node */
    private function assertAndCanonicalizeNode(array &$node, bool $isDrawflow): string
    {
        $unique = $this->extractDeclaredNodeTypes($node);
        if (count($unique) > 1) {
            throw new InvalidArgumentException('Conflicting workflow node type declarations detected.');
        }

        $canonical = $unique[0] ?? 'action_set_field';
        $this->writeCanonicalNodeType($node, $canonical, $isDrawflow);

        return $canonical;
    }

    /**
     * @param array<string, mixed> $node
     * @return list<string>
     */
    private function extractDeclaredNodeTypes(array $node): array
    {
        $raw = [
            $node['name'] ?? null,
            $node['type'] ?? null,
            is_array($node['data'] ?? null) ? ($node['data']['node_type'] ?? null) : null,
            is_array($node['parameters'] ?? null) ? ($node['parameters']['node_type'] ?? null) : null,
        ];
        $trimmed = [];
        foreach ($raw as $val) {
            if (is_string($val) && trim($val) !== '') {
                $trimmed[] = trim($val);
            }
        }

        return array_values(array_unique($trimmed));
    }

    /** @param array<string, mixed> $node */
    private function writeCanonicalNodeType(array &$node, string $canonical, bool $isDrawflow): void
    {
        if ($isDrawflow || isset($node['name'])) {
            $node['name'] = $canonical;
        }
        if (!$isDrawflow || isset($node['type'])) {
            $node['type'] = $canonical;
        }
        if (isset($node['data']) && is_array($node['data'])) {
            $node['data']['node_type'] = $canonical;
        }
        if (isset($node['parameters']) && is_array($node['parameters'])) {
            $node['parameters']['node_type'] = $canonical;
        }
    }

    /** @param array<string, mixed> $decoded */
    private function sanitizeEmbeddedPinMaps(array &$decoded): void
    {
        foreach (['pinData', 'pin_data'] as $pinKey) {
            if (!isset($decoded[$pinKey]) || !is_array($decoded[$pinKey])) {
                continue;
            }
            foreach ($decoded[$pinKey] as $nodeId => $pinRow) {
                if (is_array($pinRow)) {
                    $decoded[$pinKey][$nodeId] = self::sanitizePinPayload($pinRow) ?? [];
                }
            }
        }
    }

    /**
     * @param array<string, mixed>                $decoded
     * @param array<string, array<string, mixed>> $nodes
     */
    private function authorizeGraphAst(
        array $decoded,
        array $nodes,
        PermissionContext $context,
        string $targetModule,
    ): void {
        $syncSpec = is_array($decoded['sync_specification'] ?? null) ? $decoded['sync_specification'] : [];
        $settings = is_array($decoded['settings'] ?? null) ? $decoded['settings'] : [];
        $errWfId = (int) ($settings['error_workflow_id'] ?? 0);
        $requiresManage = !empty($syncSpec['is_sync_workflow']) || !empty($syncSpec['scripts']) || $errWfId > 0;

        foreach ($nodes as $node) {
            $type = trim((string) ($node['name'] ?? ($node['type'] ?? '')));
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            if (in_array($type, self::PRIVILEGED_NODE_TYPES, true)) {
                $requiresManage = true;
            }
            $this->authorizeSingleNode($type, $data, $context, $targetModule);
        }

        if ($requiresManage && !$this->canManageWorkflows($context)) {
            throw new PermissionDeniedException('Permission denied for privileged workflow actions.');
        }
        if ($errWfId > 0) {
            $this->assertReferencedWorkflowReadable($errWfId, $context);
        }
    }

    /** @param array<string, mixed> $data */
    private function authorizeSingleNode(
        string $type, array $data, PermissionContext $context, string $targetModule
    ): void {
        if ($type === '' || !WorkflowNodeTypeRegistry::isSupported($type)) {
            throw new InvalidArgumentException(sprintf('Unsupported workflow node type "%s".', $type));
        }
        if (isset(self::CROSS_MODULE_NODE_REQUIREMENTS[$type])) {
            [$reqMod, $reqCap] = self::CROSS_MODULE_NODE_REQUIREMENTS[$type];
            $this->assertModuleCapability($context, $reqMod, $reqCap);
        }
        $explicitMod = trim((string) ($data['module'] ?? ''));
        if ($explicitMod !== '' && $explicitMod !== $targetModule) {
            $this->assertModuleCapability($context, $explicitMod, 'edit');
        }
        $subWfId = (int) ($data['sub_workflow_id'] ?? 0);
        if ($subWfId > 0) {
            $this->assertReferencedWorkflowReadable($subWfId, $context);
        }
        $this->assertFieldMutationsAllowed($type, $data, $context, $targetModule);
    }

    /** @param array<string, mixed> $data */
    private function assertFieldMutationsAllowed(
        string $type,
        array $data,
        PermissionContext $context,
        string $targetModule,
    ): void {
        foreach ($this->extractMutatedFieldKeys($type, $data) as $field) {
            if (in_array(strtolower($field), WorkflowActionExecutor::PROTECTED_COLUMNS, true)) {
                throw new InvalidArgumentException(
                    sprintf('Workflow node cannot mutate protected column "%s".', $field)
                );
            }
            $canWrite = $targetModule === ''
                || $this->guard === null
                || $this->guard->canField($context, $targetModule, $field, 'write');
            if (!$canWrite) {
                throw new PermissionDeniedException(
                    sprintf('Write permission denied on field "%s.%s".', $targetModule, $field)
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function extractMutatedFieldKeys(string $type, array $data): array
    {
        $keys = [];
        if (in_array($type, ['action_set_field', 'action_update_field'], true)) {
            $keys[] = trim((string) ($data['field_key'] ?? ''));
        } elseif (in_array($type, ['action_edit_fields', 'node_set'], true)) {
            $map = is_array($data['fields'] ?? null) ? $data['fields'] : (array) ($data['assignments'] ?? []);
            foreach ($map as $k => $v) {
                $keys[] = is_array($v) && isset($v['field']) ? trim((string) $v['field']) : trim((string) $k);
            }
        } elseif (in_array($type, ['action_code_transform', 'node_code'], true)) {
            $renamed = array_map(
                static fn(mixed $to): string => trim((string) $to),
                (array) ($data['rename_fields'] ?? [])
            );
            $computed = array_map('trim', array_map('strval', array_keys((array) ($data['computed_fields'] ?? []))));
            $keys = array_merge($renamed, $computed);
        }

        return array_values(array_filter($keys));
    }

    private function canManageWorkflows(PermissionContext $context): bool
    {
        return $this->guard !== null && $this->guard->canAction($context, 'manage', self::WORKFLOWS_MODULE);
    }

    private function assertModuleCapability(PermissionContext $context, string $module, string $capability): void
    {
        if ($this->guard === null) {
            return;
        }
        $allowed = $capability === 'view'
            ? $this->guard->canView($context, 'module', $module)
            : ($this->guard->canView($context, 'module', $module)
                && $this->guard->canAction($context, $capability, $module));
        if (!$allowed) {
            throw new PermissionDeniedException(
                sprintf('Permission denied for cross-module workflow target "%s".', $module)
            );
        }
    }

    private function assertReferencedWorkflowReadable(int $workflowId, PermissionContext $context): void
    {
        if ($this->workflowRepo === null) {
            return;
        }
        $refWf = $this->workflowRepo->findById($workflowId);
        if ($refWf === null || $refWf->specialAccess !== 1) {
            throw new InvalidArgumentException(sprintf('Referenced workflow #%d does not exist.', $workflowId));
        }
        if ($this->guard === null) {
            return;
        }
        $subject = [
            'module'         => self::WORKFLOWS_MODULE,
            'module_name'    => self::WORKFLOWS_MODULE,
            'id'             => $refWf->id,
            'owner'          => $refWf->owner,
            'created_by'     => $refWf->createdBy,
            'special_access' => $refWf->specialAccess,
        ];
        if (!$this->guard->canRecord($context, $subject, 'read')) {
            throw new PermissionDeniedException(sprintf('Access denied to referenced workflow #%d.', $workflowId));
        }
    }
}
