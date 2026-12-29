<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Model\UserPreference;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Search\Domain\Model\SearchQuery;
use App\Core\Search\Domain\Model\SearchResultGroup;
use App\Core\Search\Domain\Model\SearchResultSet;
use App\Core\Search\Domain\Model\SearchSettings;
use App\Core\Search\Domain\Repository\SearchRepositoryInterface;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use PDO;

/**
 * Global Search Application Service.
 *
 * Implements business logic for searching across CRUD modules respecting RBAC and user preferences.
 *
 * @package App\Core\Search\Application\Service
 */
final readonly class GlobalSearchService implements GlobalSearchServiceInterface
{
    private const string PREF_KEY = 'global_search_settings';

    private SearchFieldResolver $fieldResolver;
    private SearchModuleResolver $moduleResolver;

    /**
     * GlobalSearchService constructor.
     *
     * @param MetadataRepositoryInterface $metadataRepo System metadata repository.
    /**
     * @param MetadataRepositoryInterface $metadataRepo Module and field metadata repository.
     * @param SearchRepositoryInterface $searchRepo Search persistence repository.
     * @param UserPreferenceRepositoryInterface $userPreferences User preferences repository.
     * @param SearchFieldResolver|null $fieldResolver Optional field resolver.
     * @param SearchModuleResolver|null $moduleResolver Optional module resolver.
     */
    public function __construct(
        private MetadataRepositoryInterface $metadataRepo,
        private SearchRepositoryInterface $searchRepo,
        private UserPreferenceRepositoryInterface $userPreferences,
        ?SearchFieldResolver $fieldResolver = null,
        ?SearchModuleResolver $moduleResolver = null
    ) {
        $this->fieldResolver = $fieldResolver ?? new SearchFieldResolver($this->metadataRepo);
        $this->moduleResolver = $moduleResolver ?? new SearchModuleResolver();
    }

    /**
     * {@inheritdoc}
     */
    public function search(SearchQuery $query, PermissionContext $context): SearchResultSet
    {
        if ($query->isTooShortToExecute()) {
            return new SearchResultSet($query->term, $query->mode->value, [], 0, 0.0);
        }
        $startTime = hrtime(true);
        $settings = $this->getSearchSettings($context->actorUserId);
        $activeModules = $this->metadataRepo->findAllActiveModules();
        $targetModules = $this->moduleResolver->resolveTargetModules($query, $settings, $activeModules, $context);

        $effectiveLimit = $query->limitPerModule;
        if ($effectiveLimit === SearchQuery::DEFAULT_LIMIT_PER_MODULE) {
            $configuredLimit = $this->moduleResolver->resolveConfiguredLimit();
            $effectiveLimit = $configuredLimit ?? $settings->limitPerModule;
        }

        $effectiveQuery = ($effectiveLimit !== $query->limitPerModule)
            ? new SearchQuery($query->term, $query->mode, $query->modules, $effectiveLimit)
            : $query;

        $groups = [];
        $totalResults = 0;
        $maxTotalResults = max(SearchQuery::MAX_TOTAL_RESULTS, $effectiveLimit * 10);
        $menuRoutes = $this->moduleResolver->resolveAllowedMenuRoutes();

        foreach ($targetModules as $module) {
            if ($totalResults >= $maxTotalResults) {
                break;
            }
            $fields = $this->fieldResolver->resolveSearchableFields($module, $context);
            if (empty($fields)) {
                continue;
            }

            $remaining = $maxTotalResults - $totalResults;
            $moduleQuery = $remaining < $effectiveQuery->limitPerModule
                ? $effectiveQuery->withLimit($remaining)
                : $effectiveQuery;
            $group = $this->searchRepo->searchModule($module, $fields, $moduleQuery, $context);
            if ($group->totalCount > 0) {
                $localizedLabel = $this->moduleResolver->resolveModuleLabel($module, $menuRoutes);
                if ($localizedLabel !== $group->moduleLabel) {
                    $group = new SearchResultGroup(
                        moduleName:  $group->moduleName,
                        moduleLabel: $localizedLabel,
                        iconClass:   $group->iconClass,
                        totalCount:  $group->totalCount,
                        results:     $group->results
                    );
                }
                $groups[] = $group;
                $totalResults += $group->totalCount;
            }
        }

        $durationMs = (hrtime(true) - $startTime) / 1e6;

        return new SearchResultSet(
            query:           $query->term,
            mode:            $query->mode->value,
            groups:          $groups,
            totalResults:    $totalResults,
            executionTimeMs: round($durationMs, 2)
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getSearchSettings(int $userId): SearchSettings
    {
        if ($userId <= 0) {
            return new SearchSettings();
        }

        $scope = new PreferenceScope(userId: $userId);
        $raw = $this->userPreferences->findValue($scope, self::PREF_KEY);
        $data = $this->parseRawSettings($raw);

        return is_array($data)
            ? SearchSettings::fromArray($data)
            : $this->buildFallbackSearchSettings();
    }

    private function buildFallbackSearchSettings(): SearchSettings
    {
        $configuredLimit = $this->moduleResolver->resolveConfiguredLimit();
        if ($configuredLimit !== null && $configuredLimit > 0) {
            return new SearchSettings(limitPerModule: $configuredLimit);
        }

        return new SearchSettings();
    }

    /**
     * Parses raw settings into an array or null.
     */
    private function parseRawSettings(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : null;
        }
        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function saveSearchSettings(int $userId, SearchSettings $settings): void
    {
        if ($userId <= 0) {
            return;
        }

        $scope = new PreferenceScope(userId: $userId);
        $pref = UserPreference::create($scope, self::PREF_KEY, $settings->jsonSerialize());
        $this->userPreferences->save($pref);
    }

    /**
     * {@inheritdoc}
     */
    public function getSearchableModules(PermissionContext $context): array
    {
        $settings = $this->getSearchSettings($context->actorUserId);
        $activeModules = $this->moduleResolver->deduplicateModules($this->metadataRepo->findAllActiveModules());
        $menuRoutes = $this->moduleResolver->resolveAllowedMenuRoutes();
        $result = [];

        foreach ($activeModules as $module) {
            if (!$this->moduleResolver->isModuleEligibleForSearch($module, $context, $menuRoutes)) {
                continue;
            }

            $fields = $this->fieldResolver->resolveSearchableFields($module, $context);
            $isEnabled = empty($settings->enabledModules)
                || in_array($module->name, $settings->enabledModules, true);

            $result[] = [
                'module_name'  => $module->name,
                'label'        => $this->moduleResolver->resolveModuleLabel($module, $menuRoutes),
                'icon_class'   => $module->getIconClass(),
                'is_enabled'   => $isEnabled,
                'fields_count' => count($fields),
                'fields'       => [],
            ];
        }

        return $result;
    }
}
