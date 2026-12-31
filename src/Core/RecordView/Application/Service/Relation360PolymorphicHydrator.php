<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PolymorphicRelationManager;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordView\Application\Service\Support\Relation360BatchExistenceProber;
use PDO;

/**
 * Hydrates inbound per-module `{records_table}_relations` sources and outbound UIType 7008 parent chips
 * for the 360° Record Workspace with full CBAC, BOLA (`canRecord`), and Helpdesk `company_id` isolation.
 */
final readonly class Relation360PolymorphicHydrator
{
    private const array POLYMORPHIC_PARENT_KEYS = [
        'related_party_ref', 'contact_ref', 'process_ref', 'subprocess_ref',
        'relation_ref', 'catalog_item_ref', 'sales_document_ref',
    ];

    public function __construct(
        private Relation360RowProjector $projector = new Relation360RowProjector(),
        private Relation360CatalogLoader $catalog = new Relation360CatalogLoader(),
    ) {
    }

    /** @param array<string, mixed> $targetScope @param list<array<string, mixed>> $existingRelations */
    public function appendInboundPolymorphicRelations(
        PDO $pdo, string $prefix, array $targetScope, array $existingRelations,
        PermissionContext $context, PermissionGuard $guard, ?array $onlyTargetModules = null,
    ): array {
        $targetModuleId = $targetScope['module_id'];
        $targetRecordId = $targetScope['record_id'];
        if ($targetModuleId <= 0 || $targetRecordId <= 0) {
            return $existingRelations;
        }
        $sources = (new PolymorphicRelationManager($prefix))->discoverPolymorphicSourcesTargeting(
            $pdo, $targetScope['module_name'], $onlyTargetModules, $prefix
        );
        if ($sources === []) {
            return $existingRelations;
        }

        $byTargetMod = [];
        foreach ($existingRelations as $idx => $rel) {
            $tMod = (string) ($rel['target_module'] ?? '');
            if ($tMod !== '') {
                $byTargetMod[$tMod] = $idx;
            }
        }

        [$eligible, $probes] = $this->collectAuthorizedInboundSources(
            $sources, $targetModuleId, $targetRecordId, $context, $guard
        );
        $nonEmpty = Relation360BatchExistenceProber::probeNonEmptyIndices($pdo, $this->catalog, $probes);
        $helper = new Relation360RecordQueryHelper($this->projector, $this->catalog);
        $qLim = max(10, min(2000, (int) ($targetScope['query_limit'] ?? 100)));
        foreach ($eligible as $idx => $srcSpec) {
            $srcMod = (string) $srcSpec['name'];
            $hasRows = $nonEmpty[$idx] ?? true;
            if (!$hasRows && isset($byTargetMod[$srcMod])) {
                continue;
            }
            $specWithFlag = $srcSpec + ['_fetch_rows' => $hasRows];
            $hydrated = $this->hydrateInboundSource(
                $pdo, $prefix, $specWithFlag, $targetScope, $context, $guard, $helper
            );
            if ($hydrated !== null) {
                $this->appendOrMergeInboundRelation($existingRelations, $byTargetMod, $srcMod, $hydrated, $qLim);
            }
        }

        return $existingRelations;
    }

    /** @param array<string, mixed> $currentScope @param array<string, mixed> $record */
    public function appendOutboundPolymorphicParentLinks(
        PDO $pdo, string $prefix, array $currentScope, array $record,
        array $existingLinks, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $seen = [];
        foreach ($existingLinks as $lnk) {
            $seen[((string) ($lnk['module'] ?? '')) . ':' . ((int) ($lnk['id'] ?? 0))] = true;
        }
        $pairs = ($currentScope['probe_companion'] ?? true)
            ? $this->collectOutboundPolymorphicPairs(
                $pdo, $prefix, $currentScope['module_name'], $currentScope['record_id'], $record
            )
            : $this->extractInlinePolymorphicPairs($record);
        if ($pairs === []) {
            return $existingLinks;
        }
        $helper = new Relation360RecordQueryHelper($this->projector, $this->catalog);
        foreach ($pairs as $fieldKey => [$targetMod, $targetId]) {
            if ($targetId <= 0 || isset($seen[$targetMod . ':' . $targetId])) {
                continue;
            }
            $chip = $this->resolveSingleOutboundParentChip(
                $pdo, $prefix, ['source_module' => $currentScope['module_name'], 'field' => $fieldKey],
                ['module' => $targetMod, 'id' => $targetId], $context, $guard, $helper
            );
            if ($chip !== null) {
                $seen[$targetMod . ':' . $targetId] = true;
                $existingLinks[] = $chip;
            }
        }

        return $existingLinks;
    }

    /** @param array{source_module: string, field: string} $fieldScope @param array{module: string, id: int} $target */
    private function resolveSingleOutboundParentChip(
        PDO $pdo, string $prefix, array $fieldScope, array $target,
        PermissionContext $context, PermissionGuard $guard, Relation360RecordQueryHelper $helper,
    ): ?array {
        $srcMod = $fieldScope['source_module'];
        $fieldKey = $fieldScope['field'];
        $targetMod = $target['module'];
        $targetId = $target['id'];
        if (($srcMod !== '' && !$guard->canField($context, $srcMod, $fieldKey, 'read'))
            || !$guard->canView($context, 'module', $targetMod)) {
            return null;
        }
        $extraCols = array_values(array_unique([
            'first_name', 'last_name', 'email', 'phone', 'mobile', ...Relation360RowProjector::TITLE_CANDIDATES,
        ]));
        $modRow = $this->catalog->findActiveModuleRow($pdo, $prefix, $targetMod);
        $table = $this->catalog->resolvePhysicalTable($pdo, $prefix, $targetMod, $modRow);
        $row = $table !== null ? (new RecordSecurityRowReader())->fetch($pdo, $table, $targetId, $extraCols) : null;
        $authorized = $row !== null
            && ((int) ($row['special_access'] ?? 1) === 1)
            && $helper->passesHelpdeskCompanyRow($prefix, $targetMod, $row, $context, $guard)
            && $guard->canRecord($context, $row + ['module_name' => $targetMod], 'read');
        if (!$authorized) {
            return null;
        }
        $safeRow = $this->projector->filterReadableColumns($row, $targetMod, $context, $guard);
        $route = (string) ($modRow['route_url'] ?? ('/' . str_replace('_', '-', $targetMod)));
        $itemUrl = rtrim($route, '/') . '/' . $targetId;
        $canEdit = $guard->canAction($context, 'edit', $targetMod)
            && (int) ($row['is_locked'] ?? 0) !== 1
            && $guard->canRecord($context, $row + ['module_name' => $targetMod], 'edit');

        return [
            'field' => $fieldKey, 'module' => $targetMod, 'id' => $targetId,
            'label' => (string) ($modRow['label'] ?? ucfirst(str_replace('_', ' ', $targetMod))),
            'icon' => (string) ($modRow['icon_class'] ?? 'bi bi-link-45deg'),
            'title' => $this->projector->extractDisplayTitle($safeRow), 'url' => $itemUrl,
            'email' => (string) ($safeRow['email'] ?? ''),
            'phone' => (string) ($safeRow['phone'] ?? $safeRow['mobile'] ?? ''),
            'can_edit' => $canEdit, 'edit_url' => $canEdit ? ($itemUrl . '/edit') : '',
        ];
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @return array{
     *     0: array<int, array<string, mixed>>,
     *     1: array<int, array{sql_from_where: string, params: array<string, mixed>}>
     * }
     */
    private function collectAuthorizedInboundSources(
        array $sources, int $targetModId, int $targetRecId, PermissionContext $ctx, PermissionGuard $guard,
    ): array {
        $eligible = [];
        $probes = [];
        foreach ($sources as $srcSpec) {
            $srcMod = (string) ($srcSpec['name'] ?? '');
            if ($srcMod === '' || $srcMod === 'emails' || !$guard->canView($ctx, 'module', $srcMod)) {
                continue;
            }
            $idx = count($eligible);
            $eligible[$idx] = $srcSpec;
            $probes[$idx] = [
                'sql_from_where' => SqlIdentifierValidator::quote((string) ($srcSpec['relations_table'] ?? ''))
                    . ' rel WHERE rel.`target_module_id` = :tmod AND rel.`target_record_id` = :trid',
                'params'         => [':tmod' => $targetModId, ':trid' => $targetRecId],
            ];
        }

        return [$eligible, $probes];
    }

    /**
     * @param list<array<string, mixed>> $existingRelations
     * @param array<string, int>         $byTargetMod
     * @param array<string, mixed>       $hydrated
     */
    private function appendOrMergeInboundRelation(
        array &$existingRelations, array &$byTargetMod, string $srcMod, array $hydrated, int $qLim,
    ): void {
        if (isset($byTargetMod[$srcMod])) {
            $eIdx = $byTargetMod[$srcMod];
            $existingRelations[$eIdx] = $this->mergeRelationItems($existingRelations[$eIdx], $hydrated, $qLim);
        } else {
            $byTargetMod[$srcMod] = count($existingRelations);
            $existingRelations[] = $hydrated;
        }
    }

    /**
     * @param array<string, mixed>                                       $srcSpec
     * @param array{module_name: string, module_id: int, record_id: int} $targetScope
     * @return array<string, mixed>|null
     */
    private function hydrateInboundSource(
        PDO $pdo,
        string $prefix,
        array $srcSpec,
        array $targetScope,
        PermissionContext $context,
        PermissionGuard $guard,
        Relation360RecordQueryHelper $helper,
    ): ?array {
        $srcMod = (string) $srcSpec['name'];
        $srcTable = (string) $srcSpec['table'];
        $relTable = (string) $srcSpec['relations_table'];
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $srcTable));
        $hdFragment = $cols === []
            ? null
            : $helper->buildHelpdeskCompanyFragment($prefix, $srcMod, $cols, $context, $guard, 't.');
        if ($hdFragment === null) {
            return null;
        }

        $qLim = max(10, min(2000, (int) ($targetScope['query_limit'] ?? 100)));
        $rows = [];
        if ((bool) ($srcSpec['_fetch_rows'] ?? true)) {
            $params = array_merge(
                [':tmod' => $targetScope['module_id'], ':trid' => $targetScope['record_id']],
                $hdFragment[1]
            );
            $where = 'rel.`target_module_id` = :tmod AND rel.`target_record_id` = :trid';
            if (in_array('special_access', $cols, true)) {
                $where .= ' AND t.`special_access` = 1';
            }
            $where .= $hdFragment[0];
            $orderCol = in_array('start_date', $cols, true) ? 'start_date' : 'id';
            $sel = $this->projector->buildSafeSelectColumns($cols, 't.', $pdo, $srcTable);
            $sql = "SELECT DISTINCT {$sel} FROM " . SqlIdentifierValidator::quote($srcTable) . ' t '
                . 'INNER JOIN ' . SqlIdentifierValidator::quote($relTable) . ' rel ON rel.`record_id` = t.`id` '
                . "WHERE {$where} ORDER BY t.`{$orderCol}` DESC LIMIT {$qLim}";
            $rows = $this->catalog->safeFetch($pdo, $sql, $params);
        }

        $modRow = $this->catalog->findActiveModuleRow($pdo, $prefix, $srcMod);
        $def = [
            'target_module_label' => (string) ($modRow['label'] ?? $srcSpec['label'] ?? $srcMod),
            'target_route_url'    => (string) ($modRow['route_url'] ?? $srcSpec['route'] ?? ''),
            'target_icon'         => (string) ($modRow['icon_class'] ?? $srcSpec['icon'] ?? 'bi bi-link-45deg'),
            'allowed_actions'     => '["create","view"]',
            '_max_items'          => $qLim,
        ];

        return $this->projector->packageHydratedRelation(
            $def, $srcMod, 'related_party_ref', '1:M', $rows, $context, $guard
        );
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    private function mergeRelationItems(array $base, array $incoming, int $maxItems = 100): array
    {
        $baseAll = is_array($base['all_items'] ?? null) ? $base['all_items'] : ($base['items'] ?? []);
        $inAll = is_array($incoming['all_items'] ?? null) ? $incoming['all_items'] : ($incoming['items'] ?? []);
        if (!is_array($inAll) || $inAll === []) {
            return $base;
        }
        $seenIds = [];
        foreach ($baseAll as $it) {
            $seenIds[(int) ($it['id'] ?? 0)] = true;
        }
        $added = 0;
        foreach ($inAll as $it) {
            $id = (int) ($it['id'] ?? 0);
            if ($id > 0 && !isset($seenIds[$id])) {
                $seenIds[$id] = true;
                $baseAll[] = $it;
                $added++;
            }
        }
        $base['items'] = array_slice($baseAll, 0, 5);
        $base['all_items'] = array_slice($baseAll, 0, max(5, $maxItems));
        $base['total_count'] = ((int) ($base['total_count'] ?? 0)) + $added;

        return $base;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, array{0: string, 1: int}>
     */
    private function collectOutboundPolymorphicPairs(
        PDO $pdo,
        string $prefix,
        string $currentModuleName,
        int $currentRecordId,
        array $record,
    ): array {
        $pairs = $this->extractInlinePolymorphicPairs($record);
        if ($currentModuleName === '' || $currentRecordId <= 0) {
            return $pairs;
        }
        $curModId = (int) ($this->catalog->findActiveModuleRow($pdo, $prefix, $currentModuleName)['id'] ?? 0);
        if ($curModId <= 0) {
            return $pairs;
        }
        $byRec = (new PolymorphicRelationManager($prefix))
            ->batchFetchRelations($pdo, $curModId, [$currentRecordId], $prefix, $currentModuleName);
        foreach ($byRec[$currentRecordId] ?? [] as $fKey => $link) {
            $tModId = $link['target_module_id'];
            $tRecId = $link['target_record_id'];
            if (isset($pairs[$fKey]) || $tModId <= 0 || $tRecId <= 0) {
                continue;
            }
            $tName = (string) ($this->catalog->findActiveModuleRowById($pdo, $prefix, $tModId)['name'] ?? '');
            if ($tName !== '') {
                $pairs[$fKey] = [$tName, $tRecId];
            }
        }

        return $pairs;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, array{0: string, 1: int}>
     */
    private function extractInlinePolymorphicPairs(array $record): array
    {
        $pairs = [];
        foreach (self::POLYMORPHIC_PARENT_KEYS as $key) {
            $raw = trim((string) ($record[$key] ?? ''));
            if ($raw !== '' && str_contains($raw, ':')) {
                [$m, $idStr] = explode(':', $raw, 2);
                if ($m !== '' && ctype_digit($idStr) && (int) $idStr > 0) {
                    $pairs[$key] = [$m, (int) $idStr];
                }
            }
        }

        return $pairs;
    }
}
