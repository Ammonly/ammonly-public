<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\RecordView\Application\DTO\Record360RelationModalQueryDto;
use App\Core\RecordView\Infrastructure\Repository\SqlRelation360BlockMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Application service authorizing, filtering, sorting, and paginating the full Relation List Modal DataGrid
 * (`GET /htmx/record-360/{module}/{id}/relations/{targetModule}/modal`) across `1:M`, `M:M`, polymorphic,
 * and activity relations without the 100-row in-page widget cap.
 */
final readonly class Record360RelationListModalService
{
    public const string TEMPLATE = 'engine/record_360/_modal_relation_list.twig';
    public const int MODAL_QUERY_CEILING = 2000;
    private const int MAX_MODAL_COLUMNS = 5;

    private Relation360CatalogLoader $catalog;
    private Relation360RecordQueryHelper $queryHelper;
    private Relation360RowProjector $rowProjector;
    private Relation360SingleRowCellProjector $cellProjector;
    private Relation360BlockConfigApplier $configApplier;
    private SqlRelation360BlockMetadataRepository $metaRepo;

    public function __construct(
        private ?PDO $pdo,
        private ?PermissionGuard $guard,
        private ?string $defaultPrefix = null,
        ?Relation360CatalogLoader $catalog = null,
        ?Relation360RecordQueryHelper $queryHelper = null,
        ?SqlRelation360BlockMetadataRepository $metaRepo = null,
    ) {
        $this->rowProjector = new Relation360RowProjector();
        $this->catalog = $catalog ?? new Relation360CatalogLoader();
        $this->queryHelper = $queryHelper ?? new Relation360RecordQueryHelper($this->rowProjector, $this->catalog);
        $this->cellProjector = new Relation360SingleRowCellProjector();
        $this->metaRepo = $metaRepo ?? new SqlRelation360BlockMetadataRepository();
        $this->configApplier = new Relation360BlockConfigApplier($this->metaRepo, $this->cellProjector);
    }

    /** @return array{status: int, template?: string, variables?: array<string, mixed>} */
    public function loadModal(
        string $moduleName,
        int $recordId,
        string $targetModule,
        Record360RelationModalQueryDto $query,
        PermissionContext $context,
        ?string $level = null,
    ): array {
        $srcMod = strtolower(trim($moduleName));
        $tgtMod = strtolower(trim($targetModule));
        $gate = $this->authorizeModulesAndResolvePrefix($srcMod, $recordId, $tgtMod, $context, $level);
        if ($gate['status'] !== 200 || $this->pdo === null || $this->guard === null) {
            return ['status' => $gate['status']];
        }

        $prefix = $gate['prefix'];
        $parent = $this->loadAuthorizedParent($this->pdo, $this->guard, $prefix, $srcMod, $recordId, $context);
        $relations = $parent['status'] === 200
            ? $this->queryHelper->fetchAuthorizedRelationsWithLimit(
                $this->pdo,
                $prefix,
                ['module_name' => $srcMod, 'record_id' => $recordId, 'limit' => self::MODAL_QUERY_CEILING],
                $context,
                $this->guard,
                [$tgtMod]
            )
            : [];
        if ($parent['status'] !== 200 || $relations === []) {
            return ['status' => $parent['status'] !== 200 ? $parent['status'] : 404];
        }

        return [
            'status'    => 200,
            'template'  => self::TEMPLATE,
            'variables' => $this->buildModalVariables(
                $this->pdo,
                $prefix,
                ['module' => $srcMod, 'id' => $recordId, 'parent' => $parent],
                $relations[0],
                $query,
                $context,
                $this->guard
            ),
        ];
    }

    /** @return array{status: int, prefix: string} */
    private function authorizeModulesAndResolvePrefix(
        string $srcMod, int $recordId, string $tgtMod, PermissionContext $context, ?string $level,
    ): array {
        $validNames = $recordId > 0
            && preg_match(RecordViewPreferenceSanitizer::IDENT_PATTERN, $srcMod) === 1
            && preg_match(RecordViewPreferenceSanitizer::IDENT_PATTERN, $tgtMod) === 1;
        if (!$validNames || !$context->isAuthenticated() || $this->pdo === null || $this->guard === null) {
            return ['status' => $validNames ? 401 : 404, 'prefix' => ''];
        }

        $boundaryOk = true;
        $safeLevel = $level;
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($srcMod, $context);
            CrossTierBoundaryGuard::assertModuleTierBoundary($tgtMod, $context);
            $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context) ?? $level;
        } catch (PermissionDeniedException) {
            $boundaryOk = false;
        }

        $prefix = $boundaryOk ? $this->resolveActiveTierPrefix($context, $safeLevel) : '';
        $isCmsPrefix = AppTier::tryFromPrefix($prefix)?->hasCapability('cms') === true;
        $allowed = $boundaryOk
            && !$isCmsPrefix
            && $this->guard->canView($context, 'module', $srcMod)
            && $this->guard->canView($context, 'module', $tgtMod);

        return ['status' => $allowed ? 200 : 403, 'prefix' => $prefix];
    }

    /** @return array{status: int, title: string, email: string} */
    private function loadAuthorizedParent(
        PDO $pdo, PermissionGuard $guard, string $prefix, string $srcMod, int $recordId, PermissionContext $context,
    ): array {
        $modRow = $this->catalog->findActiveModuleRow($pdo, $prefix, $srcMod);
        $table = $this->catalog->resolvePhysicalTable($pdo, $prefix, $srcMod, $modRow);
        $extra = array_values(array_unique([
            'first_name', 'last_name', 'email', 'work_email', ...Relation360RowProjector::TITLE_CANDIDATES,
        ]));
        $row = ($modRow !== null && $table !== null)
            ? (new RecordSecurityRowReader())->fetch($pdo, $table, $recordId, $extra) : null;
        if ($modRow === null || $row === null || (int) ($row['special_access'] ?? 1) !== 1) {
            return ['status' => 404, 'title' => '', 'email' => ''];
        }

        $subject = $row + ['module_name' => $srcMod, 'module' => $srcMod];
        $allowed = $this->queryHelper->passesHelpdeskCompanyRow($prefix, $srcMod, $row, $context, $guard)
            && $guard->canRecord($context, $subject, 'read');
        $readable = $allowed ? $this->rowProjector->filterReadableColumns($row, $srcMod, $context, $guard) : [];

        return [
            'status' => $allowed ? 200 : 403,
            'title'  => $allowed ? $this->rowProjector->extractDisplayTitle($readable) : '',
            'email'  => trim((string) ($readable['email'] ?? $readable['work_email'] ?? '')),
        ];
    }

    /**
     * @param array{module: string, id: int, parent: array{status: int, title: string, email: string}} $src
     * @param array<string, mixed> $rel
     * @return array<string, mixed>
     */
    private function buildModalVariables(
        PDO $pdo, string $prefix, array $src, array $rel,
        Record360RelationModalQueryDto $query, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $tgtMod = strtolower(trim((string) ($rel['target_module'] ?? '')));
        $pool = is_array($rel['all_items'] ?? null) ? $rel['all_items'] : [];
        $meta = $this->metaRepo->loadForTargetModule($pdo, $prefix, $tgtMod, $context, $guard);
        $filters = is_array($meta['filters'] ?? null) ? $meta['filters'] : [];
        $availCols = is_array($meta['columns'] ?? null) ? $meta['columns'] : [];
        [$statusField, $statuses] = $this->configApplier->supplementStatusOptions($meta, $pool);
        $colMetaMap = [];
        foreach ($availCols as $c) {
            $colMetaMap[(string) $c['key']] = [
                'label'     => (string) $c['label'],
                'uitype_id' => (int) ($c['uitype_id'] ?? UiTypeId::StringInput->value),
            ];
        }

        $activeFilter = array_find($filters, static fn(array $f): bool => (int) ($f['id'] ?? 0) === $query->filterId);
        $modalCols = $this->resolveModalColumnKeys($activeFilter, $availCols, $pool);
        $filtered = $this->configApplier->filterAndSortPool(
            $pool, $activeFilter, $statusField, $query->status, $query->sortBy, $query->sortDir
        );
        if ($query->search !== '') {
            $filtered = $this->filterBySearchQuery($filtered, $query->search, $modalCols);
        }

        $totalCount = count($filtered);
        $totalPages = max(1, (int) ceil($totalCount / $query->perPage));
        $page = min($query->page, $totalPages);
        $offset = ($page - 1) * $query->perPage;
        $projectedRows = array_map(
            fn(array $it): array => $this->cellProjector->projectSingleRowCells(
                $it, $modalCols, $statusField, $colMetaMap, $modalCols !== [], self::MAX_MODAL_COLUMNS
            ),
            array_slice($filtered, $offset, $query->perPage)
        );

        return $this->assembleViewPayload(
            $src, $rel, $tgtMod, $meta,
            ['filters' => $filters, 'status_field' => $statusField, 'statuses' => $statuses],
            [
                'query' => $query, 'filter_id' => $activeFilter !== null ? $query->filterId : 0, 'page' => $page,
                'total_count' => $totalCount, 'total_pages' => $totalPages, 'offset' => $offset,
                'rows' => $projectedRows,
                'columns' => $this->buildModalColumnHeaders($modalCols, $projectedRows, $colMetaMap),
            ],
            $guard->canView($context, 'module', 'webmail')
        );
    }

    /**
     * @param array{module: string, id: int, parent: array{status: int, title: string, email: string}} $src
     * @param array<string, mixed> $rel @param array<string, mixed> $meta
     * @param array<string, mixed> $fltSpec @param array<string, mixed> $grid
     * @return array<string, mixed>
     */
    private function assembleViewPayload(
        array $src, array $rel, string $tgtMod, array $meta, array $fltSpec, array $grid, bool $canSendEmail,
    ): array {
        /** @var Record360RelationModalQueryDto $q */
        $q = $grid['query'];
        $srcMod = $src['module'];
        $recId = $src['id'];
        $fk = (string) ($rel['target_field_key'] ?? '');
        $route = rtrim((string) ($rel['route_url'] ?? ('/' . str_replace('_', '-', $tgtMod))), '/');
        $relType = (string) ($rel['relation_type'] ?? '1:M');
        [$moduleListUrl, $createUrl, $prefillField, $prefillVal] = $this->resolveModalActionUrls(
            $srcMod, $recId, $tgtMod, $route, $fk, $relType
        );
        $total = (int) $grid['total_count'];
        $offset = (int) $grid['offset'];
        $rows = $grid['rows'];

        return [
            'parent_module' => $srcMod, 'parent_record_id' => $recId,
            'parent_title' => $src['parent']['title'], 'recipient_email' => $src['parent']['email'],
            'target_module' => $tgtMod, 'relation_type' => $relType,
            'relation_label' => (string) ($rel['label'] ?? ucfirst($tgtMod)),
            'icon_class' => (string) ($rel['icon_class'] ?? 'bi bi-table'),
            'can_create' => !empty($rel['can_create']), 'can_send_email' => $canSendEmail,
            'create_url' => $createUrl, 'prefill_field' => $prefillField, 'prefill_value' => $prefillVal,
            'module_list_url' => $moduleListUrl,
            'modal_path' => "/htmx/record-360/{$srcMod}/{$recId}/relations/{$tgtMod}/modal",
            'primary_column_label' => trim((string) ($meta['primary_label'] ?? '')) ?: 'Name',
            'columns' => $grid['columns'], 'rows' => $rows,
            'filters' => $fltSpec['filters'], 'status_field' => $fltSpec['status_field'],
            'statuses' => $fltSpec['statuses'], 'active_filter_id' => $grid['filter_id'],
            'active_status' => $q->status, 'search_query' => $q->search,
            'sort_by' => $q->sortBy, 'sort_dir' => $q->sortDir,
            'page' => $grid['page'], 'per_page' => $q->perPage,
            'allowed_per_page' => Record360RelationModalQueryDto::ALLOWED_PER_PAGE,
            'total_count' => $total, 'unfiltered_total' => (int) ($rel['total_count'] ?? $total),
            'total_pages' => $grid['total_pages'],
            'range_start' => $total > 0 ? ($offset + 1) : 0,
            'range_end' => $total > 0 ? min($total, $offset + count($rows)) : 0,
        ];
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function resolveModalActionUrls(
        string $srcMod, int $recId, string $tgtMod, string $route, string $fk, string $relType,
    ): array {
        if ($tgtMod === 'calendar') {
            $prefill = Record360CommunicationCapabilityResolver::CALENDAR_PREFILL_MAP[$srcMod] ?? 'related_party_ref';
            $ref = $srcMod . ':' . $recId;
            return [
                '/calendar?view=calendar&regarding=' . rawurlencode($ref),
                '/calendar/create?modal=1&source_module=' . rawurlencode($srcMod) . '&source_id=' . $recId,
                $prefill,
                $ref,
            ];
        }
        $isMm = strtoupper($relType) === 'M:M';
        $fkQuery = (!$isMm && $fk !== '') ? ('?' . rawurlencode($fk) . '=' . $recId) : '';
        $fkCreate = $fk !== '' ? ('&' . rawurlencode($fk) . '=' . $recId) : '';
        $mmCreate = '&source_module=' . rawurlencode($srcMod) . '&source_id=' . $recId;
        $createSuffix = $isMm ? $mmCreate : $fkCreate;

        return [
            $route . $fkQuery,
            $route . '/create?modal=1' . $createSuffix,
            $isMm ? '' : $fk,
            $isMm ? '' : (string) $recId,
        ];
    }

    /**
     * @param array<string, mixed>|null $activeFilter
     * @param list<array{key: string, label: string, uitype_id: int}> $availCols
     * @param list<array<string, mixed>> $pool @return list<string>
     */
    private function resolveModalColumnKeys(?array $activeFilter, array $availCols, array $pool): array
    {
        $sample = is_array($pool[0]['fields'] ?? null) ? $pool[0]['fields'] : [];
        $hasPerson = array_key_exists('first_name', $sample) && array_key_exists('last_name', $sample);
        $candidates = $activeFilter !== null && ($activeFilter['visible_fields'] ?? []) !== []
            ? $activeFilter['visible_fields'] : array_column($availCols, 'key');
        $availMap = array_fill_keys(array_column($availCols, 'key'), true);
        $out = [];
        foreach ($candidates as $rawKey) {
            $k = strtolower(trim((string) $rawKey));
            $skipPerson = $hasPerson && in_array($k, Relation360SingleRowCellProjector::PERSON_TITLE_KEYS, true);
            $exists = isset($availMap[$k]) || array_key_exists($k, $sample);
            if ($k !== '' && !$skipPerson && $exists && !in_array($k, $out, true)) {
                $out[] = $k;
                if (count($out) === self::MAX_MODAL_COLUMNS + 1) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<string> $modalCols @param list<array<string, mixed>> $projectedRows
     * @param array<string, array{label: string, uitype_id: int}> $colMetaMap
     * @return list<array{key: string, label: string, is_numeric: bool}>
     */
    private function buildModalColumnHeaders(array $modalCols, array $projectedRows, array $colMetaMap): array
    {
        if (isset($projectedRows[0]['secondary_cells']) && is_array($projectedRows[0]['secondary_cells'])) {
            return array_map(static fn(array $c): array => [
                'key' => (string) ($c['key'] ?? ''), 'label' => (string) ($c['label'] ?? ($c['key'] ?? '')),
                'is_numeric' => (bool) ($c['is_numeric'] ?? false),
            ], $projectedRows[0]['secondary_cells']);
        }
        $headers = [];
        foreach (array_slice($modalCols, 0, self::MAX_MODAL_COLUMNS) as $ck) {
            $desc = $this->cellProjector->buildCellDescriptor($ck, '', '', $colMetaMap);
            $headers[] = ['key' => $ck, 'label' => (string) $desc['label'], 'is_numeric' => (bool) $desc['is_numeric']];
        }

        return $headers;
    }

    /** @param list<array<string, mixed>> $items @param list<string> $modalCols @return list<array<string, mixed>> */
    private function filterBySearchQuery(array $items, string $search, array $modalCols): array
    {
        $needle = mb_strtolower($search, 'UTF-8');

        return array_values(array_filter($items, function (array $item) use ($needle, $modalCols): bool {
            $haystack = mb_strtolower(
                ((string) ($item['title'] ?? '')) . ' #' . ((int) ($item['id'] ?? 0))
                . ' ' . ((string) ($item['status'] ?? '')) . ' ' . ((string) ($item['email'] ?? ''))
                . ' ' . ((string) ($item['phone'] ?? '')) . ' ' . ((string) ($item['job_title'] ?? '')),
                'UTF-8'
            );
            if (str_contains($haystack, $needle)) {
                return true;
            }
            foreach ($modalCols as $ck) {
                if (str_contains(mb_strtolower($this->cellProjector->readItemField($item, $ck), 'UTF-8'), $needle)) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function resolveActiveTierPrefix(PermissionContext $context, ?string $level): string
    {
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier !== null && !$actorTier->isControlPlane()) {
            return $actorTier->prefix();
        }
        $cleanLevel = strtolower(trim((string) $level));
        $mapped = $cleanLevel !== '' ? AppTier::tryFromProfile($cleanLevel)?->prefix() : null;
        if ($mapped !== null) {
            return $mapped;
        }
        $candidate = ($this->defaultPrefix !== null && TierRegistry::isValidPrefix($this->defaultPrefix))
            ? $this->defaultPrefix
            : trim((new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix());

        return TierRegistry::isValidPrefix($candidate) ? $candidate : AppTier::workspace()->prefix();
    }
}
