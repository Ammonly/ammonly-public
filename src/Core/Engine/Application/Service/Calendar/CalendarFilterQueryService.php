<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Calendar;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\CalendarEventsFilterDto;
use App\Core\Engine\Application\Service\CalendarEventFormatter;
use App\Core\Engine\Application\Service\RelatedWorkTimeService;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Applies user-scope (`me`, `team`, `all`, `selected`), activity-type, status,
 * and BOLA-verified `regarding_ref` SQL criteria to calendar event queries.
 */
final readonly class CalendarFilterQueryService
{
    private const array DIRECT_REGARDING_FK_MAP = [
        'companies'      => 'company_id',
        'contacts'       => 'contact_id',
        'partners'       => 'partner_id',
        'contracts'      => 'contract_id',
        'projects'       => 'project_id',
        'project_stages' => 'stage_id',
        'project_tasks'  => 'task_id',
        'tickets'        => 'ticket_id',
        'opportunities'  => 'opportunity_id',
    ];

    private const array POLYMORPHIC_REGARDING_COLS = [
        'organizations',
        'related_party_ref',
        'process_ref',
        'subprocess_ref',
    ];

    public function __construct(
        private CalendarAccessScopeGuard $scopeGuard,
        private RelatedWorkTimeService $workTimeService,
        private CalendarEventFormatter $formatter,
    ) {
    }

    /**
     * Builds additional SQL `WHERE` conditions and bound parameters for calendar event filters,
     * or returns `null` when the requested filter provably yields an empty result set.
     *
     * @param list<string> $existingCols
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    public function buildEventFilterClause(
        PDO $pdo,
        ModuleMetadata $scopedModule,
        string $prefix,
        array $existingCols,
        PermissionContext $context,
        bool $applyOwner,
        CalendarEventsFilterDto $filter,
    ): ?array {
        $alias = $scopedModule->tableAlias !== '' ? $scopedModule->tableAlias : 'cal';
        $where = '1 = 1';
        $params = [];

        $scopeClause = !$filter->isExplicitEmptySelection()
            ? $this->buildUserScopeFragment($pdo, $prefix, $alias, $context, $applyOwner, $filter)
            : null;
        if ($scopeClause === null) {
            return null;
        }
        [$scopeWhere, $scopeParams] = $scopeClause;
        if ($scopeWhere !== '') {
            $where .= ' ' . $scopeWhere;
            $params = array_merge($params, $scopeParams);
        }

        $this->appendCodeListFilter(
            $alias,
            'event_type',
            $existingCols,
            $filter->resolvedEventTypes(),
            'et',
            $where,
            $params
        );
        $this->appendCodeListFilter(
            $alias,
            'status',
            $existingCols,
            $filter->resolvedStatuses(),
            'st',
            $where,
            $params
        );

        $regarding = $filter->resolvedRegardingTarget();
        if ($regarding !== null) {
            $regClause = $this->buildRegardingFragment(
                $pdo,
                $scopedModule,
                $prefix,
                $existingCols,
                $regarding,
                $context
            );
            if ($regClause === null) {
                return null;
            }
            $where .= ' AND (' . $regClause[0] . ')';
            $params = array_merge($params, $regClause[1]);
        }

        return [trim((string) preg_replace('/^1\s*=\s*1(?:\s+AND\s+)?/', '', $where)), $params];
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    private function buildUserScopeFragment(
        PDO $pdo,
        string $prefix,
        string $tableAlias,
        PermissionContext $context,
        bool $applyOwner,
        CalendarEventsFilterDto $filter,
    ): ?array {
        $scope = $filter->resolvedUserScope();
        $where = '';
        $params = [];
        if ($scope === CalendarEventsFilterDto::SCOPE_SELECTED) {
            $selected = $filter->resolvedSelectedUserIds();
            if ($selected === []) {
                return null;
            }
            $this->formatter->applyCalendarOwnerScope($tableAlias, $selected, $where, $params);

            return [$where, $params];
        }
        if (!$applyOwner && $scope === CalendarEventsFilterDto::SCOPE_TEAM) {
            $teamIds = $this->resolveTeamMemberUserIds($pdo, $prefix, $context);
            $this->formatter->applyCalendarOwnerScope($tableAlias, $teamIds, $where, $params);
        } elseif (!$applyOwner && $scope === CalendarEventsFilterDto::SCOPE_ME) {
            $this->formatter->applyCalendarOwnerScope($tableAlias, [(int) $context->actorUserId], $where, $params);
        }

        return [$where, $params];
    }

    /** @return list<int> */
    private function resolveTeamMemberUserIds(PDO $pdo, string $prefix, PermissionContext $context): array
    {
        $actorId = (int) $context->actorUserId;
        $ids = $actorId > 0 ? [$actorId] : [];
        $relTable = "{$prefix}rel_users_structure";
        if (SqlTableSchemaHelper::getTableColumns($pdo, $relTable) !== [] && $actorId > 0) {
            $safeRel = SqlIdentifierValidator::quote($relTable);
            $sql = "SELECT DISTINCT `r2`.`user_id` FROM {$safeRel} `r1` "
                . "INNER JOIN {$safeRel} `r2` ON `r2`.`structure_id` = `r1`.`structure_id` "
                . 'WHERE `r1`.`user_id` = :actor_uid LIMIT 500';
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':actor_uid' => $actorId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $peerId) {
                if ((int) $peerId > 0) {
                    $ids[] = (int) $peerId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<string>         $existingCols
     * @param list<string>         $values
     * @param array<string, mixed> $params
     */
    private function appendCodeListFilter(
        string $tableAlias,
        string $column,
        array $existingCols,
        array $values,
        string $paramTag,
        string &$where,
        array &$params,
    ): void {
        if ($values === [] || ($existingCols !== [] && !in_array($column, $existingCols, true))) {
            return;
        }
        $safeAlias = SqlIdentifierValidator::quote($tableAlias);
        $safeCol = SqlIdentifierValidator::quote($column);
        $placeholders = [];
        foreach ($values as $idx => $val) {
            $ph = ":_cal_{$paramTag}_{$idx}";
            $placeholders[] = $ph;
            $params[$ph] = $val;
        }
        $where .= " AND ({$safeAlias}.{$safeCol} IN (" . implode(', ', $placeholders) . '))';
    }

    /**
     * @param list<string>                                $existingCols
     * @param array{module: string, id: int, ref: string} $regarding
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function buildRegardingFragment(
        PDO $pdo,
        ModuleMetadata $scopedModule,
        string $prefix,
        array $existingCols,
        array $regarding,
        PermissionContext $context,
    ): ?array {
        $canReadParent = $this->scopeGuard->verifyParentRecordReadAccess(
            $pdo,
            $regarding['module'],
            $regarding['id'],
            $context,
            $prefix
        );
        if (!$canReadParent) {
            return null;
        }
        $alias = $scopedModule->tableAlias !== '' ? $scopedModule->tableAlias : 'cal';
        if ($existingCols === []) {
            return $this->workTimeService->buildRelatedParentWhere(
                $pdo,
                $prefix,
                $scopedModule->name,
                $alias,
                $regarding['module'],
                $regarding['id'],
                $regarding['ref']
            );
        }

        $safeAlias = SqlIdentifierValidator::quote($alias);
        $parts = [];
        $params = [];
        $fkCol = self::DIRECT_REGARDING_FK_MAP[$regarding['module']] ?? null;
        if ($fkCol !== null && in_array($fkCol, $existingCols, true)) {
            $parts[] = "{$safeAlias}." . SqlIdentifierValidator::quote($fkCol) . ' = :_cal_reg_id';
            $params[':_cal_reg_id'] = $regarding['id'];
        }
        foreach (self::POLYMORPHIC_REGARDING_COLS as $idx => $polyCol) {
            if (in_array($polyCol, $existingCols, true)) {
                $ph = ':_cal_reg_ref_' . $idx;
                $parts[] = "{$safeAlias}." . SqlIdentifierValidator::quote($polyCol) . " = {$ph}";
                $params[$ph] = $regarding['ref'];
            }
        }

        return $parts !== [] ? [implode(' OR ', $parts), $params] : null;
    }
}
