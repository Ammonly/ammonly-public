<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Sync\Application\Service\SyncConditionEvaluator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Domain\Model\WorkflowExecutionContext;
use App\Modules\User\Contracts\Application\Service\SlaBusinessHoursCalculatorService;
use DateTimeImmutable;
use PDO;

/**
 * Workflow DAG Condition, Switch Router, and Filter Gate Evaluator.
 *
 * Evaluates branch criteria, multi-branch n8n Switch routing (`condition_switch`),
 * silent n8n Filter gates (`condition_filter_gate`), dynamic expressions (`{{ $json.field }}`),
 * change detection, and specialized Helpdesk ticket prefix detection.
 *
 * @package App\Modules\Automation\Application\Service\Dag
 */
final readonly class WorkflowConditionEvaluator
{
    public const string OUTPUT_1 = 'output_1';
    public const string OUTPUT_2 = 'output_2';
    public const string OUTPUT_FILTERED = 'output_filtered';
    private const string MODULE_EMAILS = 'emails';

    private string $tablePrefix;
    private WorkflowExpressionResolver $expressionResolver;
    private SyncConditionEvaluator $syncConditionEvaluator;

    /**
     * WorkflowConditionEvaluator constructor.
     */
    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?WorkflowExpressionResolver $expressionResolver = null,
        ?SyncConditionEvaluator $syncConditionEvaluator = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->expressionResolver = $expressionResolver ?? new WorkflowExpressionResolver();
        $this->syncConditionEvaluator = $syncConditionEvaluator ?? new SyncConditionEvaluator();
    }

    /**
     * Executes conditional, Switch router, or Filter gate branch logic.
     *
     * @param string                   $nodeType       Node type identifier.
     * @param array<string, mixed>     $node           Node definition.
     * @param WorkflowExecutionContext $execContext    Active context.
     * @param string                   $branchToFollow Reference to selected branch port.
     * @return WorkflowExecutionContext Context potentially enriched with detected ticket info.
     */
    public function executeConditionNode(
        string                   $nodeType,
        array                    $node,
        WorkflowExecutionContext $execContext,
        string                   &$branchToFollow
    ): WorkflowExecutionContext {
        if ($nodeType === 'condition_ticket_prefix') {
            return $this->executeConditionTicketPrefix($execContext, $branchToFollow);
        }

        $params = is_array($node['data'] ?? null) ? $node['data'] : [];

        if ($nodeType === 'condition_switch' || $nodeType === 'node_switch') {
            $branchToFollow = $this->evaluateSwitchBranch($params, $execContext);

            return $execContext;
        }

        if ($nodeType === 'condition_business_hours') {
            $params['field_key'] = 'id';
            $params['operator'] = 'is_business_hours';
        }

        $isMet = $this->evaluateCondition($params, $execContext);
        $falsePort = $nodeType === 'condition_filter_gate' ? self::OUTPUT_FILTERED : self::OUTPUT_2;
        $branchToFollow = $isMet ? self::OUTPUT_1 : $falsePort;

        return $execContext;
    }

    /**
     * Evaluates a multi-output n8n Switch node and returns the matching output port (`output_1..4` or fallback).
     *
     * @param array<string, mixed> $params
     */
    public function evaluateSwitchBranch(array $params, WorkflowExecutionContext $execContext): string
    {
        $fieldKey = (string) ($params['field_key'] ?? '');
        $rules = is_array($params['rules'] ?? null) ? $params['rules'] : [];

        if ($rules !== []) {
            foreach ($rules as $idx => $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $ruleParams = [
                    'field_key' => (string) ($rule['field_key'] ?? ($rule['field'] ?? $fieldKey)),
                    'operator'  => (string) ($rule['operator'] ?? 'equals'),
                    'value'     => $rule['value'] ?? ($rule['expected_value'] ?? null),
                ];
                if ($this->evaluateCondition($ruleParams, $execContext)) {
                    return (string) ($rule['output'] ?? ('output_' . ($idx + 1)));
                }
            }
        }

        $cases = is_array($params['cases'] ?? null) ? $params['cases'] : [];
        if ($fieldKey !== '' && $cases !== []) {
            $actual = (string) ($execContext->currentData[$fieldKey] ?? '');
            if (isset($cases[$actual])) {
                return (string) $cases[$actual];
            }
        }

        return (string) ($params['fallback_output'] ?? 'output_default');
    }

    /**
     * Evaluates a condition node against the current execution context.
     *
     * @param array<string, mixed>     $params      Node parameter rules.
     * @param WorkflowExecutionContext $execContext Active context.
     * @return bool True if condition rules are satisfied.
     */
    public function evaluateCondition(array $params, WorkflowExecutionContext $execContext): bool
    {
        $criteriaResult = $this->evaluateFilterCriteriaIfPresent($params, $execContext);
        if ($criteriaResult !== null) {
            return $criteriaResult;
        }

        $field = (string) ($params['field_key'] ?? '');
        if ($field === '') {
            return true;
        }

        $operator = (string) ($params['operator'] ?? 'equals');
        $rawExpected = $params['value'] ?? ($params['expected_value'] ?? null);
        $expected = $this->expressionResolver->resolveValue($rawExpected, $execContext);
        $currentVal = $execContext->currentData[$field] ?? null;
        $oldVal = $execContext->previousSnapshot[$field] ?? null;

        return match ($operator) {
            'equals', '=='           => (string) $currentVal === (string) $expected,
            'not_equals', '!='       => (string) $currentVal !== (string) $expected,
            'is_empty'               => $currentVal === null || $currentVal === '',
            'is_not_empty'           => $currentVal !== null && $currentVal !== '',
            'contains'               => is_string($currentVal) && str_contains($currentVal, (string) $expected),
            'matches_regex', 'regex' => is_string($currentVal)
                && $this->matchesSafeRegex((string) $expected, $currentVal),
            'greater_than', '>'      => is_numeric($currentVal) && (float) $currentVal > (float) $expected,
            'less_than', '<'         => is_numeric($currentVal) && (float) $currentVal < (float) $expected,
            'is_changed'             => $execContext->hasFieldChanged($field),
            'changed_to'             => $this->hasChangedTo($execContext, $field, $currentVal, $expected),
            'changed_from_to'        => $this->hasChangedFromTo(
                $execContext, $field, $oldVal, $currentVal, $params, $expected
            ),
            'in_array'               => $this->isValueInExpectedList($currentVal, $expected),
            'sla_breached'           => ((string) ($execContext->currentData['sla_status'] ?? '')) === 'breached',
            'is_business_hours'      => $this->isWithinBusinessHours(),
            default                  => true,
        };
    }

    /** @param array<string, mixed> $params */
    private function evaluateFilterCriteriaIfPresent(array $params, WorkflowExecutionContext $execContext): ?bool
    {
        $criteria = $params['filter_criteria'] ?? null;
        $rules = is_array($criteria) ? ($criteria['rules'] ?? []) : [];
        if (is_array($criteria) && is_array($rules) && $rules !== []) {
            return $this->syncConditionEvaluator->evaluate($execContext->currentData, $criteria);
        }

        return null;
    }

    private function hasChangedTo(
        WorkflowExecutionContext $execContext,
        string $field,
        mixed $currentVal,
        mixed $expected
    ): bool {
        return $execContext->hasFieldChanged($field) && (string) $currentVal === (string) $expected;
    }

    /** @param array<string, mixed> $params */
    private function hasChangedFromTo(
        WorkflowExecutionContext $execContext,
        string $field,
        mixed $oldVal,
        mixed $currentVal,
        array $params,
        mixed $expected
    ): bool {
        return $execContext->hasFieldChanged($field)
            && (string) $oldVal === (string) ($params['from_value'] ?? '')
            && (string) $currentVal === (string) $expected;
    }

    private function isValueInExpectedList(mixed $currentVal, mixed $expected): bool
    {
        $items = is_array($expected)
            ? array_map('strval', $expected)
            : array_map('trim', explode(',', (string) $expected));

        return in_array((string) $currentVal, $items, true);
    }

    private function isWithinBusinessHours(): bool
    {
        return (new SlaBusinessHoursCalculatorService(null, $this->pdo, $this->tablePrefix))
            ->isWithinBusinessHours();
    }

    /**
     * Evaluates whether email contains existing ticket number prefix and links ticket ID.
     */
    public function executeConditionTicketPrefix(
        WorkflowExecutionContext $execContext,
        string                   &$branchToFollow
    ): WorkflowExecutionContext {
        $branchToFollow = self::OUTPUT_2;
        $subject = (string) ($execContext->currentData['subject'] ?? '');
        $body = (string) ($execContext->currentData['body_text']
            ?? ($execContext->currentData['body_html'] ?? ''));

        $prefixes = SqlNumberingPrefixRepository::findActivePrefixesForModule(
            'tickets',
            $this->pdo,
            $this->tablePrefix
        );
        $quoted = array_map(static fn(string $pfx): string => preg_quote($pfx, '/'), $prefixes);
        $alt = $quoted !== [] ? implode('|', $quoted) : 'T';
        $pattern = '/(?:\[#|#|\b)((?:' . $alt . ')(?:-\d{4}-\d+|-\d+|\d{3,8}))(?:\]|\b)/i';

        if (!preg_match($pattern, $subject, $m) && !preg_match($pattern, $body, $m)) {
            return $execContext;
        }

        $ticketNo = strtoupper($m[1]);
        $ticketId = $this->lookupTicketIdByNumber($ticketNo);
        if ($ticketId === false && $this->pdo !== null) {
            return $execContext;
        }

        $branchToFollow = self::OUTPUT_1;
        if ($ticketId !== false && $this->pdo !== null) {
            $this->updateAssociatedTicketEmail($execContext->recordId, $execContext->moduleName, (int) $ticketId);
        }

        $dataUpdates = ['ticket_no' => $ticketNo];
        if ($ticketId !== false) {
            $dataUpdates['ticket_id'] = (int) $ticketId;
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, $dataUpdates));
    }

    private function lookupTicketIdByNumber(string $ticketNo): int|false
    {
        if ($this->pdo === null) {
            return false;
        }
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tickets_records');
        $sql = "SELECT id FROM {$table} WHERE ticket_no = :no AND special_access = 1 LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':no' => $ticketNo]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : false;
    }

    private function updateAssociatedTicketEmail(?int $recordId, string $moduleName, int $ticketId): void
    {
        if ($this->pdo === null || $recordId === null || $moduleName !== self::MODULE_EMAILS) {
            return;
        }
        $emailsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_emails_records');
        $upd = "UPDATE {$emailsTable} SET ticket_id = :tid WHERE id = :eid AND special_access = 1";
        $updStmt = $this->pdo->prepare($upd);
        $updStmt->execute([':tid' => $ticketId, ':eid' => $recordId]);

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $ticketsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tickets_records');
        $updTicket = "UPDATE {$ticketsTable} SET updated_at = :now WHERE id = :tid AND special_access = 1";
        $updTicketStmt = $this->pdo->prepare($updTicket);
        $updTicketStmt->execute([':now' => $now, ':tid' => $ticketId]);
    }

    private function matchesSafeRegex(string $pattern, string $subject): bool
    {
        if ($pattern === '' || strlen($pattern) > 512) {
            return false;
        }
        if (preg_match('/(\+|\*|\{[^}]*\})\s*[+*?{]/', $pattern) === 1) {
            return false;
        }
        set_error_handler(static fn(): bool => true);
        try {
            return preg_match($pattern, $subject) === 1;
        } finally {
            restore_error_handler();
        }
    }
}
