<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Discovers and hydrates authorized `1:M`, `M:M`, and parent FK entities for the 360° Record Workspace.
 */
final readonly class Relation360RecordQueryHelper
{
    private const array PARENT_FK_MAP = [
        'company_id'     => ['module' => 'companies', 'label' => 'Company', 'icon' => 'bi bi-building'],
        'contact_id'     => ['module' => 'contacts', 'label' => 'Contact', 'icon' => 'bi bi-person'],
        'partner_id'     => ['module' => 'partners', 'label' => 'Partner', 'icon' => 'bi bi-people'],
        'opportunity_id' => ['module' => 'opportunities', 'label' => 'Opportunity', 'icon' => 'bi bi-bullseye'],
        'project_id'     => ['module' => 'projects', 'label' => 'Project', 'icon' => 'bi bi-kanban'],
        'contract_id'    => ['module' => 'contracts', 'label' => 'Contract', 'icon' => 'bi bi-file-earmark-check'],
    ];

    private const array ENTITY_FK_GUESS = [
        'companies'     => 'company_id',
        'contacts'      => 'contact_id',
        'partners'      => 'partner_id',
        'opportunities' => 'opportunity_id',
        'projects'      => 'project_id',
        'tickets'       => 'ticket_id',
        'products'      => 'product_id',
        'services'      => 'service_id',
        'documents'     => 'document_id',
        'emails'        => 'email_id',
    ];

    private Relation360RowProjector $projector;
    private Relation360CatalogLoader $catalog;

    public function __construct(
        ?Relation360RowProjector $projector = null,
        ?Relation360CatalogLoader $catalog = null,
    ) {
        $this->projector = $projector ?? new Relation360RowProjector();
        $this->catalog = $catalog ?? new Relation360CatalogLoader();
    }

    /** @return list<array<string, mixed>> */
    public function fetchAuthorizedRelations(
        PDO $pdo,
        string $prefix,
        string $moduleName,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $srcModule = $this->catalog->findActiveModuleRow($pdo, $prefix, $moduleName);
        if ($srcModule === null) {
            return [];
        }
        $srcId = (int) ($srcModule['id'] ?? 0);
        $relations = [];
        $seenTargets = [];

        foreach ($this->catalog->load1mDefinitions($pdo, $prefix, $srcId) as $def) {
            $hydrated = $this->hydrate1mRelation($pdo, $prefix, $moduleName, $recordId, $def, $context, $guard);
            if ($hydrated !== null) {
                $seenTargets[$hydrated['target_module'] . ':1m:' . $hydrated['target_field_key']] = true;
                $relations[] = $hydrated;
            }
        }

        foreach ($this->catalog->loadMmDefinitions($pdo, $prefix, $srcId) as $mmDef) {
            $hydrated = $this->hydrateMmRelation($pdo, $prefix, $moduleName, $recordId, $mmDef, $context, $guard);
            if ($hydrated !== null && !isset($seenTargets[$hydrated['target_module'] . ':mm'])) {
                $seenTargets[$hydrated['target_module'] . ':mm'] = true;
                $relations[] = $hydrated;
            }
        }

        return $relations;
    }

    /**
     * @param array<string, mixed> $record
     * @return list<array<string, mixed>>
     */
    public function resolveParentEntityLinks(
        PDO $pdo,
        string $prefix,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $links = [];
        foreach (self::PARENT_FK_MAP as $fk => $meta) {
            $pid = (int) ($record[$fk] ?? 0);
            if ($pid <= 0 || !$guard->canView($context, 'module', $meta['module'])) {
                continue;
            }
            $modRow = $this->catalog->findActiveModuleRow($pdo, $prefix, $meta['module']);
            $table = $this->catalog->resolvePhysicalTable($pdo, $prefix, $meta['module'], $modRow);
            if ($table === null) {
                continue;
            }
            $row = SqlTableSchemaHelper::fetchRecordById($pdo, $table, $pid);
            if (
                $row === null
                || ((int) ($row['special_access'] ?? 1) !== 1)
                || !$this->passesHelpdeskCompanyRow($prefix, $meta['module'], $row, $context, $guard)
                || !$guard->canRecord($context, $row + ['module_name' => $meta['module']], 'read')
            ) {
                continue;
            }
            $route = (string) ($modRow['route_url'] ?? ('/' . str_replace('_', '-', $meta['module'])));
            $links[] = [
                'field'  => $fk,
                'module' => $meta['module'],
                'label'  => $meta['label'],
                'icon'   => $meta['icon'],
                'id'     => $pid,
                'title'  => $this->projector->extractDisplayTitle($row),
                'url'    => rtrim($route, '/') . '/' . $pid,
                'email'  => (string) ($row['email'] ?? ''),
                'phone'  => (string) ($row['phone'] ?? $row['mobile'] ?? ''),
            ];
        }

        return $links;
    }

    /** @return array<string, mixed>|null */
    public function resolveOwnerSummary(PDO $pdo, string $prefix, int $ownerId): ?array
    {
        $table = $prefix . 'mod_users_records';
        if ($ownerId <= 0 || SqlTableSchemaHelper::getTableColumns($pdo, $table) === []) {
            return null;
        }
        $row = SqlTableSchemaHelper::fetchRecordById($pdo, $table, $ownerId);
        if ($row === null) {
            return null;
        }
        $full = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));

        return [
            'id'    => $ownerId,
            'name'  => $full !== '' ? $full : (string) ($row['username'] ?? ('#' . $ownerId)),
            'email' => (string) ($row['email'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $def
     * @return array<string, mixed>|null
     */
    private function hydrate1mRelation(
        PDO $pdo,
        string $prefix,
        string $parentModule,
        int $recordId,
        array $def,
        PermissionContext $context,
        PermissionGuard $guard,
    ): ?array {
        $targetMod = (string) ($def['target_name'] ?? '');
        $fkKey = (string) ($def['target_field_key'] ?? '');
        $isAllowed = $targetMod !== ''
            && SqlIdentifierValidator::isValid($fkKey)
            && $guard->canView($context, 'module', $targetMod);
        $table = $isAllowed ? $this->catalog->resolvePhysicalTable($pdo, $prefix, $targetMod, $def) : null;
        $cols = $table !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table)) : [];
        $hdFragment = ($table !== null && in_array($fkKey, $cols, true))
            ? $this->buildHelpdeskCompanyFragment($prefix, $targetMod, $cols, $context, $guard)
            : null;
        if ($table === null || $hdFragment === null) {
            return null;
        }

        $params = array_merge([':pid' => $recordId], $hdFragment[1]);
        $where = SqlIdentifierValidator::quote($fkKey) . ' = :pid';
        if ($targetMod === 'calendar' && in_array('related_party_ref', $cols, true)) {
            $where = '(' . $where . ' OR `related_party_ref` = :pref)';
            $params[':pref'] = $parentModule . ':' . $recordId;
        }
        if (in_array('special_access', $cols, true)) {
            $where .= ' AND `special_access` = 1';
        }
        $where .= $hdFragment[0];

        $orderCol = in_array('start_date', $cols, true) ? 'start_date' : 'id';
        $sel = $this->projector->buildSafeSelectColumns($cols);
        $sql = "SELECT {$sel} FROM " . SqlIdentifierValidator::quote($table)
            . " WHERE {$where} ORDER BY `{$orderCol}` DESC LIMIT 40";

        return $this->projector->packageHydratedRelation(
            $def,
            $targetMod,
            $fkKey,
            '1:M',
            $this->catalog->safeFetch($pdo, $sql, $params),
            $context,
            $guard
        );
    }

    /**
     * @param array<string, mixed> $mmDef
     * @return array<string, mixed>|null
     */
    private function hydrateMmRelation(
        PDO $pdo,
        string $prefix,
        string $sourceModule,
        int $recordId,
        array $mmDef,
        PermissionContext $context,
        PermissionGuard $guard,
    ): ?array {
        $targetIds = json_decode((string) ($mmDef['target_module_ids'] ?? '[]'), true);
        $targetModId = is_array($targetIds) && isset($targetIds[0]) ? (int) $targetIds[0] : 0;
        $targetRow = $targetModId > 0 ? $this->catalog->findActiveModuleRowById($pdo, $prefix, $targetModId) : null;
        $targetMod = (string) ($targetRow['name'] ?? '');
        $rawPivot = (string) ($mmDef['intermediate_table'] ?? '');
        $pivotTable = (string) preg_replace('/^[phcs]_/', $prefix, $rawPivot);
        $targetTable = ($targetMod !== '' && $guard->canView($context, 'module', $targetMod))
            ? $this->catalog->resolvePhysicalTable($pdo, $prefix, $targetMod, $targetRow)
            : null;
        $pivotCols = SqlIdentifierValidator::isValid($pivotTable)
            ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $pivotTable))
            : [];
        $targetCols = $targetTable !== null
            ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $targetTable))
            : [];
        [$srcPivotCol, $tgtPivotCol] = $this->resolveMmColumns($sourceModule, $targetMod, $pivotCols);
        $hdFragment = ($targetTable !== null && $targetCols !== [] && $srcPivotCol !== null && $tgtPivotCol !== null)
            ? $this->buildHelpdeskCompanyFragment($prefix, $targetMod, $targetCols, $context, $guard, 't.')
            : null;
        if ($targetTable === null || $srcPivotCol === null || $tgtPivotCol === null || $hdFragment === null) {
            return null;
        }

        $params = array_merge([':sid' => $recordId], $hdFragment[1]);
        $where = 'p.' . SqlIdentifierValidator::quote($srcPivotCol) . ' = :sid';
        if (in_array('special_access', $targetCols, true)) {
            $where .= ' AND t.`special_access` = 1';
        }
        $where .= $hdFragment[0];

        $sel = $this->projector->buildSafeSelectColumns($targetCols, 't.');
        $sql = "SELECT {$sel} FROM " . SqlIdentifierValidator::quote($targetTable) . ' t '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($pivotTable) . ' p ON p.'
            . SqlIdentifierValidator::quote($tgtPivotCol) . ' = t.`id` '
            . "WHERE {$where} ORDER BY t.`id` DESC LIMIT 40";

        $meta = array_merge($mmDef, [
            'target_route_url' => $targetRow['route_url'] ?? '',
            'target_icon'      => $targetRow['icon_class'] ?? 'bi bi-link-45deg',
        ]);

        return $this->projector->packageHydratedRelation(
            $meta,
            $targetMod,
            '',
            'M:M',
            $this->catalog->safeFetch($pdo, $sql, $params),
            $context,
            $guard
        );
    }

    /** @param list<string> $pivotCols @return array{0: string|null, 1: string|null} */
    private function resolveMmColumns(string $srcMod, string $tgtMod, array $pivotCols): array
    {
        $srcGuess = self::ENTITY_FK_GUESS[$srcMod] ?? (rtrim($srcMod, 's') . '_id');
        $tgtGuess = self::ENTITY_FK_GUESS[$tgtMod] ?? (rtrim($tgtMod, 's') . '_id');
        if (in_array($srcGuess, $pivotCols, true) && in_array($tgtGuess, $pivotCols, true) && $srcGuess !== $tgtGuess) {
            return [$srcGuess, $tgtGuess];
        }
        if (in_array('source_id', $pivotCols, true) && in_array('target_id', $pivotCols, true)) {
            return ['source_id', 'target_id'];
        }

        return [null, null];
    }

    /**
     * @param list<string> $cols
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function buildHelpdeskCompanyFragment(
        string $prefix,
        string $targetMod,
        array $cols,
        PermissionContext $context,
        PermissionGuard $guard,
        string $aliasPrefix = '',
    ): ?array {
        if (
            ($prefix !== 'h_' && $context->actorTierId !== AppTier::Helpdesk->tierId())
            || $guard->canView($context, 'all_companies', $targetMod)
        ) {
            return ['', []];
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return null;
        }
        $cidParam = ':_r360_hd_cid';

        return in_array('company_id', $cols, true)
            ? [" AND {$aliasPrefix}`company_id` = {$cidParam}", [$cidParam => $context->actorCompanyId]]
            : ['', []];
    }

    /** @param array<string, mixed> $row */
    private function passesHelpdeskCompanyRow(
        string $prefix,
        string $mod,
        array $row,
        PermissionContext $context,
        PermissionGuard $guard,
    ): bool {
        if (
            ($prefix !== 'h_' && $context->actorTierId !== AppTier::Helpdesk->tierId())
            || $guard->canView($context, 'all_companies', $mod)
            || !array_key_exists('company_id', $row)
        ) {
            return true;
        }

        return $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && (int) $row['company_id'] === $context->actorCompanyId;
    }
}
