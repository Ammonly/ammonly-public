<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Discovers and hydrates authorized `1:M`, `M:M`, polymorphic, activity, and parent FK entities
 * for the 360° Record Workspace.
 */
final readonly class Relation360RecordQueryHelper
{
    public const array PARENT_FK_MAP = [
        'company_id'     => ['module' => 'companies', 'label' => 'Company', 'icon' => 'bi bi-building'],
        'contact_id'     => ['module' => 'contacts', 'label' => 'Contact', 'icon' => 'bi bi-person'],
        'partner_id'     => ['module' => 'partners', 'label' => 'Partner', 'icon' => 'bi bi-people'],
        'supplier_id'    => ['module' => 'suppliers', 'label' => 'Supplier', 'icon' => 'bi bi-truck'],
        'opportunity_id' => ['module' => 'opportunities', 'label' => 'Opportunity', 'icon' => 'bi bi-bullseye'],
        'project_id'     => ['module' => 'projects', 'label' => 'Project', 'icon' => 'bi bi-kanban'],
        'contract_id'    => ['module' => 'contracts', 'label' => 'Contract', 'icon' => 'bi bi-file-earmark-check'],
    ];

    private Relation360RowProjector $projector;
    private Relation360CatalogLoader $catalog;

    public function __construct(?Relation360RowProjector $projector = null, ?Relation360CatalogLoader $catalog = null)
    {
        $this->projector = $projector ?? new Relation360RowProjector();
        $this->catalog = $catalog ?? new Relation360CatalogLoader();
    }

    /**
     * @param list<string>|null $onlyTargetModules Optional target module filter for single-zone hydration.
     * @return list<array<string, mixed>>
     */
    public function fetchAuthorizedRelations(
        PDO $pdo, string $prefix, string $moduleName, int $recordId,
        PermissionContext $context, PermissionGuard $guard, ?array $onlyTargetModules = null,
    ): array {
        return $this->fetchAuthorizedRelationsWithLimit(
            $pdo, $prefix,
            ['module_name' => $moduleName, 'record_id' => $recordId, 'limit' => 100],
            $context, $guard, $onlyTargetModules
        );
    }

    /**
     * @param array{module_name: string, record_id: int, limit?: int} $reqScope
     * @param list<string>|null                                       $onlyTargetModules
     * @return list<array<string, mixed>>
     */
    public function fetchAuthorizedRelationsWithLimit(
        PDO $pdo, string $prefix, array $reqScope,
        PermissionContext $context, PermissionGuard $guard, ?array $onlyTargetModules = null,
    ): array {
        $moduleName = $reqScope['module_name'];
        $recordId = $reqScope['record_id'];
        $srcModule = $this->catalog->findActiveModuleRow($pdo, $prefix, $moduleName);
        if ($srcModule === null) {
            return [];
        }
        $safeLimit = max(10, min(2000, (int) ($reqScope['limit'] ?? 100)));
        $srcId = (int) ($srcModule['id'] ?? 0);
        $srcType = strtolower(trim((string) ($srcModule['type'] ?? 'crud')));
        $srcTable = $this->catalog->resolvePhysicalTable($pdo, $prefix, $moduleName, $srcModule);
        $canEditParent = $this->canEditParentRecord($pdo, $srcTable, $moduleName, $recordId, $context, $guard);
        $scope = [
            'module_name'     => $moduleName,
            'module_id'       => $srcId,
            'record_id'       => $recordId,
            'module_type'     => $srcType,
            'query_limit'     => $safeLimit,
            'can_edit_parent' => $canEditParent,
        ];
        $seenTargets = [];
        $relations = $this->hydrateAll1mRelations(
            $pdo, $prefix, $scope, $context, $guard, $onlyTargetModules, $seenTargets
        );
        $mmEnv = ['pdo' => $pdo, 'prefix' => $prefix, 'helper' => $this];
        $relations = (new Relation360MmHydrator($this->projector, $this->catalog))->appendAuthorizedMmRelations(
            $mmEnv, $scope, $relations, $seenTargets, $context, $guard, $onlyTargetModules
        );
        $relations = (new Relation360PolymorphicHydrator($this->projector, $this->catalog))
            ->appendInboundPolymorphicRelations(
                $pdo, $prefix, $scope, $relations, $context, $guard, $onlyTargetModules
            );

        return $this->appendActivityModuleRelations(
            $pdo, $prefix, $scope, $relations, $context, $guard, $onlyTargetModules
        );
    }

    /**
     * @param array{module_name: string, module_id: int, record_id: int, module_type: string} $scope
     * @param list<string>|null                                                               $onlyTargets
     * @param array<string, bool>                                                             $seenTargets
     * @return list<array<string, mixed>>
     */
    private function hydrateAll1mRelations(
        PDO $pdo, string $prefix, array $scope,
        PermissionContext $ctx, PermissionGuard $guard, ?array $onlyTargets, array &$seenTargets,
    ): array {
        $relations = [];
        foreach ($this->catalog->load1mDefinitions($pdo, $prefix, $scope['module_id']) as $def) {
            $tName = (string) ($def['target_name'] ?? '');
            $skip = in_array($tName, ['emails', 'comments'], true)
                || ($onlyTargets !== null && !in_array($tName, $onlyTargets, true));
            if ($skip) {
                continue;
            }
            $hydrated = $this->hydrate1mRelation(
                $pdo, $prefix, $scope['module_name'], $scope['record_id'],
                $def + ['_query_limit' => $scope['query_limit'] ?? 100], $ctx, $guard
            );
            if ($hydrated !== null) {
                $seenTargets[$hydrated['target_module'] . ':1m:' . $hydrated['target_field_key']] = true;
                $relations[] = $hydrated;
            }
        }

        return $relations;
    }

    /**
     * @param array{module_name: string, module_id: int, record_id: int, module_type: string} $scope
     * @param list<array<string, mixed>>                                                      $relations
     * @param list<string>|null                                                               $onlyTargets
     * @return list<array<string, mixed>>
     */
    private function appendActivityModuleRelations(
        PDO $pdo, string $prefix, array $scope, array $relations,
        PermissionContext $ctx, PermissionGuard $guard, ?array $onlyTargets,
    ): array {
        $actHydrator = new Relation360ActivityModuleHydrator($this->projector, $this->catalog);
        if ($onlyTargets === null || in_array('emails', $onlyTargets, true)) {
            $emailsRel = $actHydrator->hydrateEmailsRelation($pdo, $prefix, $scope, $ctx, $guard);
            if ($emailsRel !== null) {
                $relations[] = $emailsRel;
            }
        }
        if ($onlyTargets === null || in_array('comments', $onlyTargets, true)) {
            $commentsRel = $actHydrator->hydrateCommentsRelation($pdo, $prefix, $scope, $ctx, $guard, $this);
            if ($commentsRel !== null) {
                $relations[] = $commentsRel;
            }
        }

        return $relations;
    }

    /** @param array<string, mixed> $record @return list<array<string, mixed>> */
    public function resolveParentEntityLinks(
        PDO $pdo, string $prefix, array $record, PermissionContext $context,
        PermissionGuard $guard, string $parentModuleName = '', bool $probeCompanionTable = true,
    ): array {
        $links = [];
        $extraCols = array_values(array_unique([
            'first_name', 'last_name', 'email', 'phone', 'mobile', ...Relation360RowProjector::TITLE_CANDIDATES,
        ]));
        $reader = new RecordSecurityRowReader();
        foreach (self::PARENT_FK_MAP as $fk => $meta) {
            $pid = (int) ($record[$fk] ?? 0);
            $fieldBlocked = $parentModuleName !== '' && !$guard->canField($context, $parentModuleName, $fk, 'read');
            if ($pid <= 0 || $fieldBlocked) {
                continue;
            }
            $spec = ['fk' => $fk, 'pid' => $pid, 'meta' => $meta, 'extra_cols' => $extraCols];
            $link = $this->resolveAuthorizedParentFkLink($pdo, $prefix, $spec, $reader, $context, $guard);
            if ($link !== null) {
                $links[] = $link;
            }
        }

        return (new Relation360PolymorphicHydrator($this->projector, $this->catalog))
            ->appendOutboundPolymorphicParentLinks(
                $pdo, $prefix,
                ['module_name' => $parentModuleName, 'record_id' => (int) ($record['id'] ?? 0),
                    'probe_companion' => $probeCompanionTable],
                $record, $links, $context, $guard
            );
    }

    /**
     * @param array{
     *     fk: string, pid: int, meta: array{module: string, label: string, icon: string}, extra_cols: list<string>
     * } $spec
     * @return array<string, mixed>|null
     */
    private function resolveAuthorizedParentFkLink(
        PDO $pdo, string $prefix, array $spec, RecordSecurityRowReader $reader,
        PermissionContext $context, PermissionGuard $guard,
    ): ?array {
        $meta = $spec['meta'];
        if (!$guard->canView($context, 'module', $meta['module'])) {
            return null;
        }
        $modRow = $this->catalog->findActiveModuleRow($pdo, $prefix, $meta['module']);
        $table = $this->catalog->resolvePhysicalTable($pdo, $prefix, $meta['module'], $modRow);
        $row = $table !== null ? $reader->fetch($pdo, $table, $spec['pid'], $spec['extra_cols']) : null;
        if (
            $row === null
            || ((int) ($row['special_access'] ?? 1) !== 1)
            || !$this->passesHelpdeskCompanyRow($prefix, $meta['module'], $row, $context, $guard)
            || !$guard->canRecord($context, $row + ['module_name' => $meta['module']], 'read')
        ) {
            return null;
        }
        $safeRow = $this->projector->filterReadableColumns($row, $meta['module'], $context, $guard);
        $route = (string) ($modRow['route_url'] ?? ('/' . str_replace('_', '-', $meta['module'])));
        $itemUrl = rtrim($route, '/') . '/' . $spec['pid'];
        $canEdit = $guard->canAction($context, 'edit', $meta['module'])
            && (int) ($row['is_locked'] ?? 0) !== 1
            && $guard->canRecord($context, $row + ['module_name' => $meta['module']], 'edit');

        return [
            'field' => $spec['fk'], 'module' => $meta['module'], 'label' => $meta['label'], 'icon' => $meta['icon'],
            'id' => $spec['pid'], 'title' => $this->projector->extractDisplayTitle($safeRow),
            'url' => $itemUrl, 'email' => (string) ($safeRow['email'] ?? ''),
            'phone' => (string) ($safeRow['phone'] ?? $safeRow['mobile'] ?? ''),
            'can_edit' => $canEdit, 'edit_url' => $canEdit ? ($itemUrl . '/edit') : '',
        ];
    }

    /** @return array<string, mixed>|null */
    public function resolveOwnerSummary(
        PDO $pdo, string $prefix, int $ownerId,
        ?PermissionContext $context = null, ?PermissionGuard $guard = null, string $moduleName = '',
    ): ?array {
        $ownerReadable = $ownerId > 0 && (
            $context === null || $guard === null || $moduleName === ''
            || $guard->canField($context, $moduleName, 'owner', 'read')
        );
        $table = $prefix . 'mod_users_records';
        $userCols = ['first_name', 'last_name', 'username', 'email'];
        $row = ($ownerReadable && SqlTableSchemaHelper::getTableColumns($pdo, $table) !== [])
            ? (new RecordSecurityRowReader())->fetch($pdo, $table, $ownerId, $userCols)
            : null;
        if ($row === null) {
            return null;
        }
        $usersMod = AppTier::tryFromPrefix($prefix)?->isControlPlane() === true ? 'system_users' : 'users';
        $canEmail = $context === null || $guard === null || $guard->canField($context, $usersMod, 'email', 'read');
        $full = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));

        return [
            'id' => $ownerId, 'name' => $full !== '' ? $full : (string) ($row['username'] ?? ('#' . $ownerId)),
            'email' => $canEmail ? (string) ($row['email'] ?? '') : '',
        ];
    }

    /** @param array<string, mixed> $def @return array<string, mixed>|null */
    private function hydrate1mRelation(
        PDO $pdo, string $prefix, string $parentModule, int $recordId,
        array $def, PermissionContext $context, PermissionGuard $guard,
    ): ?array {
        $targetMod = (string) ($def['target_name'] ?? '');
        $fkKey = (string) ($def['target_field_key'] ?? '');
        $isAllowed = $targetMod !== '' && SqlIdentifierValidator::isValid($fkKey)
            && $guard->canView($context, 'module', $targetMod);
        $table = $isAllowed ? $this->catalog->resolvePhysicalTable($pdo, $prefix, $targetMod, $def) : null;
        $cols = $table !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table)) : [];
        $hdFragment = ($table !== null && in_array($fkKey, $cols, true))
            ? $this->buildHelpdeskCompanyFragment($prefix, $targetMod, $cols, $context, $guard) : null;
        if ($table === null || $hdFragment === null) {
            return null;
        }

        $params = array_merge([':pid' => $recordId], $hdFragment[1]);
        $where = $this->build1mWhereClause($parentModule, $targetMod, $fkKey, $recordId, $cols, $params);
        if (in_array('special_access', $cols, true)) {
            $where .= ' AND `special_access` = 1';
        }
        $where .= $hdFragment[0];

        $qLim = max(10, min(2000, (int) ($def['_query_limit'] ?? 100)));
        $orderCol = in_array('start_date', $cols, true) ? 'start_date' : 'id';
        $sel = $this->projector->buildSafeSelectColumns($cols, '', $pdo, $table);
        $sql = "SELECT {$sel} FROM " . SqlIdentifierValidator::quote($table)
            . " WHERE {$where} ORDER BY `{$orderCol}` DESC LIMIT {$qLim}";

        return $this->projector->packageHydratedRelation(
            $def + ['_parent_module' => $parentModule, '_parent_id' => $recordId, '_max_items' => $qLim],
            $targetMod, $fkKey, '1:M', $this->catalog->safeFetch($pdo, $sql, $params), $context, $guard
        );
    }

    /** @param list<string> $cols @param array<string, mixed> $params */
    private function build1mWhereClause(
        string $parentModule, string $targetMod, string $fkKey, int $recordId, array $cols, array &$params
    ): string {
        $clauses = [SqlIdentifierValidator::quote($fkKey) . ' = :pid'];
        if ($parentModule === 'companies' && $fkKey === 'company_id') {
            $companyRoles = ['recipient_company_id' => ':pid_rec', 'payer_company_id' => ':pid_pay'];
            $this->appendOptionalEqualClauses($companyRoles, $recordId, $cols, $clauses, $params);
        }
        if ($targetMod === 'calendar') {
            $polyMap = [
                'related_party_ref' => ':pref_0', 'contact_ref' => ':pref_1',
                'process_ref'       => ':pref_2', 'subprocess_ref' => ':pref_3',
            ];
            $this->appendOptionalEqualClauses($polyMap, $parentModule . ':' . $recordId, $cols, $clauses, $params);
        }

        return count($clauses) > 1 ? '(' . implode(' OR ', $clauses) . ')' : $clauses[0];
    }

    /**
     * @param array<string, string> $columnParamMap
     * @param list<string>          $availableCols
     * @param list<string>          $clauses
     * @param array<string, mixed>  $params
     */
    private function appendOptionalEqualClauses(
        array $columnParamMap, int|string $value, array $availableCols, array &$clauses, array &$params,
    ): void {
        foreach ($columnParamMap as $col => $param) {
            if (in_array($col, $availableCols, true)) {
                $clauses[] = "`{$col}` = {$param}";
                $params[$param] = $value;
            }
        }
    }

    /** @param list<string> $cols @return array{0: string, 1: array<string, mixed>}|null */
    public function buildHelpdeskCompanyFragment(
        string $prefix, string $targetMod, array $cols,
        PermissionContext $context, PermissionGuard $guard, string $aliasPrefix = '',
    ): ?array {
        $isCompanyScoped = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($prefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($prefix));
        if (!$isCompanyScoped || $guard->canView($context, 'all_companies', $targetMod)) {
            return ['', []];
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return null;
        }
        $tCol = CompanyIsolationKeyPolicy::tenantColumn($targetMod, in_array('company_id', $cols, true));
        return $tCol !== null
            ? [" AND {$aliasPrefix}" . SqlIdentifierValidator::quote($tCol) . ' = :_r360_hd_cid',
               [':_r360_hd_cid' => $context->actorCompanyId]]
            : ['', []];
    }

    /** @param array<string, mixed> $row */
    public function passesHelpdeskCompanyRow(
        string $prefix, string $mod, array $row, PermissionContext $context, PermissionGuard $guard,
    ): bool {
        $isCompanyScoped = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($prefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($prefix));
        if (!$isCompanyScoped || $guard->canView($context, 'all_companies', $mod)) {
            return true;
        }

        return $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && CompanyIsolationKeyPolicy::recordBelongsToCompany($mod, $row, $context->actorCompanyId);
    }

    private function canEditParentRecord(
        PDO $pdo, ?string $srcTable, string $mod, int $recordId, PermissionContext $ctx, PermissionGuard $guard,
    ): bool {
        if ($recordId <= 0 || !$guard->canAction($ctx, 'edit', $mod)) {
            return false;
        }
        $row = $srcTable !== null ? (new RecordSecurityRowReader())->fetch($pdo, $srcTable, $recordId) : null;

        return $row === null || (
            (int) ($row['is_locked'] ?? 0) !== 1 && $guard->canRecord($ctx, $row + ['module_name' => $mod], 'edit')
        );
    }
}
