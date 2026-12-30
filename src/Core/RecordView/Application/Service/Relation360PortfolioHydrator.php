<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\RecordWidget\Application\Service\{RecordTimelineAggregatorService, RecordTimelineRollupResolver};
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;

/**
 * Coordinates 3-Column & 4-Zone 360° Record Workspaces (`hero`, `pinned_relation_cards`,
 * `portfolio_groups`, `quick_create_pills`, `right_rail`, `line_items_summary`, and `timeline`).
 */
final readonly class Relation360PortfolioHydrator
{
    private Relation360RecordQueryHelper $queryHelper;
    private Relation360HeroAndRailBuilder $heroAndRail;
    private RecordTimelineRollupResolver $timelineResolver;
    private Relation360GroupClassifier $groupClassifier;
    private Relation360BlockConfigApplier $blockConfigApplier;
    private Record360CommunicationCapabilityResolver $capabilityResolver;
    private Record360LineItemsSummaryHydrator $lineItemsHydrator;
    private Record360InlineComposerContextBuilder $composerBuilder;

    public function __construct(
        ?Relation360RecordQueryHelper $queryHelper = null,
        ?RecordTimelineRollupResolver $timelineResolver = null,
        ?Relation360HeroAndRailBuilder $heroAndRail = null,
        ?Relation360GroupClassifier $groupClassifier = null,
        ?Relation360BlockConfigApplier $blockConfigApplier = null,
        ?Record360CommunicationCapabilityResolver $capabilityResolver = null,
        ?Record360LineItemsSummaryHydrator $lineItemsHydrator = null,
    ) {
        $this->queryHelper = $queryHelper ?? new Relation360RecordQueryHelper();
        $this->timelineResolver = $timelineResolver ?? new RecordTimelineRollupResolver();
        $this->heroAndRail = $heroAndRail ?? new Relation360HeroAndRailBuilder();
        $this->groupClassifier = $groupClassifier ?? new Relation360GroupClassifier();
        $this->blockConfigApplier = $blockConfigApplier ?? new Relation360BlockConfigApplier();
        $this->capabilityResolver = $capabilityResolver ?? new Record360CommunicationCapabilityResolver();
        $this->lineItemsHydrator = $lineItemsHydrator
            ?? new Record360LineItemsSummaryHydrator(null, $this->queryHelper);
        $this->composerBuilder = new Record360InlineComposerContextBuilder();
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function hydrateHeroShell(
        ?PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return $this->emptyWorkspace($moduleName, $recordId);
        }
        $rawCfg = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $shellRecord = array_merge($record, ['_record_view_config' => array_merge($rawCfg, ['_probe_db' => false])]);
        [$viewConfig, $safeRecord, $caps] = $this->resolveRecordAndCapabilities(
            $pdo, $prefix, $moduleName, $recordId, $shellRecord, $context, $guard
        );
        $lineSummary = $caps['has_line_items']
            ? $this->lineItemsHydrator->hydrate($pdo, $prefix, $moduleName, $recordId, $record, $context, $guard)
            : null;
        $parentLinks = $this->queryHelper->resolveParentEntityLinks(
            $pdo, $prefix, $safeRecord, $context, $guard, $moduleName, false
        );
        $owner = $this->queryHelper->resolveOwnerSummary(
            $pdo, $prefix, (int) ($record['owner'] ?? 0), $context, $guard, $moduleName
        );
        $health = ['state' => 'active', 'label' => 'Active', 'color' => 'secondary', 'icon' => 'bi bi-circle'];
        $kpis = $this->heroAndRail->buildHeroShellKpis($safeRecord, $viewConfig);
        $slug = is_string($record['_record_view_slug'] ?? null) ? $record['_record_view_slug'] : 'summary_360';

        return [
            'module_name' => $moduleName, 'record_id' => $recordId, 'view_slug' => $slug,
            ...$this->extractLayoutViewFlags($viewConfig), 'zones_hydrated' => false, 'capabilities' => $caps,
            'line_items_summary' => $lineSummary,
            'hero' => $this->heroAndRail->buildHeroSummary(
                $safeRecord, $viewConfig, $owner, $parentLinks, $health, $kpis
            ),
            'module_relation_blocks' => [], 'pinned_relation_cards' => [],
            'portfolio_groups' => [], 'quick_create_pills' => [],
            'right_rail' => $this->buildRightRailMeta($moduleName, $recordId, $caps, [], []),
            'timeline' => ['entries' => [], 'counts' => ['all' => 0],
                'per_page' => 10, 'default_limit' => 10, 'allowed_limits' => [5, 10, 15, 25, 50]],
            'inline_composer' => [], 'can_post_comment' => (bool) ($caps['actions']['can_comment'] ?? false),
            'timeline_actions' => $caps['actions'],
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function hydratePortfolioZone(
        ?PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        unset($record);
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return ['portfolio_groups' => [], 'quick_create_pills' => [], 'oob_linked_count' => 0, 'hx_oob' => false];
        }
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard
        );
        [$groups, $pills] = $this->groupClassifier->classifyPortfolioGroups($moduleName, $recordId, $relations);

        return [
            'module_name' => $moduleName, 'record_id' => $recordId, 'portfolio_groups' => $groups,
            'quick_create_pills' => $pills,
            'oob_linked_count' => $this->sumRelationCounts($relations), 'hx_oob' => true,
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function hydrateTimelineZone(
        ?PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return [
                'timeline' => ['entries' => [], 'counts' => ['all' => 0]],
                'capabilities' => $this->capabilityResolver->emptyCapabilities($moduleName),
                'can_post_comment' => false, 'timeline_actions' => [],
            ];
        }
        [$viewConfig, , $caps] = $this->resolveRecordAndCapabilities(
            $pdo, $prefix, $moduleName, $recordId, $record, $context, $guard
        );
        $rollupMods = is_array($viewConfig['rollup_relations'] ?? null)
            ? array_values(array_filter($viewConfig['rollup_relations'], 'is_string')) : [];
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard, $rollupMods !== [] ? $rollupMods : null
        );
        $tlLimit = isset($viewConfig['timeline_limit']) && is_numeric($viewConfig['timeline_limit'])
            ? (int) $viewConfig['timeline_limit'] : null;
        $timeline = $this->timelineResolver->resolveUnifiedTimeline(
            new RecordTimelineAggregatorService($pdo, $prefix, $guard),
            $prefix, $moduleName, $recordId, $context, $relations,
            ['rollup_modules' => $rollupMods, 'per_page' => $tlLimit]
        );

        return [
            'module_name' => $moduleName, 'record_id' => $recordId, ...$this->extractLayoutViewFlags($viewConfig),
            'timeline' => $timeline, 'capabilities' => $caps,
            'inline_composer' => $this->composerBuilder->build($pdo, $prefix, $caps, $context, $guard),
            'can_post_comment' => (bool) ($caps['actions']['can_comment'] ?? false),
            'timeline_actions' => $caps['actions'], 'hx_oob' => true,
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function hydrateRightRailZone(
        ?PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return ['right_rail' => ['upcoming_tasks' => [], 'people_and_orgs' => []], 'hx_oob' => false];
        }
        $railTargets = array_values(array_unique([
            ...Relation360HeroAndRailBuilder::TASK_RAIL_MODULES,
            ...Relation360HeroAndRailBuilder::STAKEHOLDER_MODULES,
        ]));
        [, $safeRecord, $caps] = $this->resolveRecordAndCapabilities(
            $pdo, $prefix, $moduleName, $recordId, $record, $context, $guard
        );
        $parentLinks = $this->queryHelper->resolveParentEntityLinks(
            $pdo, $prefix, $safeRecord, $context, $guard, $moduleName
        );
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard, $railTargets
        );
        $tasks = $caps['channels']['calendar'] ? $this->heroAndRail->extractUpcomingAndOverdueTasks($relations) : [];
        $people = $this->heroAndRail->extractStakeholders($parentLinks, $relations);

        return [
            'module_name' => $moduleName, 'record_id' => $recordId, 'capabilities' => $caps,
            'right_rail' => $this->buildRightRailMeta(
                $moduleName, $recordId, $caps, $tasks, $people, $this->resolveRailLimit($pdo, $prefix)
            ),
            'oob_open_actions_count' => count($tasks), 'hx_oob' => true,
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function hydrateRelationsColumnZone(
        ?PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return [
                'module_relation_blocks' => [], 'pinned_relation_cards' => [], 'portfolio_groups' => [],
                'quick_create_pills' => [], 'right_rail' => ['upcoming_tasks' => [], 'people_and_orgs' => []],
                'capabilities' => $this->capabilityResolver->emptyCapabilities($moduleName), 'hx_oob' => false,
            ];
        }
        [$viewCfg, , $caps] = $this->resolveRecordAndCapabilities(
            $pdo, $prefix, $moduleName, $recordId, $record, $context, $guard
        );
        $hidden = is_array($viewCfg['hidden_blocks'] ?? null) ? $viewCfg['hidden_blocks'] : [];
        $expanded = is_array($viewCfg['expanded_blocks'] ?? null) ? $viewCfg['expanded_blocks'] : [];
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard
        );
        $tasks = (!$caps['channels']['calendar'] || in_array('system:upcoming_tasks', $hidden, true))
            ? [] : $this->heroAndRail->extractUpcomingAndOverdueTasks($relations);
        $rawBlocks = $this->groupClassifier->buildModuleRelationBlocks($moduleName, $recordId, $relations, $viewCfg);
        $moduleBlocks = $this->blockConfigApplier->apply($pdo, $prefix, $rawBlocks, $viewCfg, $context, $guard);

        return [
            'module_name' => $moduleName, 'record_id' => $recordId, 'capabilities' => $caps,
            'hidden_blocks' => $hidden, 'expanded_blocks' => $expanded,
            'hide_empty_relations' => (bool) ($viewCfg['hide_empty_relations'] ?? true),
            'module_relation_blocks' => $moduleBlocks, 'pinned_relation_cards' => $moduleBlocks,
            'portfolio_groups' => [], 'quick_create_pills' => [],
            'right_rail' => $this->buildRightRailMeta(
                $moduleName, $recordId, $caps, $tasks, [], $this->resolveRailLimit($pdo, $prefix)
            ),
            'can_send_email' => $caps['channels']['email'] && $guard->canView($context, 'module', 'webmail'),
            'oob_linked_count' => $this->sumRelationCounts($relations),
            'oob_open_actions_count' => count($tasks), 'hx_oob' => true,
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function hydrateWorkspace(
        ?PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return $this->emptyWorkspace($moduleName, $recordId);
        }
        [$viewConfig, $safeRecord, $caps] = $this->resolveRecordAndCapabilities(
            $pdo, $prefix, $moduleName, $recordId, $record, $context, $guard
        );
        $lineSummary = $caps['has_line_items']
            ? $this->lineItemsHydrator->hydrate($pdo, $prefix, $moduleName, $recordId, $record, $context, $guard)
            : null;
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard
        );
        $parentLinks = $this->queryHelper->resolveParentEntityLinks(
            $pdo, $prefix, $safeRecord, $context, $guard, $moduleName
        );
        $owner = $this->queryHelper->resolveOwnerSummary(
            $pdo, $prefix, (int) ($record['owner'] ?? 0), $context, $guard, $moduleName
        );
        $rollupMods = is_array($viewConfig['rollup_relations'] ?? null)
            ? array_values(array_filter($viewConfig['rollup_relations'], 'is_string')) : [];
        $tlLimit = isset($viewConfig['timeline_limit']) && is_numeric($viewConfig['timeline_limit'])
            ? (int) $viewConfig['timeline_limit'] : null;
        $timeline = $this->timelineResolver->resolveUnifiedTimeline(
            new RecordTimelineAggregatorService($pdo, $prefix, $guard), $prefix, $moduleName, $recordId, $context,
            $relations, ['rollup_modules' => $rollupMods, 'per_page' => $tlLimit]
        );
        $tasks = $caps['channels']['calendar'] ? $this->heroAndRail->extractUpcomingAndOverdueTasks($relations) : [];
        $people = $this->heroAndRail->extractStakeholders($parentLinks, $relations);
        [$groups, $pills] = $this->groupClassifier->classifyPortfolioGroups($moduleName, $recordId, $relations);
        $rawBlocks = $this->groupClassifier->buildModuleRelationBlocks($moduleName, $recordId, $relations, $viewConfig);
        $moduleBlocks = $this->blockConfigApplier->apply($pdo, $prefix, $rawBlocks, $viewConfig, $context, $guard);
        $health = $this->heroAndRail->computeActivityHealth($tasks, $timeline['entries']);
        $kpis = $this->heroAndRail->buildHeroKpis(
            $safeRecord, $viewConfig, $relations, $tasks, $timeline['counts']['all']
        );

        return [
            'module_name' => $moduleName, 'record_id' => $recordId, ...$this->extractLayoutViewFlags($viewConfig),
            'zones_hydrated' => true, 'capabilities' => $caps, 'line_items_summary' => $lineSummary,
            'hero' => $this->heroAndRail->buildHeroSummary(
                $safeRecord, $viewConfig, $owner, $parentLinks, $health, $kpis
            ),
            'module_relation_blocks' => $moduleBlocks, 'pinned_relation_cards' => $moduleBlocks,
            'portfolio_groups' => $groups, 'quick_create_pills' => $pills,
            'right_rail' => $this->buildRightRailMeta(
                $moduleName, $recordId, $caps, $tasks, $people, $this->resolveRailLimit($pdo, $prefix)
            ),
            'can_send_email' => $caps['channels']['email'] && $guard->canView($context, 'module', 'webmail'),
            'timeline' => $timeline,
            'inline_composer' => $this->composerBuilder->build($pdo, $prefix, $caps, $context, $guard),
            'can_post_comment' => (bool) ($caps['actions']['can_comment'] ?? false),
            'timeline_actions' => $caps['actions'],
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function resolveRecordAndCapabilities(
        PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $viewConfig = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $safeRecord = $this->filterReadableRecord($record, $moduleName, $context, $guard);
        $caps = $this->capabilityResolver->resolve(
            $pdo, $prefix, $moduleName, $safeRecord + ['id' => $recordId], $context, $guard, $viewConfig
        );

        return [$viewConfig, $safeRecord, $caps];
    }

    private function resolveRailLimit(?PDO $pdo, ?string $prefix): int
    {
        return max(3, min(25, RuntimeSettingResolver::getInt('record_360_relation_default_limit', $pdo, $prefix)));
    }

    /**
     * @param array<string, mixed> $caps @param list<array<string, mixed>> $upcomingTasks
     * @param list<array<string, mixed>> $peopleAndOrgs @return array<string, mixed>
     */
    private function buildRightRailMeta(
        string $mod, int $id, array $caps, array $upcomingTasks, array $peopleAndOrgs, int $limit = 5,
    ): array {
        $allowed = array_values(array_unique([3, 5, 10, 15, 25, $limit]));
        sort($allowed);
        $actions = is_array($caps['actions'] ?? null) ? $caps['actions'] : [];
        $channels = is_array($caps['channels'] ?? null) ? $caps['channels'] : [];
        $prefill = Record360CommunicationCapabilityResolver::CALENDAR_PREFILL_MAP[$mod] ?? 'related_party_ref';

        return [
            'supports_calendar_rail' => (bool) ($channels['calendar'] ?? false),
            'upcoming_tasks' => array_slice($upcomingTasks, 0, $limit),
            'all_upcoming_tasks' => array_slice($upcomingTasks, 0, 100), 'tasks_total_count' => count($upcomingTasks),
            'can_schedule' => (bool) ($actions['can_schedule'] ?? false),
            'can_send_email' => (bool) ($actions['can_send_email'] ?? false),
            'schedule_prefill_field' => (string) ($actions['schedule_prefill_field'] ?? $prefill),
            'schedule_prefill_value' => $mod . ':' . $id,
            'calendar_deep_url' => '/calendar?view=calendar&regarding=' . rawurlencode($mod . ':' . $id),
            'people_and_orgs' => array_slice($peopleAndOrgs, 0, $limit),
            'all_people_and_orgs' => array_slice($peopleAndOrgs, 0, 100), 'people_total_count' => count($peopleAndOrgs),
            'page_limit' => $limit, 'allowed_limits' => $allowed,
        ];
    }

    /** @param list<array<string, mixed>> $relations */
    private function sumRelationCounts(array $relations): int
    {
        return array_sum(array_map(static fn(array $r): int => (int) ($r['total_count'] ?? 0), $relations));
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function filterReadableRecord(
        array $record, string $moduleName, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $filtered = [];
        foreach ($record as $key => $val) {
            $isMeta = $key === 'id' || $key === '_record_view_config' || $key === '_record_view_slug';
            if ($isMeta || $guard->canField($context, $moduleName, $key, 'read')) {
                $filtered[$key] = $val;
            }
        }

        return $filtered;
    }

    /** @param array<string, mixed> $cfg @return array<string, mixed> */
    private function extractLayoutViewFlags(array $cfg): array
    {
        $arr = static fn(string $k): array => is_array($cfg[$k] ?? null) ? $cfg[$k] : [];
        return [
            'layout_archetype' => is_string($cfg['layout_archetype'] ?? null)
                ? $cfg['layout_archetype'] : 'workspace_three_column',
            'hidden_blocks' => $arr('hidden_blocks'), 'pinned_fields' => $arr('pinned_fields'),
            'visible_fields' => $arr('visible_fields'),
            'has_explicit_visible_fields' => !empty($cfg['has_explicit_visible_fields']),
            'highlighted_fields' => $arr('highlighted_fields'),
            'fields_display_mode' => is_string($cfg['fields_display_mode'] ?? null) ? $cfg['fields_display_mode'] : '',
            'hide_empty_fields' => !empty($cfg['hide_empty_fields']),
            'hide_header_duplicates' => (bool) ($cfg['hide_header_duplicates'] ?? true),
            'hide_empty_relations' => (bool) ($cfg['hide_empty_relations'] ?? true),
            'highlighted_relations' => $arr('highlighted_relations'),
            'overflow_relations' => $arr('overflow_relations'), 'expanded_blocks' => $arr('expanded_blocks'),
        ];
    }

    /** @return array<string, mixed> */
    public function emptyWorkspace(string $moduleName, int $recordId): array
    {
        $idle = ['state' => 'idle', 'label' => 'No Next Step', 'color' => 'secondary', 'icon' => 'bi bi-circle'];
        return [
            'module_name' => $moduleName, 'record_id' => $recordId, 'view_slug' => 'summary_360',
            ...$this->extractLayoutViewFlags([]), 'zones_hydrated' => false,
            'capabilities' => $this->capabilityResolver->emptyCapabilities($moduleName), 'line_items_summary' => null,
            'hero' => ['status' => '', 'progress' => null, 'owner' => null, 'parent_links' => [],
                'health' => $idle, 'kpis' => [], 'email' => '', 'phone' => ''],
            'module_relation_blocks' => [], 'pinned_relation_cards' => [],
            'portfolio_groups' => [], 'quick_create_pills' => [],
            'right_rail' => ['supports_calendar_rail' => false, 'upcoming_tasks' => [], 'can_schedule' => false,
                'calendar_deep_url' => '/calendar', 'people_and_orgs' => []],
            'timeline' => ['entries' => [], 'counts' => ['all' => 0],
                'per_page' => 10, 'default_limit' => 10, 'allowed_limits' => [5, 10, 15, 25, 50]],
            'inline_composer' => [], 'can_post_comment' => false, 'timeline_actions' => [],
        ];
    }
}
