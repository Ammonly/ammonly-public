<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Navigation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Application\Service\SystemLevelResolverInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RecordNavigationResult;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridRequest;
use Exception;
use Yiisoft\Cache\CacheInterface;

/**
 * Record Navigation Application Service.
 *
 * Resolves previous/next record primary keys and dataset position within the active
 * list context (filters, sorting, pagination) using cached sliding ID windows.
 *
 * @package App\Core\Engine\Application\Navigation
 */
final readonly class RecordNavigationService implements RecordNavigationServiceInterface
{
    private const int CACHE_TTL_SECONDS = 300;

    private SystemLevelResolverInterface $systemLevelResolver;

    /**
     * RecordNavigationService constructor.
     *
     * @param MetadataRepositoryInterface       $metadata            Metadata repository.
     * @param PermissionGuard                   $guard               Central access control.
     * @param UniversalQueryBuilder             $queryBuilder        Dynamic SQL query builder.
     * @param CacheInterface                    $cache               PSR-16 / Yii3 cache instance.
     * @param SystemLevelResolverInterface|null $systemLevelResolver Optional level resolver.
     */
    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private PermissionGuard             $guard,
        private UniversalQueryBuilder       $queryBuilder,
        private CacheInterface              $cache,
        ?SystemLevelResolverInterface       $systemLevelResolver = null,
    ) {
        $this->systemLevelResolver = $systemLevelResolver ?? new SystemLevelResolver();
    }

    /**
     * Resolves previous and next record IDs and list position for the given record.
     */
    public function resolveNavigation(
        string            $moduleName,
        int               $recordId,
        GridRequest       $request,
        PermissionContext $context,
        ?int              $filterId = null,
    ): RecordNavigationResult {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($request->level, $context);
        $lookupName = SystemLevelResolver::resolveModuleLookupName($moduleName, $safeLevel, $this->metadata);
        $module = $this->metadata->findModule($lookupName);
        $this->guard->assertReadAccess($module, $context);

        if ($module->type === 'dynamic' || $module->tableName === '') {
            return new RecordNavigationResult(null, null, 1, 0, 1, 1);
        }

        $allFields   = $this->metadata->findFields($module->id);
        $filter      = $this->metadata->findFilter($module->id, $filterId);
        $applyOwner  = $this->guard->shouldApplyOwnerScope($module, $context);

        if ($module->isPanelManaged() || $this->systemLevelResolver->isLevelScopedModule($moduleName)) {
            $effectiveLevel = $safeLevel ?? '';
            $resolvedTable  = $this->systemLevelResolver->resolveTableName($module, $effectiveLevel);
            $module         = $module->withTableName($resolvedTable);
            $allFields      = $this->systemLevelResolver->adaptFieldsForLevel($allFields, $effectiveLevel);
        }
        $fields = array_values(array_filter(
            $allFields,
            fn(FieldMetadata $f): bool => $this->guard->canField($context, $moduleName, $f->fieldKey, 'read')
        ));
        $contextHash = $this->buildContextHash(
            $moduleName,
            $module->tableName,
            $filterId,
            $request,
            $context,
            $applyOwner
        );

        $scope = new NavigationScope(
            $module,
            $fields,
            $filter,
            $request,
            $context,
            $applyOwner,
            $contextHash,
            $allFields
        );

        return $this->computeNavigationResult($scope, $recordId);
    }

    /** {@inheritdoc} */
    public function invalidateModule(string $moduleName, string $tableName = ''): void
    {
        $this->bumpGenerationCounter('engine_nav_ver_mod_' . $moduleName);
        if ($tableName !== '') {
            $this->bumpGenerationCounter('engine_nav_ver_tbl_' . $tableName);
        }
    }

    /**
     * Computes navigation result from scope and current record ID.
     *
     * @param NavigationScope $scope    Navigation context scope.
     * @param int             $recordId Record identifier.
     * @return RecordNavigationResult Navigation result.
     */
    private function computeNavigationResult(NavigationScope $scope, int $recordId): RecordNavigationResult
    {
        $limit      = max(1, min(200, $scope->request->limit));
        $page       = max(1, $scope->request->page);
        $window     = $this->fetchPageWindow($scope, $page);
        $ids        = $window['ids'];
        $total      = $window['total'];
        $totalPages = max(1, (int) ceil($total / $limit));

        $index = array_search($recordId, $ids, true);
        if ($index === false) {
            $posBuilder = $scope->securityFields !== []
                ? $this->queryBuilder->withSecurityFields($scope->securityFields)
                : $this->queryBuilder;
            $pos = $posBuilder->findRecordPosition(
                $scope->module,
                $scope->fields,
                $scope->filter,
                $scope->request,
                $scope->context,
                $scope->applyOwner,
                $recordId
            );
            if ($pos <= 0) {
                return new RecordNavigationResult(null, null, 1, $total, 1, $totalPages);
            }
            $page = max(1, (int) ceil($pos / $limit));
            $window = $this->fetchPageWindow($scope, $page);
            $ids = $window['ids'];
            $index = array_search($recordId, $ids, true);
            if ($index === false) {
                return new RecordNavigationResult(null, null, $pos, $total, $page, $totalPages);
            }
        }

        $currentPos = ($page - 1) * $limit + (int) $index + 1;
        $prevId = $this->resolvePrevId((int) $index, $ids, $page, $scope);
        $nextId = $this->resolveNextId((int) $index, $ids, $page, $totalPages, $scope);

        return new RecordNavigationResult($prevId, $nextId, $currentPos, $total, $page, $totalPages);
    }

    /**
     * Resolves the previous record ID, checking prior page window if at start boundary.
     *
     * @param int             $index Index in current page window.
     * @param array<int, int> $ids   Current page IDs.
     * @param int             $page  Current page number.
     * @param NavigationScope $scope Navigation context scope.
     * @return int|null Previous record ID or null.
     */
    private function resolvePrevId(
        int             $index,
        array           $ids,
        int             $page,
        NavigationScope $scope,
    ): ?int {
        if ($index > 0) {
            return $ids[$index - 1];
        }
        if ($page <= 1) {
            return null;
        }

        $prevWindow = $this->fetchPageWindow($scope, $page - 1);
        $prevIds = $prevWindow['ids'];

        return !empty($prevIds) ? $prevIds[count($prevIds) - 1] : null;
    }

    /**
     * Resolves the next record ID, checking subsequent page window if at end boundary.
     *
     * @param int             $index      Index in current page window.
     * @param array<int, int> $ids        Current page IDs.
     * @param int             $page       Current page number.
     * @param int             $totalPages Total available pages.
     * @param NavigationScope $scope      Navigation context scope.
     * @return int|null Next record ID or null.
     */
    private function resolveNextId(
        int             $index,
        array           $ids,
        int             $page,
        int             $totalPages,
        NavigationScope $scope,
    ): ?int {
        if ($index < count($ids) - 1) {
            return $ids[$index + 1];
        }
        if ($page >= $totalPages) {
            return null;
        }

        $nextWindow = $this->fetchPageWindow($scope, $page + 1);
        $nextIds = $nextWindow['ids'];

        return !empty($nextIds) ? $nextIds[0] : null;
    }

    /**
     * Fetches or retrieves from cache an ID window for a specific page.
     *
     * @param NavigationScope $scope Navigation scope.
     * @param int             $page  Target page number.
     * @return array{ids: array<int, int>, total: int} Page ID window and total count.
     */
    private function fetchPageWindow(
        NavigationScope $scope,
        int             $page,
    ): array {
        $cacheKey = sprintf('engine:nav:%s:%s:p%d', $scope->module->name, $scope->contextHash, $page);

        try {
            return $this->cache->getOrSet(
                $cacheKey,
                fn(): array => $this->executeOrderedIdsQuery($scope, $page),
                self::CACHE_TTL_SECONDS
            );
        } catch (Exception) {
            return $this->executeOrderedIdsQuery($scope, $page);
        }
    }

    /**
     * Executes dynamic ordered IDs SQL query for specified page.
     *
     * @param NavigationScope $scope Navigation scope.
     * @param int             $page  Target page number.
     * @return array{ids: array<int, int>, total: int} Ordered IDs and total.
     */
    private function executeOrderedIdsQuery(NavigationScope $scope, int $page): array
    {
        $pageRequest = new GridRequest(
            page:                 $page,
            limit:                $scope->request->limit,
            sortColumn:           $scope->request->sortColumn,
            sortDirection:        $scope->request->sortDirection,
            filters:              $scope->request->filters,
            hasExplicitSort:      $scope->request->hasExplicitSort,
            hasExplicitDirection: $scope->request->hasExplicitDirection,
            recordStatus:         $scope->request->recordStatus,
            specialAccess:        $scope->request->specialAccess,
            level:                $scope->request->level,
        );

        return $this->queryBuilder->fetchOrderedIds(
            $scope->module,
            $scope->fields,
            $scope->filter,
            $pageRequest,
            $scope->context,
            $scope->applyOwner,
            $scope->securityFields !== [] ? $scope->securityFields : null
        );
    }

    /** Generates a deterministic short hash representing the unique query state. */
    private function buildContextHash(
        string            $moduleName,
        string            $tableName,
        ?int              $filterId,
        GridRequest       $request,
        PermissionContext $context,
        bool              $applyOwner,
    ): string {
        $structIds = array_values(array_unique(array_map('intval', $context->actorStructureIds)));
        sort($structIds);
        $normalizedEmail = $context->actorEmail !== null ? strtolower(trim($context->actorEmail)) : '';
        $payload = [
            'm'    => $moduleName,
            'tbl'  => $tableName,
            'ver'  => $this->resolveVersionToken($moduleName, $tableName),
            'lvl'  => $request->level ?? '',
            'sa'   => $request->specialAccess,
            'rs'   => $request->recordStatus,
            'f'    => $filterId ?? 0,
            'flt'  => $request->filters,
            'sc'   => $request->sortColumn ?? '',
            'sd'   => $request->sortDirection,
            'l'    => $request->limit,
            'u'    => $applyOwner ? $context->actorUserId : 0,
            'pid'  => $context->actorProfileId ?? 0,
            'tid'  => $context->actorTierId,
            'cid'  => $context->actorCompanyId ?? 0,
            'sid'  => $structIds,
            'hid'  => $this->guard->canView($context, 'hidden_record', $moduleName),
            'arc'  => $this->guard->canAction($context, 'view_archived', $moduleName),
            'allc' => $this->guard->canView($context, 'all_companies', $moduleName),
            'em'   => $normalizedEmail !== '' ? substr(hash('sha256', $normalizedEmail), 0, 12) : '',
        ];

        return substr(hash('sha256', (string) json_encode($payload)), 0, 16);
    }

    private function resolveVersionToken(string $moduleName, string $tableName): string
    {
        $modVer = $this->readGenerationCounter('engine_nav_ver_mod_' . $moduleName);
        $tblVer = $tableName !== '' ? $this->readGenerationCounter('engine_nav_ver_tbl_' . $tableName) : 0;

        return $modVer . ':' . $tblVer;
    }

    private function readGenerationCounter(string $key): int
    {
        $safeKey = (string) preg_replace('/[^A-Za-z0-9_.]/', '_', $key);
        try {
            $raw = $this->cache->psr()->get($safeKey, 0);

            return is_numeric($raw) ? (int) $raw : 0;
        } catch (Exception $e) {
            error_log($e->getMessage());

            return 0;
        }
    }

    private function bumpGenerationCounter(string $key): void
    {
        $safeKey = (string) preg_replace('/[^A-Za-z0-9_.]/', '_', $key);
        try {
            $next = $this->readGenerationCounter($safeKey) + 1;
            $this->cache->psr()->set($safeKey, $next, 3600);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
