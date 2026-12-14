<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Application\Security\GridWidgetAccessGuard;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves authorized lazy GridStack widget placement metadata (`lazy = true`, `html = ''`) for SSR
 * dashboard/grid views so the browser can begin parallel tile fetches without an extra `/grid` XHR.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class GridInitialWidgetsQueryService implements GridInitialWidgetsQueryServiceInterface
{
    private string $tablePrefix;
    private GridWidgetAccessGuard $accessGuard;
    private GridWidgetLayoutManager $defaultLayoutManager;
    private WidgetTierContextResolver $tierResolver;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private PDO $pdo,
        private ?UserPreferenceRepositoryInterface $userPreferencesRepo = null,
        ?string $tablePrefix = null,
        private ?PermissionGuard $guard = null,
        ?GridWidgetLayoutManager $layoutManager = null,
        ?WidgetTierContextResolver $tierResolver = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->accessGuard = new GridWidgetAccessGuard($this->guard);
        $this->defaultLayoutManager = $layoutManager ?? new GridWidgetLayoutManager(
            new WidgetRegistry(), $this->pdo, $this->userPreferencesRepo, $this->tablePrefix
        );
        $this->tierResolver = $tierResolver ?? new WidgetTierContextResolver();
    }

    /** {@inheritDoc} */
    public function getInitialLazyWidgets(
        string $moduleName,
        ?int $activeTabId,
        WidgetTierScope $scope,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): array {
        if (!$context->isAuthenticated() || $this->guard === null) {
            return [];
        }

        try {
            [$metadataRepo, $layoutManager] = $this->resolveScopedCollaborators($scope);
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $context, $metadataRepo);
            $normalizedTabId = ($activeTabId !== null && $activeTabId > 0) ? $activeTabId : null;
            $relations = $this->filterRelationsByTab(
                $metadataRepo->findGridRelationsByModule($module->id),
                $normalizedTabId
            );

            $deviceClass = $layoutManager->extractDeviceClass($request);
            $userLayout = $layoutManager->resolveUserLayoutState(
                $context->actorUserId,
                $scope->preferenceModuleKey($moduleName),
                $deviceClass
            );
            $userPositions = is_array($userLayout['positions'] ?? null) ? $userLayout['positions'] : [];
            $userParams = is_array($userLayout['widget_params'] ?? null) ? $userLayout['widget_params'] : [];

            $widgets = [];
            foreach ($relations as $relation) {
                if ($this->accessGuard->canViewRelation($relation, $context)) {
                    $safeParams = $this->accessGuard->sanitizeUserParamsOverride($userParams, $relation->id, $context);
                    $widgets[] = $layoutManager->buildWidgetData(
                        $relation,
                        $request,
                        $context,
                        $userPositions,
                        $safeParams,
                        false
                    );
                }
            }

            return $widgets;
        } catch (Exception $e) {
            error_log('[GridInitialWidgetsQueryService::getInitialLazyWidgets] ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return array{0: MetadataRepositoryInterface, 1: GridWidgetLayoutManager}
     */
    private function resolveScopedCollaborators(WidgetTierScope $scope): array
    {
        if (!$scope->isCrossTier && $scope->tablePrefix === $this->tablePrefix) {
            return [$this->metadataRepository, $this->defaultLayoutManager];
        }

        $scopedMeta = $this->tierResolver->createScopedMetadataRepository($this->pdo, $scope);
        $scopedLayout = new GridWidgetLayoutManager(
            new WidgetRegistry(),
            $this->pdo,
            $this->userPreferencesRepo,
            $scope->tablePrefix
        );

        return [$scopedMeta, $scopedLayout];
    }

    /**
     * @param list<RelationGridMetadata> $relations
     * @return list<RelationGridMetadata>
     */
    private function filterRelationsByTab(array $relations, ?int $tabId): array
    {
        $matcher = static fn(RelationGridMetadata $rel): bool => $tabId !== null
            ? $rel->tabId === $tabId
            : ($rel->tabId ?? 0) === 0;

        return array_values(array_filter($relations, $matcher));
    }
}
