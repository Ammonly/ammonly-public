<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Hydrates bidirectional `M:M` full-module relations (`p_core_relation_mm_records`) for 360° Record Views
 * without exposing intermediate pivot tables.
 */
final readonly class Relation360MmHydrator
{
    public const array ENTITY_FK_GUESS = [
        'companies' => 'company_id', 'contacts' => 'contact_id', 'partners' => 'partner_id',
        'suppliers' => 'supplier_id', 'opportunities' => 'opportunity_id', 'quotes' => 'quote_id',
        'orders' => 'order_id', 'proforma_invoices' => 'proforma_id', 'invoices' => 'invoice_id',
        'cost_invoices' => 'cost_invoice_id', 'invoice_payments' => 'payment_id', 'contracts' => 'contract_id',
        'projects' => 'project_id', 'project_stages' => 'stage_id', 'project_tasks' => 'task_id',
        'tickets' => 'ticket_id', 'campaigns' => 'campaign_id', 'products' => 'product_id',
        'services' => 'service_id', 'documents' => 'document_id', 'emails' => 'email_id',
    ];

    public function __construct(
        private Relation360RowProjector $projector = new Relation360RowProjector(),
        private Relation360CatalogLoader $catalog = new Relation360CatalogLoader(),
    ) {
    }

    /**
     * @param array{pdo: PDO, prefix: string, helper: Relation360RecordQueryHelper} $env
     * @param array{module_name: string, module_id: int, record_id: int}            $sourceScope
     * @param list<array<string, mixed>>                                            $relations
     * @param array<string, bool>                                                   $seenTargets
     * @param list<string>|null                                                     $onlyTargetModules
     * @return list<array<string, mixed>>
     */
    public function appendAuthorizedMmRelations(
        array $env,
        array $sourceScope,
        array $relations,
        array &$seenTargets,
        PermissionContext $context,
        PermissionGuard $guard,
        ?array $onlyTargetModules = null,
    ): array {
        $pdo = $env['pdo'];
        $prefix = $env['prefix'];
        $srcId = $sourceScope['module_id'];

        foreach ($this->catalog->loadMmDefinitions($pdo, $prefix, $srcId) as $mmDef) {
            foreach ($this->resolveAllowedTargetRows($pdo, $prefix, $mmDef, $onlyTargetModules) as $targetRow) {
                $hydrated = $this->hydrateSingleMmRelation(
                    $env,
                    $sourceScope,
                    $mmDef + ['_target_row' => $targetRow],
                    $context,
                    $guard
                );
                if ($hydrated !== null && !isset($seenTargets[$hydrated['target_module'] . ':mm'])) {
                    $seenTargets[$hydrated['target_module'] . ':mm'] = true;
                    $relations[] = $hydrated;
                }
            }
        }

        return $relations;
    }

    /**
     * @param array<string, mixed> $mmDef
     * @param list<string>|null    $onlyTargetModules
     * @return list<array<string, mixed>>
     */
    private function resolveAllowedTargetRows(
        PDO $pdo,
        string $prefix,
        array $mmDef,
        ?array $onlyTargetModules,
    ): array {
        $targetIds = is_array($mmDef['_peer_module_ids'] ?? null)
            ? $mmDef['_peer_module_ids']
            : json_decode((string) ($mmDef['target_module_ids'] ?? '[]'), true);
        $rows = [];
        foreach (is_array($targetIds) ? $targetIds : [] as $rawId) {
            $targetRow = (int) $rawId > 0 ? $this->catalog->findActiveModuleRowById($pdo, $prefix, (int) $rawId) : null;
            $mod = (string) ($targetRow['name'] ?? '');
            $isActivity = in_array($mod, ['emails', 'webmail', 'comments'], true);
            $isAllowed = $targetRow !== null && !$isActivity
                && ($onlyTargetModules === null || in_array($mod, $onlyTargetModules, true));
            if ($isAllowed) {
                $rows[] = $targetRow;
            }
        }

        return $rows;
    }

    /**
     * @param array{pdo: PDO, prefix: string, helper: Relation360RecordQueryHelper} $env
     * @param array{module_name: string, module_id: int, record_id: int}            $sourceScope
     * @param array<string, mixed>                                                  $mmDef
     * @return array<string, mixed>|null
     */
    private function hydrateSingleMmRelation(
        array $env,
        array $sourceScope,
        array $mmDef,
        PermissionContext $context,
        PermissionGuard $guard,
    ): ?array {
        $pdo = $env['pdo'];
        $prefix = $env['prefix'];
        $sourceModule = $sourceScope['module_name'];
        $recordId = $sourceScope['record_id'];
        $targetRow = is_array($mmDef['_target_row'] ?? null) ? $mmDef['_target_row'] : null;
        $targetMod = (string) ($targetRow['name'] ?? '');
        $pivotTable = TierRegistry::replaceTablePrefix((string) ($mmDef['intermediate_table'] ?? ''), $prefix);
        $targetTable = ($targetMod !== '' && $guard->canView($context, 'module', $targetMod))
            ? $this->catalog->resolvePhysicalTable($pdo, $prefix, $targetMod, $targetRow)
            : null;
        $pivotCols = SqlIdentifierValidator::isValid($pivotTable)
            ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $pivotTable))
            : [];
        $targetCols = $targetTable !== null
            ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $targetTable))
            : [];
        $pivotJoin = $this->buildMmPivotJoinSpec($sourceModule, $targetMod, $recordId, $pivotCols);
        $hdFragment = ($targetTable !== null && $targetCols !== [] && $pivotJoin !== null)
            ? $env['helper']->buildHelpdeskCompanyFragment($prefix, $targetMod, $targetCols, $context, $guard, 't.')
            : null;
        if ($targetTable === null || $hdFragment === null || $pivotJoin === null) {
            return null;
        }

        $qLim = max(10, min(2000, (int) ($sourceScope['query_limit'] ?? 100)));
        [$joinCond, $where, $pivotParams] = $pivotJoin;
        $params = array_merge($pivotParams, $hdFragment[1]);
        $sel = $this->projector->buildSafeSelectColumns($targetCols, 't.', $pdo, $targetTable);
        if (in_array('special_access', $targetCols, true)) {
            $where .= ' AND t.`special_access` = 1';
        }
        $where .= $hdFragment[0];
        $sql = "SELECT {$sel} FROM " . SqlIdentifierValidator::quote($targetTable) . ' t '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($pivotTable) . " p ON ({$joinCond}) "
            . "WHERE {$where} ORDER BY t.`id` DESC LIMIT {$qLim}";
        $meta = array_merge($mmDef, [
            'target_module_label' => $targetRow['label'] ?? '',
            'target_route_url'    => $targetRow['route_url'] ?? '',
            'target_icon'         => $targetRow['icon_class'] ?? 'bi bi-link-45deg',
            '_parent_module'      => $sourceModule,
            '_parent_id'          => $recordId,
            '_can_edit_parent'    => (bool) ($sourceScope['can_edit_parent'] ?? true),
            '_max_items'          => $qLim,
        ]);

        return $this->projector->packageHydratedRelation(
            $meta,
            $targetMod,
            self::ENTITY_FK_GUESS[$sourceModule] ?? '',
            'M:M',
            $this->catalog->safeFetch($pdo, $sql, $params),
            $context,
            $guard
        );
    }

    /** @param list<string> $pivotCols @return array{0: string, 1: string, 2: array<string, mixed>}|null */
    private function buildMmPivotJoinSpec(
        string $sourceModule,
        string $targetMod,
        int $recordId,
        array $pivotCols,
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
}
