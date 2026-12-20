<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Calendar;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\GridRequest;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Enforces tier-prefix boundaries, parent-record BOLA, and Helpdesk company isolation for calendar/work-time queries.
 */
final readonly class CalendarAccessScopeGuard
{
    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private PermissionGuard $guard,
    ) {
    }

    public function resolveTierPrefixForContext(
        PermissionContext $context,
        ?string $tableHint,
        string $moduleName
    ): string {
        $hintPrefix = $tableHint !== null ? TierRegistry::extractTablePrefix($tableHint) : null;
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier === null) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        if ($actorTier->isControlPlane()) {
            return $hintPrefix ?? $actorTier->prefix();
        }
        if ($hintPrefix !== null && $hintPrefix !== $actorTier->prefix()) {
            throw new PermissionDeniedException(sprintf(
                'Cross-tier table access "%s" is forbidden for "%s" tier actors.',
                (string) $tableHint,
                $actorTier->value
            ));
        }

        return $actorTier->prefix();
    }

    public function verifyParentRecordReadAccess(
        PDO $pdo,
        string $moduleName,
        int $id,
        PermissionContext $context,
        string $activePrefix
    ): bool {
        $parentMeta = $this->findOptionalModule($moduleName);
        if ($parentMeta === null) {
            return $this->assertFallbackParentAccess($moduleName, $id, $context, true);
        }
        $this->guard->assertReadAccess($parentMeta, $context);
        $this->resolveTierPrefixForContext($context, $parentMeta->tableName, $moduleName);
        $hasSchema = $parentMeta->tableName !== ''
            && SqlTableSchemaHelper::getTableColumns($pdo, $parentMeta->tableName) !== [];
        if (!$hasSchema) {
            return $this->assertFallbackParentAccess($moduleName, $id, $context, false);
        }

        return $this->verifyLoadedParentRow($pdo, $parentMeta->tableName, $moduleName, $id, $context, $activePrefix);
    }

    private function assertFallbackParentAccess(
        string $moduleName,
        int $id,
        PermissionContext $context,
        bool $checkModuleView
    ): bool {
        $canView = !$checkModuleView || $this->guard->canView($context, 'module', $moduleName);
        $canRecord = $this->guard->canRecord(
            $context,
            ['id' => $id, 'owner' => -1, 'module_name' => $moduleName],
            'read'
        );
        if (!$canView || !$canRecord) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }

        return true;
    }

    private function verifyLoadedParentRow(
        PDO $pdo,
        string $tableName,
        string $moduleName,
        int $id,
        PermissionContext $context,
        string $activePrefix
    ): bool {
        $row = (new RecordSecurityRowReader())->fetch($pdo, $tableName, $id);
        if ($row === null) {
            return false;
        }
        if (
            isset($row['special_access'])
            && (int) $row['special_access'] !== 1
            && !$this->guard->canView($context, 'hidden_record', $moduleName)
        ) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        $this->assertHelpdeskRowCompanyScope($row, $moduleName, $context, $activePrefix);
        if (!$this->guard->canRecord($context, $row + ['module_name' => $moduleName], 'read')) {
            throw PermissionDeniedException::ownerRequired($moduleName, (int) ($row['owner'] ?? 0));
        }

        return true;
    }

    /** @param array<string, mixed> $row */
    public function assertHelpdeskRowCompanyScope(
        array $row,
        string $moduleName,
        PermissionContext $context,
        string $activePrefix
    ): void {
        $hasCompanyIsolation = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($activePrefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($activePrefix));
        if (
            !$hasCompanyIsolation
            || $this->guard->canView($context, 'all_companies', $moduleName)
            || !array_key_exists('company_id', $row)
        ) {
            return;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        if ((int) $row['company_id'] !== $context->actorCompanyId) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
    }

    /** @param array<string, mixed> $params */
    public function appendHelpdeskCompanyClause(
        PDO $pdo,
        string $table,
        string $alias,
        string $moduleName,
        PermissionContext $context,
        string &$whereClause,
        array &$params,
    ): bool {
        $tablePrefix = $this->extractIsolationTablePrefix($table);
        $hasCompanyIsolation = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($tablePrefix !== null && TierAccessPolicy::hasCompanyIsolationForPrefix($tablePrefix));
        if (!$hasCompanyIsolation || $this->guard->canView($context, 'all_companies', $moduleName)) {
            return true;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return false;
        }
        if (SqlTableSchemaHelper::hasColumn($pdo, $table, 'company_id')) {
            $cond = SqlIdentifierValidator::quote($alias) . '.`company_id` = :_rel_hd_cid';
            $whereClause = $whereClause !== '' ? "({$whereClause}) AND ({$cond})" : $cond;
            $params[':_rel_hd_cid'] = $context->actorCompanyId;
        }

        return true;
    }

    /**
     * Resolves physical start/end date & time columns for a calendar-enabled module.
     *
     * @param list<string> $existingCols
     * @return array{start_col: string, end_col: string, start_time_col: string|null, end_time_col: string|null}
     */
    public function resolveCalendarColumnMap(ModuleMetadata $module, array $existingCols): array
    {
        $configured = $this->resolveConfiguredCalendarColumns($module, $existingCols);
        if ($configured !== null) {
            return $configured;
        }
        if ($existingCols === [] || in_array('start_date', $existingCols, true)) {
            $endCol = ($existingCols === [] || in_array('end_date', $existingCols, true)) ? 'end_date' : 'start_date';
            return [
                'start_col' => 'start_date', 'end_col' => $endCol,
                'start_time_col' => null, 'end_time_col' => null,
            ];
        }

        return $this->resolveFallbackCalendarColumns($existingCols);
    }

    /**
     * @param list<string> $existingCols
     * @return array{start_col: string, end_col: string, start_time_col: string|null, end_time_col: string|null}|null
     */
    private function resolveConfiguredCalendarColumns(ModuleMetadata $module, array $existingCols): ?array
    {
        $cfgStart = trim((string) ($module->calendarConfig['start_column'] ?? ''));
        $cfgEnd = trim((string) ($module->calendarConfig['end_column'] ?? ''));
        $validStart = $cfgStart !== ''
            && SqlIdentifierValidator::isValid($cfgStart)
            && ($existingCols === [] || in_array($cfgStart, $existingCols, true));
        if (!$validStart) {
            return null;
        }
        $validEnd = $cfgEnd !== ''
            && SqlIdentifierValidator::isValid($cfgEnd)
            && ($existingCols === [] || in_array($cfgEnd, $existingCols, true));

        return [
            'start_col'      => $cfgStart,
            'end_col'        => $validEnd ? $cfgEnd : $cfgStart,
            'start_time_col' => in_array('time_start', $existingCols, true) ? 'time_start' : null,
            'end_time_col'   => in_array('time_end', $existingCols, true) ? 'time_end' : null,
        ];
    }

    /**
     * @param list<string> $existingCols
     * @return array{start_col: string, end_col: string, start_time_col: string|null, end_time_col: string|null}
     */
    private function resolveFallbackCalendarColumns(array $existingCols): array
    {
        if (in_array('date_start', $existingCols, true)) {
            $endCol = 'date_start';
            if (in_array('due_date', $existingCols, true)) {
                $endCol = 'due_date';
            } elseif (in_array('end_date', $existingCols, true)) {
                $endCol = 'end_date';
            }
            return [
                'start_col'      => 'date_start',
                'end_col'        => $endCol,
                'start_time_col' => in_array('time_start', $existingCols, true) ? 'time_start' : null,
                'end_time_col'   => in_array('time_end', $existingCols, true) ? 'time_end' : null,
            ];
        }
        foreach (['event_date', 'scheduled_at', 'created_at'] as $candidate) {
            if (in_array($candidate, $existingCols, true)) {
                return [
                    'start_col' => $candidate, 'end_col' => $candidate,
                    'start_time_col' => null, 'end_time_col' => null,
                ];
            }
        }

        return [
            'start_col' => 'start_date', 'end_col' => 'end_date',
            'start_time_col' => null, 'end_time_col' => null,
        ];
    }

    /** @param list<string> $existingCols */
    public function buildCalendarSelectColumns(
        string $safeAlias,
        array $existingCols,
        ?PDO $pdo = null,
        ?string $tableName = null,
    ): string {
        $base = [
            'id', 'subject', 'start_date', 'end_date', 'is_all_day', 'location',
            'meeting_url', 'event_type', 'status', 'color', 'company_id', 'contact_id',
            'priority', 'description', 'owner',
        ];
        $optional = [
            'title', 'name', 'date_start', 'time_start', 'due_date', 'time_end',
            'activitytype', 'activitystatus', 'allday', ...RecordSecurityRowReader::SECURITY_COLUMNS,
        ];
        if ($existingCols === []) {
            return implode(', ', array_map(static fn(string $c): string => "{$safeAlias}.`{$c}`", $base));
        }

        $coExpr = ($pdo !== null && $tableName !== null && $tableName !== '')
            ? (new CoOwnerSnapshotColumn())->expressionForTable($pdo, $tableName, $safeAlias)
            : null;
        $expressions = [];
        $seen = [];
        foreach ([...$base, ...$optional] as $col) {
            if (isset($seen[$col])) {
                continue;
            }
            $seen[$col] = true;
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coExpr !== null) {
                $expressions[] = $coExpr;
            } elseif (in_array($col, $existingCols, true)) {
                $expressions[] = "{$safeAlias}." . SqlIdentifierValidator::quote($col);
            }
        }

        return $expressions !== [] ? implode(', ', $expressions) : "{$safeAlias}.`id`";
    }

    public function findOptionalModule(string $moduleName): ?ModuleMetadata
    {
        try {
            return $this->metadata->findModule($moduleName);
        } catch (ModuleNotFoundException) {
            return null;
        }
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: string} */
    public function buildMandatoryCalendarWhere(
        PDO $pdo,
        ModuleMetadata $scopedModule,
        PermissionContext $context,
        bool $applyOwner,
        ?int $filterId
    ): array {
        $fields = $this->metadata->findFields($scopedModule->id);
        $filter = $filterId !== null
            ? $this->metadata->findFilter($scopedModule->id, $filterId)
            : new FilterMetadata(
                id: 0,
                moduleId: $scopedModule->id,
                name: 'default',
                label: '',
                visibleFields: [],
                scope: 'public'
            );
        $resolvedLabel = $filter->label !== '' ? $filter->label : $filter->name;
        $filterName = $filterId !== null ? $resolvedLabel : '';

        $filterBuilder = new UniversalFilterClauseBuilder(null, null, null, $pdo, $this->guard);
        [$rawWhere, $params] = $filterBuilder->buildWhere(
            $scopedModule,
            $fields,
            $filter,
            new GridRequest(),
            $context,
            $applyOwner
        );
        $cleanWhere = trim((string) preg_replace('/^\s*WHERE\s+/i', '', $rawWhere));

        return $this->applyCompanyIsolationWhere($pdo, $scopedModule, $context, $cleanWhere, $params, $filterName);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function applyCompanyIsolationWhere(
        PDO $pdo,
        ModuleMetadata $scopedModule,
        PermissionContext $context,
        string $cleanWhere,
        array $params,
        string $filterName
    ): array {
        $tablePrefix = $this->extractIsolationTablePrefix($scopedModule->tableName);
        $isCompanyScoped = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($tablePrefix !== null && TierAccessPolicy::hasCompanyIsolationForPrefix($tablePrefix));
        if (!$isCompanyScoped || $this->guard->canView($context, 'all_companies', $scopedModule->name)) {
            return [$cleanWhere, $params, $filterName];
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return ['1 = 0', $params, $filterName];
        }
        if (
            !str_contains($cleanWhere, 'company_id')
            && SqlTableSchemaHelper::hasColumn($pdo, $scopedModule->tableName, 'company_id')
        ) {
            $hdClause = SqlIdentifierValidator::quote($scopedModule->tableAlias) . '.`company_id` = :_cal_hd_cid';
            $cleanWhere = $cleanWhere !== '' ? "({$cleanWhere}) AND ({$hdClause})" : $hdClause;
            $params[':_cal_hd_cid'] = $context->actorCompanyId;
        }

        return [$cleanWhere, $params, $filterName];
    }

    private function extractIsolationTablePrefix(string $tableName): ?string
    {
        $registered = TierRegistry::extractTablePrefix($tableName);
        if ($registered !== null) {
            return $registered;
        }

        return preg_match('/^([a-z0-9]{1,8}_)(?:mod|core|rel)_/i', trim($tableName), $m) === 1
            ? strtolower($m[1])
            : null;
    }
}
