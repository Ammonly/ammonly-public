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
 * Coordinates the structured 4-Zone 360° Record Workspace (`hero`, `portfolio_groups`,
 * `quick_create_pills`, `right_rail`, and `timeline`) via lightweight shell and per-zone hydrators.
 */
final readonly class Relation360PortfolioHydrator
{
    private const array CALENDAR_PREFILL_MAP = [
        'companies' => 'company_id',
        'contacts'  => 'contact_id',
        'projects'  => 'project_id',
        'tickets'   => 'ticket_id',
        'contracts' => 'contract_id',
    ];

    private Relation360RecordQueryHelper $queryHelper;
    private Relation360HeroAndRailBuilder $heroAndRail;
    private RecordTimelineRollupResolver $timelineResolver;
    private Relation360GroupClassifier $groupClassifier;

    public function __construct(
        ?Relation360RecordQueryHelper $queryHelper = null,
        ?RecordTimelineRollupResolver $timelineResolver = null,
        ?Relation360HeroAndRailBuilder $heroAndRail = null,
        ?Relation360GroupClassifier $groupClassifier = null,
    ) {
        $this->queryHelper = $queryHelper ?? new Relation360RecordQueryHelper();
        $this->timelineResolver = $timelineResolver ?? new RecordTimelineRollupResolver();
        $this->heroAndRail = $heroAndRail ?? new Relation360HeroAndRailBuilder();
        $this->groupClassifier = $groupClassifier ?? new Relation360GroupClassifier();
    }

    /**
     * Hydrates ONLY the lightweight Zone 1 Hero shell (parent entity links via RecordSecurityRowReader,
     * owner summary, and initial KPI placeholders) with zero 1:M/M:M relation, timeline, or checklist queries.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function hydrateHeroShell(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return $this->emptyWorkspace($moduleName, $recordId);
        }

        $viewConfig = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $safeRecord = $this->filterReadableRecord($record, $moduleName, $context, $guard);
        $parentLinks = $this->queryHelper->resolveParentEntityLinks(
            $pdo, $prefix, $safeRecord, $context, $guard, $moduleName
        );
        $owner = $this->queryHelper->resolveOwnerSummary(
            $pdo, $prefix, (int) ($record['owner'] ?? 0), $context, $guard, $moduleName
        );
        $health = [
            'state' => 'active',
            'label' => 'Active',
            'color' => 'secondary',
            'icon'  => 'bi bi-circle',
        ];
        $kpis = $this->heroAndRail->buildHeroShellKpis($safeRecord, $viewConfig);

        return [
            'module_name'        => $moduleName,
            'record_id'          => $recordId,
            'zones_hydrated'     => false,
            'hero'               => $this->heroAndRail->buildHeroSummary(
                $safeRecord, $viewConfig, $owner, $parentLinks, $health, $kpis
            ),
            'portfolio_groups'   => [],
            'quick_create_pills' => [],
            'right_rail'         => $this->buildRightRailMeta($moduleName, $recordId, $context, $guard, [], []),
            'timeline'           => ['entries' => [], 'counts' => ['all' => 0]],
            'can_post_comment'   => $guard->canView($context, 'module', 'comments')
                && $guard->canAction($context, 'create', 'comments'),
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function hydratePortfolioZone(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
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
        $totalLinked = array_sum(array_map(static fn(array $r): int => (int) ($r['total_count'] ?? 0), $relations));

        return [
            'module_name'        => $moduleName,
            'record_id'          => $recordId,
            'portfolio_groups'   => $groups,
            'quick_create_pills' => $quickCreatePills,
            'oob_linked_count'   => $totalLinked,
            'hx_oob'             => true,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function hydrateTimelineZone(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        if ($pdo === null || $moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return ['timeline' => ['entries' => [], 'counts' => ['all' => 0]], 'can_post_comment' => false];
        }
        $viewConfig = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $rollupMods = is_array($viewConfig['rollup_relations'] ?? null)
            ? array_values(array_filter($viewConfig['rollup_relations'], 'is_string'))
            : [];
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo, $prefix, $moduleName, $recordId, $context, $guard, $rollupMods !== [] ? $rollupMods : null
        );
        $timeline = $this->timelineResolver->resolveUnifiedTimeline(
            new RecordTimelineAggregatorService($pdo, $prefix, $guard),
            $prefix, $moduleName, $recordId, $context, $relations, $rollupMods
        );

        return [
            'module_name'      => $moduleName,
            'record_id'        => $recordId,
            'timeline'         => $timeline,
            'can_post_comment' => $guard->canView($context, 'module', 'comments')
                && $guard->canAction($context, 'create', 'comments'),
            'hx_oob'           => true,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function hydrateRightRailZone(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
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
        $upcomingTasks = $this->heroAndRail->extractUpcomingAndOverdueTasks($relations);
        $peopleAndOrgs = $this->heroAndRail->extractStakeholders($parentLinks, $relations);

        return [
            'module_name'            => $moduleName,
            'record_id'              => $recordId,
            'right_rail'             => $this->buildRightRailMeta(
                $moduleName, $recordId, $context, $guard, $upcomingTasks, $peopleAndOrgs
            ),
            'oob_open_actions_count' => count($upcomingTasks),
            'hx_oob'                 => true,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function hydrateWorkspace(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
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
            ? array_values(array_filter($viewConfig['rollup_relations'], 'is_string'))
            : [];
        $timeline = $this->timelineResolver->resolveUnifiedTimeline(
            new RecordTimelineAggregatorService($pdo, $prefix, $guard),
            $prefix, $moduleName, $recordId, $context, $relations, $rollupMods
        );

        $upcomingTasks = $this->heroAndRail->extractUpcomingAndOverdueTasks($relations);
        $peopleAndOrgs = $this->heroAndRail->extractStakeholders($parentLinks, $relations);
        [$groups, $quickCreatePills] = $this->groupClassifier->classifyPortfolioGroups(
            $moduleName, $recordId, $relations
        );
        $health = $this->heroAndRail->computeActivityHealth($upcomingTasks, $timeline['entries']);
        $kpis = $this->heroAndRail->buildHeroKpis(
            $safeRecord, $viewConfig, $relations, $upcomingTasks, $timeline['counts']['all']
        );

        return [
            'module_name'        => $moduleName,
            'record_id'          => $recordId,
            'zones_hydrated'     => true,
            'hero'               => $this->heroAndRail->buildHeroSummary(
                $safeRecord, $viewConfig, $owner, $parentLinks, $health, $kpis
            ),
            'portfolio_groups'   => $groups,
            'quick_create_pills' => $quickCreatePills,
            'right_rail'         => $this->buildRightRailMeta(
                $moduleName, $recordId, $context, $guard, $upcomingTasks, $peopleAndOrgs
            ),
            'timeline'           => $timeline,
            'can_post_comment'   => $guard->canView($context, 'module', 'comments')
                && $guard->canAction($context, 'create', 'comments'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $upcomingTasks
     * @param list<array<string, mixed>> $peopleAndOrgs
     * @return array<string, mixed>
     */
    private function buildRightRailMeta(
        string $moduleName,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
        array $upcomingTasks,
        array $peopleAndOrgs,
    ): array {
        return [
            'upcoming_tasks'         => array_slice($upcomingTasks, 0, 6),
            'can_schedule'           => $guard->canView($context, 'module', 'calendar')
                && $guard->canAction($context, 'create', 'calendar'),
            'schedule_prefill_field' => self::CALENDAR_PREFILL_MAP[$moduleName] ?? 'related_party_ref',
            'schedule_prefill_value' => isset(self::CALENDAR_PREFILL_MAP[$moduleName])
                ? (string) $recordId
                : ($moduleName . ':' . $recordId),
            'calendar_deep_url'      => '/calendar?view=calendar&regarding='
                . rawurlencode($moduleName . ':' . $recordId),
            'people_and_orgs'        => array_slice($peopleAndOrgs, 0, 8),
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function filterReadableRecord(
        array $record,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $filtered = [];
        foreach ($record as $key => $val) {
            $isSystemMeta = $key === 'id' || $key === '_record_view_config';
            if ($isSystemMeta || $guard->canField($context, $moduleName, $key, 'read')) {
                $filtered[$key] = $val;
            }
        }

        return $filtered;
    }

    /** @return array<string, mixed> */
    public function emptyWorkspace(string $moduleName, int $recordId): array
    {
        return [
            'module_name'        => $moduleName,
            'record_id'          => $recordId,
            'zones_hydrated'     => false,
            'hero'               => [
                'status'       => '',
                'progress'     => null,
                'owner'        => null,
                'parent_links' => [],
                'health'       => [
                    'state' => 'idle',
                    'label' => 'No Next Step',
                    'color' => 'secondary',
                    'icon'  => 'bi bi-circle',
                ],
                'kpis'         => [],
                'email'        => '',
                'phone'        => '',
            ],
            'portfolio_groups'   => [],
            'quick_create_pills' => [],
            'right_rail'         => [
                'upcoming_tasks'    => [],
                'can_schedule'      => false,
                'calendar_deep_url' => '/calendar',
                'people_and_orgs'   => [],
            ],
            'timeline'           => ['entries' => [], 'counts' => ['all' => 0]],
            'can_post_comment'   => false,
        ];
    }
}
