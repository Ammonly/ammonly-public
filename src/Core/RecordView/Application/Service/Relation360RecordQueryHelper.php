<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\{PermissionGuard, Support\HelpdeskTenantKeyPolicy};
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\{Model\AppTier, Service\TierRegistry};
use PDO;

/**
 * Discovers and hydrates authorized `1:M`, `M:M`, and parent FK entities for the 360° Record Workspace.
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

    private const array ENTITY_FK_GUESS = [
        'companies' => 'company_id', 'contacts' => 'contact_id', 'partners' => 'partner_id',
        'opportunities' => 'opportunity_id', 'projects' => 'project_id', 'tickets' => 'ticket_id',
        'products' => 'product_id', 'services' => 'service_id', 'documents' => 'document_id', 'emails' => 'email_id',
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
        $srcModule = $this->catalog->findActiveModuleRow($pdo, $prefix, $moduleName);
        if ($srcModule === null) {
            return [];
        }
        $srcId = (int) ($srcModule['id'] ?? 0);
        $relations = [];
        $seenTargets = [];

        foreach ($this->catalog->load1mDefinitions($pdo, $prefix, $srcId) as $def) {
            $tName = (string) ($def['target_name'] ?? '');
            if ($onlyTargetModules !== null && !in_array($tName, $onlyTargetModules, true)) {
                continue;
            }
            $hydrated = $this->hydrate1mRelation($pdo, $prefix, $moduleName, $recordId, $def, $context, $guard);
            if ($hydrated !== null) {
                $seenTargets[$hydrated['target_module'] . ':1m:' . $hydrated['target_field_key']] = true;
                $relations[] = $hydrated;
            }
        }

        foreach ($this->catalog->loadMmDefinitions($pdo, $prefix, $srcId) as $mmDef) {
            foreach ($this->resolveAllowedMmTargetRows($pdo, $prefix, $mmDef, $onlyTargetModules) as $targetRow) {
                $hydrated = $this->hydrateMmRelation(
                    $pdo, $prefix, $moduleName, $recordId, $mmDef + ['_target_row' => $targetRow], $context, $guard
                );
                if ($hydrated !== null && !isset($seenTargets[$hydrated['target_module'] . ':mm'])) {
                    $seenTargets[$hydrated['target_module'] . ':mm'] = true;
                    $relations[] = $hydrated;
                }
            }
        }

        return (new Relation360PolymorphicHydrator($this->projector, $this->catalog))
            ->appendInboundPolymorphicRelations(
                $pdo, $prefix, ['module_name' => $moduleName, 'module_id' => $srcId, 'record_id' => $recordId],
                $relations, $context, $guard, $onlyTargetModules
            );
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

        $orderCol = in_array('start_date', $cols, true) ? 'start_date' : 'id';
        $sel = $this->projector->buildSafeSelectColumns($cols, '', $pdo, $table);
        $sql = "SELECT {$sel} FROM " . SqlIdentifierValidator::quote($table)
            . " WHERE {$where} ORDER BY `{$orderCol}` DESC LIMIT 100";

        return $this->projector->packageHydratedRelation(
            $def + ['_parent_module' => $parentModule, '_parent_id' => $recordId],
            $targetMod, $fkKey, '1:M', $this->catalog->safeFetch($pdo, $sql, $params), $context, $guard
        );
    }

    /** @param list<string> $cols @param array<string, mixed> $params */
    private function build1mWhereClause(
        string $parentModule, string $targetMod, string $fkKey, int $recordId, array $cols, array &$params
    ): string {
        $where = SqlIdentifierValidator::quote($fkKey) . ' = :pid';
        if ($parentModule === 'companies' && $fkKey === 'company_id') {
            $clauses = [$where];
            foreach (['recipient_company_id' => ':pid_rec', 'payer_company_id' => ':pid_pay'] as $rCol => $rPar) {
                if (in_array($rCol, $cols, true)) {
                    $clauses[] = "`{$rCol}` = {$rPar}";
                    $params[$rPar] = $recordId;
                }
            }
            $where = count($clauses) > 1 ? '(' . implode(' OR ', $clauses) . ')' : $where;
        }
        if ($targetMod === 'calendar' && in_array('related_party_ref', $cols, true)) {
            $where = "({$where} OR `related_party_ref` = :pref)";
            $params[':pref'] = $parentModule . ':' . $recordId;
        }
        return $where;
    }

    /**
     * @param array<string, mixed> $mmDef
     * @param list<string>|null    $onlyTargetModules
     * @return list<array<string, mixed>>
     */
    private function resolveAllowedMmTargetRows(
        PDO $pdo, string $prefix, array $mmDef, ?array $onlyTargetModules
    ): array {
        $targetIds = json_decode((string) ($mmDef['target_module_ids'] ?? '[]'), true);
        $rows = [];
        foreach (is_array($targetIds) ? $targetIds : [] as $rawId) {
            $targetRow = (int) $rawId > 0 ? $this->catalog->findActiveModuleRowById($pdo, $prefix, (int) $rawId) : null;
            $mod = (string) ($targetRow['name'] ?? '');
            if ($targetRow !== null && ($onlyTargetModules === null || in_array($mod, $onlyTargetModules, true))) {
                $rows[] = $targetRow;
            }
        }

        return $rows;
    }

    /** @param array<string, mixed> $mmDef @return array<string, mixed>|null */
    private function hydrateMmRelation(
        PDO $pdo, string $prefix, string $sourceModule, int $recordId,
        array $mmDef, PermissionContext $context, PermissionGuard $guard,
    ): ?array {
        $targetRow = is_array($mmDef['_target_row'] ?? null) ? $mmDef['_target_row'] : null;
        $targetMod = (string) ($targetRow['name'] ?? '');
        $rawPivot = (string) ($mmDef['intermediate_table'] ?? '');
        $pivotTable = TierRegistry::replaceTablePrefix($rawPivot, $prefix);
        $targetTable = ($targetMod !== '' && $guard->canView($context, 'module', $targetMod))
            ? $this->catalog->resolvePhysicalTable($pdo, $prefix, $targetMod, $targetRow) : null;
        $pivotCols = SqlIdentifierValidator::isValid($pivotTable)
            ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $pivotTable)) : [];
        $targetCols = $targetTable !== null
            ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $targetTable)) : [];
        $pivotJoin = $this->buildMmPivotJoinSpec($sourceModule, $targetMod, $recordId, $pivotCols);
        $hdFragment = ($targetTable !== null && $targetCols !== [] && $pivotJoin !== null)
            ? $this->buildHelpdeskCompanyFragment($prefix, $targetMod, $targetCols, $context, $guard, 't.') : null;
        if ($targetTable === null || $hdFragment === null || $pivotJoin === null) {
            return null;
        }
        [$joinCond, $where, $pivotParams] = $pivotJoin;
        $params = array_merge($pivotParams, $hdFragment[1]);
        $sel = $this->projector->buildSafeSelectColumns($targetCols, 't.', $pdo, $targetTable);
        if (in_array('special_access', $targetCols, true)) {
            $where .= ' AND t.`special_access` = 1';
        }
        $where .= $hdFragment[0];
        $sql = "SELECT {$sel} FROM " . SqlIdentifierValidator::quote($targetTable) . ' t '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($pivotTable) . " p ON ({$joinCond}) "
            . "WHERE {$where} ORDER BY t.`id` DESC LIMIT 100";
        $meta = array_merge($mmDef, [
            'target_module_label' => $targetRow['label'] ?? '', 'target_route_url' => $targetRow['route_url'] ?? '',
            'target_icon' => $targetRow['icon_class'] ?? 'bi bi-link-45deg',
        ]);

        return $this->projector->packageHydratedRelation(
            $meta, $targetMod, self::ENTITY_FK_GUESS[$sourceModule] ?? '', 'M:M',
            $this->catalog->safeFetch($pdo, $sql, $params), $context, $guard
        );
    }

    /** @param list<string> $pivotCols @return array{0: string, 1: string, 2: array<string, mixed>}|null */
    private function buildMmPivotJoinSpec(
        string $sourceModule, string $targetMod, int $recordId, array $pivotCols,
    ): ?array {
        $polyCols = ['source_module', 'source_id', 'target_module', 'target_id'];
        if (count(array_intersect($polyCols, $pivotCols)) === 4) {
            $joinCond = '(p.`source_module` = :smod1 AND p.`source_id` = :sid AND p.`target_module` = :tmod1 '
                . 'AND p.`target_id` = t.`id`) OR (p.`target_module` = :smod2 AND p.`target_id` = :sid2 '
                . 'AND p.`source_module` = :tmod2 AND p.`source_id` = t.`id`)';
            return [$joinCond, '1 = 1', [
                ':sid' => $recordId, ':smod1' => $sourceModule, ':tmod1' => $targetMod,
                ':smod2' => $sourceModule, ':sid2' => $recordId, ':tmod2' => $targetMod,
            ]];
        }
        [$srcPivotCol, $tgtPivotCol] = $this->resolveMmColumns($sourceModule, $targetMod, $pivotCols);
        if ($srcPivotCol === null || $tgtPivotCol === null) {
            return null;
        }
        $joinCond = 'p.' . SqlIdentifierValidator::quote($tgtPivotCol) . ' = t.`id`';
        $where = 'p.' . SqlIdentifierValidator::quote($srcPivotCol) . ' = :sid';
        $params = [':sid' => $recordId];
        if (in_array('entity_module', $pivotCols, true) && in_array('entity_id', $pivotCols, true)) {
            $params[':emod'] = $srcPivotCol === 'entity_id' ? $sourceModule : $targetMod;
            $where .= ' AND p.`entity_module` = :emod';
        }
        return [$joinCond, $where, $params];
    }

    /** @param list<string> $pivotCols @return array{0: string|null, 1: string|null} */
    private function resolveMmColumns(string $srcMod, string $tgtMod, array $pivotCols): array
    {
        $srcGuess = self::ENTITY_FK_GUESS[$srcMod] ?? (rtrim($srcMod, 's') . '_id');
        $tgtGuess = self::ENTITY_FK_GUESS[$tgtMod] ?? (rtrim($tgtMod, 's') . '_id');
        $resolved = [null, null];
        if ($srcGuess !== $tgtGuess && in_array($srcGuess, $pivotCols, true) && in_array($tgtGuess, $pivotCols, true)) {
            $resolved = [$srcGuess, $tgtGuess];
        } elseif (in_array('entity_id', $pivotCols, true) && in_array($srcGuess, $pivotCols, true)) {
            $resolved = [$srcGuess, 'entity_id'];
        } elseif (in_array('entity_id', $pivotCols, true) && in_array($tgtGuess, $pivotCols, true)) {
            $resolved = ['entity_id', $tgtGuess];
        } elseif (in_array('source_id', $pivotCols, true) && in_array('target_id', $pivotCols, true)) {
            $resolved = ['source_id', 'target_id'];
        }

        return $resolved;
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
        $tCol = HelpdeskTenantKeyPolicy::tenantColumn($targetMod, in_array('company_id', $cols, true));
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
            && HelpdeskTenantKeyPolicy::recordBelongsToCompany($mod, $row, $context->actorCompanyId);
    }
}
