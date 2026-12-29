<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;

/**
 * Authoritative registry of supported `#65 Workflows` DAG trigger, condition, sub-workflow,
 * and action node types, with an extensible registration seam for custom extension nodes.
 */
final class WorkflowNodeTypeRegistry implements ResettableCacheInterface
{
    /** @var list<string> Canonical trigger entry node types. */
    public const array SUPPORTED_TRIGGER_NODE_TYPES = [
        'trigger', 'trigger_event', 'trigger_Event', 'trigger_schedule', 'trigger_Schedule',
        'trigger_record_event', 'trigger_email', 'trigger_save', 'trigger_created',
        'trigger_updated', 'trigger_deleted', 'trigger_manual', 'trigger_crud',
        'trigger_error', 'trigger_sub_workflow',
    ];

    /** @var list<string> Canonical condition, filter gate, and switch router node types. */
    public const array SUPPORTED_CONDITION_NODE_TYPES = [
        'condition', 'condition_if', 'condition_switch', 'node_switch',
        'condition_filter_gate', 'condition_business_hours',
        'condition_ticket_prefix', 'condition_helpdesk',
    ];

    /** @var list<string> Canonical nested sub-workflow invocation node types. */
    public const array SUPPORTED_SUBWORKFLOW_NODE_TYPES = [
        'execute_workflow', 'action_execute_workflow', 'node_sub_workflow', 'node_execute_workflow',
    ];

    /** @var list<string> Canonical action, data transform, sync, and domain lifecycle node types. */
    public const array SUPPORTED_ACTION_NODE_TYPES = [
        'action_abort', 'action_set_field', 'action_update_field', 'action_edit_fields', 'node_set',
        'action_code_transform', 'node_code', 'action_merge_branches', 'node_merge',
        'action_split_batches', 'node_split_in_batches', 'node_delay_timer',
        'action_lookup_contact', 'action_create_ticket', 'action_set_pending_timer',
        'action_pause_resume_sla', 'action_lock_ticket', 'action_append_email_to_ticket',
        'action_create_comment', 'action_send_notification', 'action_send_email_template',
        'action_send_email', 'action_generate_pdf', 'action_send_email_with_pdf',
        'action_send_email_pdf', 'action_archive_to_documents', 'action_send_newsletter',
        'action_newsletter_resolve_contact', 'action_newsletter_evaluate_campaign',
        'action_newsletter_link_campaign_mm', 'action_newsletter_finalize_status',
        'action_assign_round_robin', 'assign_round_robin', 'cadence_step', 'action_cadence_step',
        'action_sync_script', 'action_execute_sync_pipeline', 'evaluate_ticket_sla',
        'action_evaluate_ticket_sla', 'recalculate_contract_budget',
        'action_recalculate_contract_budget', 'sync_account_lockout', 'action_sync_account_lockout',
        'apply_stage_completion_fields', 'action_apply_stage_completion_fields',
        'provision_sold_items', 'action_provision_sold_items', 'action_domain_lifecycle',
        'action_convert_record', 'action_materialize_form_submission',
    ];

    /** @var array<string, true> */
    private static array $extensionNodeTypes = [];

    public static function registerExtensionNodeType(string $nodeType): void
    {
        $clean = trim($nodeType);
        if ($clean !== '') {
            RuntimeMemoryRegistry::register(self::class);
            self::$extensionNodeTypes[$clean] = true;
        }
    }

    public static function resetMemoryState(): void
    {
        self::$extensionNodeTypes = [];
    }

    public static function isTrigger(string $nodeType): bool
    {
        return in_array($nodeType, self::SUPPORTED_TRIGGER_NODE_TYPES, true);
    }

    public static function isCondition(string $nodeType): bool
    {
        return in_array($nodeType, self::SUPPORTED_CONDITION_NODE_TYPES, true);
    }

    public static function isSubWorkflow(string $nodeType): bool
    {
        return in_array($nodeType, self::SUPPORTED_SUBWORKFLOW_NODE_TYPES, true);
    }

    public static function isSupported(string $nodeType): bool
    {
        return self::isTrigger($nodeType)
            || self::isCondition($nodeType)
            || self::isSubWorkflow($nodeType)
            || in_array($nodeType, self::SUPPORTED_ACTION_NODE_TYPES, true)
            || isset(self::$extensionNodeTypes[$nodeType]);
    }
}
