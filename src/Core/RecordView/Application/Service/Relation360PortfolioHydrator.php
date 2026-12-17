<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Core\RecordWidget\Application\Service\RecordTimelineRollupResolver;
use PDO;

/**
 * Coordinates 3-Column & 4-Zone 360° Record Workspaces (`hero`, `pinned_relation_cards`,
 * `portfolio_groups`, `quick_create_pills`, `right_rail`, and `timeline`) via lightweight shell and per-zone hydrators.
 */
final readonly class Relation360PortfolioHydrator
{
    private const array CALENDAR_PREFILL_MAP = [
        'companies' => 'related_party_ref', 'partners' => 'related_party_ref', 'suppliers' => 'related_party_ref',
        'contacts' => 'contact_ref',
        'opportunities' => 'process_ref', 'contracts' => 'process_ref',
        'projects' => 'process_ref', 'campaigns' => 'process_ref',
        'tickets' => 'subprocess_ref', 'quotes' => 'subprocess_ref', 'orders' => 'subprocess_ref',
        'invoices' => 'subprocess_ref', 'project_stages' => 'subprocess_ref', 'project_tasks' => 'subprocess_ref',
    ];

    private Relation360RecordQueryHelper $queryHelper;
    private Relation360HeroAndRailBuilder $heroAndRail;
    private RecordTimelineRollupResolver $timelineResolver;
    private Relation360GroupClassifier $groupClassifier;
    private Relation360BlockConfigApplier $blockConfigApplier;

    public function __construct(
        ?Relation360RecordQueryHelper $queryHelper = null,
        ?RecordTimelineRollupResolver $timelineResolver = null,
        ?Relation360HeroAndRailBuilder $heroAndRail = null,
        ?Relation360GroupClassifier $groupClassifier = null,
        ?Relation360BlockConfigApplier $blockConfigApplier = null,
    ) {
        $this->queryHelper = $queryHelper ?? new Relation360RecordQueryHelper();
        $this->timelineResolver = $timelineResolver ?? new RecordTimelineRollupResolver();
        $this->heroAndRail = $heroAndRail ?? new Relation360HeroAndRailBuilder();
        $this->groupClassifier = $groupClassifier ?? new Relation360GroupClassifier();
        $this->blockConfigApplier = $blockConfigApplier ?? new Relation360BlockConfigApplier();
    }

    /**
     * Hydrates ONLY the lightweight SSR shell with zero 1:M/M:M relation, timeline, or checklist queries.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function hydrateHeroShell(
        ?PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return $this->emptyWorkspace($moduleName, $recordId);
        }

        $viewConfig = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $safeRecord = $this->filterReadableRecord($record, $moduleName, $context, $guard);
        $parentLinks = $this->queryHelper->resolveParentEntityLinks(
            $pdo, $prefix, $safeRecord, $context, $guard, $moduleName, false
        );
        $owner = $this->queryHelper->resolveOwnerSummary(
            $pdo, $prefix, (int) ($record['owner'] ?? 0), $context, $guard, $moduleName
        );
        $health = ['state' => 'active', 'label' => 'Active', 'color' => 'secondary', 'icon' => 'bi bi-circle'];
        $kpis = $this->heroAndRail->buildHeroShellKpis($safeRecord, $viewConfig);

        return [
            'module_name' => $moduleName, 'record_id' => $recordId,
            'view_slug' => is_string($record['_record_view_slug'] ?? null)
                ? $record['_record_view_slug'] : 'summary_360',
            'layout_archetype' => is_string($viewConfig['layout_archetype'] ?? null)
                ? $viewConfig['layout_archetype'] : 'crm_three_column',
            'hidden_blocks' => is_array($viewConfig['hidden_blocks'] ?? null) ? $viewConfig['hidden_blocks'] : [],
            'pinned_fields' => is_array($viewConfig['pinned_fields'] ?? null) ? $viewConfig['pinned_fields'] : [],
            'visible_fields' => is_array($viewConfig['visible_fields'] ?? null) ? $viewConfig['visible_fields'] : [],
            'has_explicit_visible_fields' => !empty($viewConfig['has_explicit_visible_fields']),
            'highlighted_fields' => is_array($viewConfig['highlighted_fields'] ?? null)
                ? $viewConfig['highlighted_fields'] : [],
            'fields_display_mode' => is_string($viewConfig['fields_display_mode'] ?? null)
                ? $viewConfig['fields_display_mode'] : '',
            'hide_empty_fields' => !empty($viewConfig['hide_empty_fields']),
            'hide_header_duplicates' => (bool) ($viewConfig['hide_header_duplicates'] ?? true),
            'highlighted_relations' => is_array($viewConfig['highlighted_relations'] ?? null)
                ? $viewConfig['highlighted_relations'] : [],
            'overflow_relations' => is_array($viewConfig['overflow_relations'] ?? null)
                ? $viewConfig['overflow_relations'] : [],
            'expanded_blocks' => is_array($viewConfig['expanded_blocks'] ?? null)
                ? $viewConfig['expanded_blocks'] : [],
            'zones_hydrated' => false,
            'hero' => $this->heroAndRail->buildHeroSummary(
                $safeRecord, $viewConfig, $owner, $parentLinks, $health, $kpis
            ),
            'module_relation_blocks' => [], 'pinned_relation_cards' => [],
            'portfolio_groups' => [], 'quick_create_pills' => [],
            'right_rail' => $this->buildRightRailMeta($moduleName, $recordId, $context, $guard, [], []),
            'timeline' => ['entries' => [], 'counts' => ['all' => 0]],
            'can_post_comment' => $this->canPostComments($context, $guard),
            'timeline_actions' => [],
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function hydratePortfolioZone(
        ?PDO $pdo, string $prefix, string $moduleName, int $recordId,
        array $record, PermissionContext $context, PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return ['portfolio_groups' => [], 'quick_create_pills' => [], 'oob_linked_count' => 0, 'hx_oob' => false];
        }
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard
        );
        [$groups, $quickCreatePills] = $this->groupClassifier->classifyPortfolioGroups(
            $moduleName, $recordId, $relations
        );

        return [
            'module_name' => $moduleName, 'record_id' => $recordId, 'portfolio_groups' => $groups,
            'quick_create_pills' => $quickCreatePills,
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
                'can_post_comment' => false, 'timeline_actions' => [],
            ];
        }
        $safeRecord = $this->filterReadableRecord($record, $moduleName, $context, $guard);
        $viewConfig = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $rollupMods = is_array($viewConfig['rollup_relations'] ?? null)
            ? array_values(array_filter($viewConfig['rollup_relations'], 'is_string')) : [];
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard, $rollupMods !== [] ? $rollupMods : null
        );
        $timeline = $this->timelineResolver->resolveUnifiedTimeline(
            new RecordTimelineAggregatorService($pdo, $prefix, $guard),
            $prefix, $moduleName, $recordId, $context, $relations, $rollupMods
        );

        return [
            'module_name' => $moduleName, 'record_id' => $recordId, 'timeline' => $timeline,
            'can_post_comment' => $this->canPostComments($context, $guard),
            'timeline_actions' => $this->buildTimelineActions($moduleName, $recordId, $safeRecord, $context, $guard),
            'hx_oob' => true,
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
        $safeRecord = $this->filterReadableRecord($record, $moduleName, $context, $guard);
        $parentLinks = $this->queryHelper->resolveParentEntityLinks(
            $pdo, $prefix, $safeRecord, $context, $guard, $moduleName
        );
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard, $railTargets
        );
        $tasks = $this->heroAndRail->extractUpcomingAndOverdueTasks($relations);
        $people = $this->heroAndRail->extractStakeholders($parentLinks, $relations);

        return [
            'module_name' => $moduleName, 'record_id' => $recordId,
            'right_rail' => $this->buildRightRailMeta($moduleName, $recordId, $context, $guard, $tasks, $people),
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
                'hx_oob' => false,
            ];
        }
        $viewCfg = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $hidden = is_array($viewCfg['hidden_blocks'] ?? null) ? $viewCfg['hidden_blocks'] : [];
        $expanded = is_array($viewCfg['expanded_blocks'] ?? null) ? $viewCfg['expanded_blocks'] : [];
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard
        );
        $tasks = in_array('system:upcoming_tasks', $hidden, true)
            ? [] : $this->heroAndRail->extractUpcomingAndOverdueTasks($relations);
        $rawBlocks = $this->groupClassifier->buildModuleRelationBlocks($moduleName, $recordId, $relations, $viewCfg);
        $moduleBlocks = $this->blockConfigApplier->apply($pdo, $prefix, $rawBlocks, $viewCfg, $context, $guard);

        return [
            'module_name' => $moduleName, 'record_id' => $recordId,
            'hidden_blocks' => $hidden, 'expanded_blocks' => $expanded,
            'module_relation_blocks' => $moduleBlocks, 'pinned_relation_cards' => $moduleBlocks,
            'portfolio_groups' => [], 'quick_create_pills' => [],
            'right_rail' => $this->buildRightRailMeta($moduleName, $recordId, $context, $guard, $tasks, []),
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

        $viewConfig = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $safeRecord = $this->filterReadableRecord($record, $moduleName, $context, $guard);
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
        $timeline = $this->timelineResolver->resolveUnifiedTimeline(
            new RecordTimelineAggregatorService($pdo, $prefix, $guard),
            $prefix, $moduleName, $recordId, $context, $relations, $rollupMods
        );

        $upcomingTasks = $this->heroAndRail->extractUpcomingAndOverdueTasks($relations);
        $peopleAndOrgs = $this->heroAndRail->extractStakeholders($parentLinks, $relations);
        [$groups, $quickCreatePills] = $this->groupClassifier->classifyPortfolioGroups(
            $moduleName, $recordId, $relations
        );
        $rawBlocks = $this->groupClassifier->buildModuleRelationBlocks(
            $moduleName, $recordId, $relations, $viewConfig
        );
        $moduleBlocks = $this->blockConfigApplier->apply($pdo, $prefix, $rawBlocks, $viewConfig, $context, $guard);
        $health = $this->heroAndRail->computeActivityHealth($upcomingTasks, $timeline['entries']);
        $kpis = $this->heroAndRail->buildHeroKpis(
            $safeRecord, $viewConfig, $relations, $upcomingTasks, $timeline['counts']['all']
        );

        return [
            'module_name' => $moduleName, 'record_id' => $recordId,
            'layout_archetype' => is_string($viewConfig['layout_archetype'] ?? null)
                ? $viewConfig['layout_archetype'] : 'crm_three_column',
            'hidden_blocks' => is_array($viewConfig['hidden_blocks'] ?? null) ? $viewConfig['hidden_blocks'] : [],
            'visible_fields' => is_array($viewConfig['visible_fields'] ?? null) ? $viewConfig['visible_fields'] : [],
            'has_explicit_visible_fields' => !empty($viewConfig['has_explicit_visible_fields']),
            'highlighted_fields' => is_array($viewConfig['highlighted_fields'] ?? null)
                ? $viewConfig['highlighted_fields'] : [],
            'fields_display_mode' => is_string($viewConfig['fields_display_mode'] ?? null)
                ? $viewConfig['fields_display_mode'] : '',
            'hide_empty_fields' => !empty($viewConfig['hide_empty_fields']),
            'hide_header_duplicates' => (bool) ($viewConfig['hide_header_duplicates'] ?? true),
            'highlighted_relations' => is_array($viewConfig['highlighted_relations'] ?? null)
                ? $viewConfig['highlighted_relations'] : [],
            'expanded_blocks' => is_array($viewConfig['expanded_blocks'] ?? null)
                ? $viewConfig['expanded_blocks'] : [],
            'zones_hydrated' => true,
            'hero' => $this->heroAndRail->buildHeroSummary(
                $safeRecord, $viewConfig, $owner, $parentLinks, $health, $kpis
            ),
            'module_relation_blocks' => $moduleBlocks, 'pinned_relation_cards' => $moduleBlocks,
            'portfolio_groups' => $groups, 'quick_create_pills' => $quickCreatePills,
            'right_rail'            => $this->buildRightRailMeta(
                $moduleName, $recordId, $context, $guard, $upcomingTasks, $peopleAndOrgs
            ),
            'timeline' => $timeline,
            'can_post_comment' => $this->canPostComments($context, $guard),
            'timeline_actions' => $this->buildTimelineActions(
                $moduleName, $recordId, $safeRecord, $context, $guard
            ),
        ];
    }

    /** @param array<string, mixed> $safeRecord @return array<string, mixed> */
    private function buildTimelineActions(
        string $mod, int $id, array $safeRecord, PermissionContext $ctx, PermissionGuard $guard,
    ): array {
        $email = trim((string) ($safeRecord['email'] ?? $safeRecord['work_email'] ?? ''));
        $phone = trim((string) ($safeRecord['phone'] ?? $safeRecord['mobile'] ?? $safeRecord['work_phone'] ?? ''));
        $canCal = $guard->canView($ctx, 'module', 'calendar') && $guard->canAction($ctx, 'create', 'calendar');
        $canDoc = $guard->canView($ctx, 'module', 'documents') && $guard->canAction($ctx, 'create', 'documents');
        $prefillField = self::CALENDAR_PREFILL_MAP[$mod] ?? 'related_party_ref';
        return [
            'can_comment'            => $this->canPostComments($ctx, $guard),
            'can_schedule'           => $canCal,
            'can_add_document'       => $canDoc,
            'schedule_prefill_field' => $prefillField,
            'document_prefill_field' => $prefillField === 'contact_ref' ? 'related_party_ref' : $prefillField,
            'schedule_prefill_value' => $mod . ':' . $id,
            'can_send_email'         => $guard->canView($ctx, 'module', 'webmail') || $email !== '',
            'recipient_email'        => $email,
            'recipient_phone'        => $phone,
        ];
    }

    private function buildRightRailMeta(
        string $mod, int $id, PermissionContext $ctx, PermissionGuard $guard,
        array $upcomingTasks, array $peopleAndOrgs,
    ): array {
        return [
            'upcoming_tasks'         => array_slice($upcomingTasks, 0, 6),
            'can_schedule'           => $guard->canView($ctx, 'module', 'calendar')
                && $guard->canAction($ctx, 'create', 'calendar'),
            'schedule_prefill_field' => self::CALENDAR_PREFILL_MAP[$mod] ?? 'related_party_ref',
            'schedule_prefill_value' => $mod . ':' . $id,
            'calendar_deep_url'      => '/calendar?view=calendar&regarding=' . rawurlencode($mod . ':' . $id),
            'people_and_orgs'        => array_slice($peopleAndOrgs, 0, 8),
        ];
    }

    private function canPostComments(PermissionContext $ctx, PermissionGuard $guard): bool
    {
        return $guard->canView($ctx, 'module', 'comments') && $guard->canAction($ctx, 'create', 'comments');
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

    /** @return array<string, mixed> */
    public function emptyWorkspace(string $moduleName, int $recordId): array
    {
        return [
            'module_name' => $moduleName, 'record_id' => $recordId, 'view_slug' => 'summary_360',
            'layout_archetype' => 'crm_three_column', 'hidden_blocks' => [], 'pinned_fields' => [],
            'visible_fields' => [], 'has_explicit_visible_fields' => false, 'highlighted_fields' => [],
            'fields_display_mode' => '', 'hide_empty_fields' => false, 'hide_header_duplicates' => true,
            'highlighted_relations' => [], 'zones_hydrated' => false,
            'hero' => [
                'status' => '', 'progress' => null, 'owner' => null, 'parent_links' => [],
                'health' => ['state' => 'idle', 'label' => 'No Next Step', 'color' => 'secondary',
                    'icon' => 'bi bi-circle'],
                'kpis' => [], 'email' => '', 'phone' => '',
            ],
            'module_relation_blocks' => [], 'pinned_relation_cards' => [],
            'portfolio_groups' => [], 'quick_create_pills' => [],
            'right_rail' => [
                'upcoming_tasks' => [], 'can_schedule' => false,
                'calendar_deep_url' => '/calendar', 'people_and_orgs' => [],
            ],
            'timeline' => ['entries' => [], 'counts' => ['all' => 0]],
            'can_post_comment' => false, 'timeline_actions' => [],
        ];
    }
}
