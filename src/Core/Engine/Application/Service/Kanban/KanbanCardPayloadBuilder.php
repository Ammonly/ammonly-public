<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use PDO;

/**
 * Formats authorized Kanban card payloads, groups cards into status columns,
 * resolves closed status semantics, and masks sensitive/unauthorized fields.
 *
 * @package App\Core\Engine\Application\Service\Kanban
 */
final readonly class KanbanCardPayloadBuilder
{
    private const array SENSITIVE_CREDENTIAL_COLUMNS = [
        'password', 'password_hash', 'totp_secret', 'mfa_secret', 'recovery_codes',
        'reset_token', 'password_reset_token', 'secret_key', 'api_secret', 'api_token',
    ];
    private const array STRUCTURAL_METADATA_COLUMNS = [
        'id', 'owner', 'owner_type', 'co_owners', 'shared_with', 'company_id',
        'special_access', 'is_locked', 'is_superuser',
    ];

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
        private KanbanCardEnricher $cardEnricher,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    public function groupRecordsIntoColumns(array $columns, array $records): array
    {
        $buckets = [];
        foreach ($columns as $col) {
            $key = (string) $col['value_key'];
            $buckets[$key] = [
                'key'         => $key,
                'label'       => (string) $col['label'],
                'badge_color' => (string) ($col['badge_color'] ?? 'secondary'),
                'icon_class'  => (string) ($col['icon_class'] ?? 'bi bi-kanban'),
                'count'       => 0,
                'items'       => [],
            ];
        }
        foreach ($records as $card) {
            $statusKey = (string) ($card['status'] ?? 'planned');
            $buckets[$statusKey] ??= [
                'key'         => $statusKey,
                'label'       => ucfirst($statusKey),
                'badge_color' => 'secondary',
                'icon_class'  => 'bi bi-question-circle',
                'count'       => 0,
                'items'       => [],
            ];
            $buckets[$statusKey]['items'][] = $card;
            $buckets[$statusKey]['count']++;
        }

        return array_values($buckets);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $cardCtx
     * @return array<string, mixed>
     */
    public function buildCardPayload(array $row, array $cardCtx): array
    {
        /** @var PermissionContext $context */
        $context = $cardCtx['context'];
        /** @var PermissionGuard $guard */
        $guard = $cardCtx['guard'];
        $modName = (string) $cardCtx['modName'];
        $nameCol = (string) $cardCtx['nameCol'];
        $prioPid = (int) $cardCtx['priorityPicklist'];
        $picklistMap = $cardCtx['picklistMap'];
        $status = (string) ($row[(string) $cardCtx['statusCol']] ?? 'planned');
        $dueDate = $this->cardEnricher->extractDueDate($row, $context, $guard, $modName);
        /** @var list<string> $closedStatuses */
        $closedStatuses = is_array($cardCtx['closedStatuses'] ?? null) ? $cardCtx['closedStatuses'] : [];
        $isOverdue = $dueDate !== null && $dueDate < (string) $cardCtx['now']
            && !in_array($status, $closedStatuses, true);
        $prioRaw = $guard->canField($context, $modName, 'priority', 'read') && isset($row['priority'])
            ? (string) $row['priority']
            : null;
        $prioPicklist = $prioPid > 0 ? ($picklistMap[$prioPid] ?? []) : [];
        $prioMeta = $this->cardEnricher->resolvePriorityMeta($prioRaw, $prioPicklist);
        $canReadName = $nameCol === '' || $guard->canField($context, $modName, $nameCol, 'read');
        $canReadOwner = $guard->canField($context, $modName, 'owner', 'read');
        $canReadProg = $guard->canField($context, $modName, 'progress', 'read');
        $number = $this->cardEnricher->extractCardNumber(
            $row, (string) ($cardCtx['codeField'] ?? ''), $context, $guard, $modName
        );

        return [
            'id'             => (int) $row['id'],
            'name'           => $canReadName ? (string) ($row[$nameCol] ?? ('#' . $row['id'])) : ('#' . $row['id']),
            'status'         => $status,
            'number'         => $number,
            'priority'       => $prioRaw,
            'priority_label' => $prioMeta['label'],
            'priority_color' => $prioMeta['color'],
            'progress'       => $canReadProg && isset($row['progress']) ? (int) $row['progress'] : null,
            'owner_name'     => $canReadOwner ? (string) ($row['owner_name'] ?? 'None') : 'Restricted',
            'owner_avatar'   => $canReadOwner ? (string) ($row['owner_avatar'] ?? '') : '',
            'due_date'       => $dueDate,
            'is_overdue'     => $isOverdue,
            'summary_badges' => $this->cardEnricher->buildSummaryBadges(
                $row, $cardCtx['summaryFields'], $picklistMap, $cardCtx['relationMap'], $context, $guard, $modName
            ),
        ];
    }

    /** @return list<string> */
    public function resolveClosedStatuses(int $picklistId, string $statusCol): array
    {
        $sem = new SqlPicklistSemanticsRepository($this->pdo, $this->tablePrefix);
        $closed = [];
        foreach ($sem->getOptionsSemanticsById($picklistId, $statusCol) as $val => $meta) {
            if (in_array($meta['stage_category'], ['won', 'lost', 'cancelled'], true)) {
                $closed[] = (string) $val;
            }
        }
        foreach ([$statusCol, 'project_status', 'ticket_status', 'opportunity_status', 'quote_stage'] as $name) {
            $closed = array_merge($closed, $sem->getValuesByCategories($name, ['won', 'lost', 'cancelled']));
        }

        return array_values(array_unique($closed));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function maskRecordFields(array $row, string $module, PermissionContext $ctx, PermissionGuard $guard): array
    {
        $filtered = [];
        foreach ($row as $col => $val) {
            $lower = strtolower((string) $col);
            if (in_array($lower, self::SENSITIVE_CREDENTIAL_COLUMNS, true)) {
                continue;
            }
            if (
                in_array($lower, self::STRUCTURAL_METADATA_COLUMNS, true)
                || $guard->canField($ctx, $module, (string) $col, 'read')
            ) {
                $filtered[$col] = $val;
            }
        }

        return $filtered;
    }
}
