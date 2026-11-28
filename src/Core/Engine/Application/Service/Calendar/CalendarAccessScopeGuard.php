<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Calendar;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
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
        $hintPrefix = ($tableHint !== null && preg_match('/^([phcs]_)/', $tableHint, $m) === 1) ? $m[1] : null;
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier === null) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        if ($actorTier->isPanel()) {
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
        $row = SqlTableSchemaHelper::fetchRecordById($pdo, $tableName, $id);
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
        if (
            ($activePrefix !== 'h_' && $context->actorTierId !== AppTier::Helpdesk->tierId())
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
        if (
            (!str_starts_with($table, 'h_') && $context->actorTierId !== AppTier::Helpdesk->tierId())
            || $this->guard->canView($context, 'all_companies', $moduleName)
        ) {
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

    /** @param list<string> $existingCols */
    public function buildCalendarSelectColumns(string $safeAlias, array $existingCols): string
    {
        $base = [
            'id', 'subject', 'start_date', 'end_date', 'is_all_day', 'location',
            'meeting_url', 'event_type', 'status', 'color', 'company_id', 'contact_id',
            'priority', 'description', 'owner',
        ];
        $optional = ['owner_type', 'co_owners', 'shared_with', 'special_access'];
        $selected = $base;
        if ($existingCols !== []) {
            foreach ($optional as $opt) {
                if (in_array($opt, $existingCols, true)) {
                    $selected[] = $opt;
                }
            }
        }

        return implode(', ', array_map(static fn(string $c): string => "{$safeAlias}.`{$c}`", $selected));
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

        if (
            ($context->actorTierId === AppTier::Helpdesk->tierId() || str_starts_with($scopedModule->tableName, 'h_'))
            && !$this->guard->canView($context, 'all_companies', $scopedModule->name)
        ) {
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
        }

        return [$cleanWhere, $params, $filterName];
    }
}
