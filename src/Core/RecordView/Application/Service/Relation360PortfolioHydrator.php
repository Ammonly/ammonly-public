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
 * `quick_create_pills`, `right_rail`, and `timeline`) purely from relation metadata.
 */
final readonly class Relation360PortfolioHydrator
{
    private const array SALES_MODULES = [
        'opportunities',
        'quotes',
        'orders',
        'products',
        'services',
        'sold_items',
        'inquiries',
        'carts',
    ];

    private const array FINANCE_DOC_MODULES = [
        'contracts',
        'invoices',
        'cost_invoices',
        'documents',
    ];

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

    public function __construct(
        ?Relation360RecordQueryHelper $queryHelper = null,
        ?RecordTimelineRollupResolver $timelineResolver = null,
        ?Relation360HeroAndRailBuilder $heroAndRail = null,
    ) {
        $this->queryHelper = $queryHelper ?? new Relation360RecordQueryHelper();
        $this->timelineResolver = $timelineResolver ?? new RecordTimelineRollupResolver();
        $this->heroAndRail = $heroAndRail ?? new Relation360HeroAndRailBuilder();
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
        $relations = $this->queryHelper->fetchAuthorizedRelations(
            $pdo,
            $prefix,
            $moduleName,
            $recordId,
            $context,
            $guard
        );
        $parentLinks = $this->queryHelper->resolveParentEntityLinks($pdo, $prefix, $record, $context, $guard);
        $owner = $this->queryHelper->resolveOwnerSummary($pdo, $prefix, (int) ($record['owner'] ?? 0));

        $rollupMods = is_array($viewConfig['rollup_relations'] ?? null)
            ? array_values(array_filter($viewConfig['rollup_relations'], 'is_string'))
            : [];
        $timeline = $this->timelineResolver->resolveUnifiedTimeline(
            new RecordTimelineAggregatorService($pdo, $prefix, $guard),
            $prefix,
            $moduleName,
            $recordId,
            $context,
            $relations,
            $rollupMods
        );

        $upcomingTasks = $this->heroAndRail->extractUpcomingAndOverdueTasks($relations);
        $peopleAndOrgs = $this->heroAndRail->extractStakeholders($parentLinks, $relations);
        [$groups, $quickCreatePills] = $this->classifyPortfolioGroups($moduleName, $recordId, $relations);
        $health = $this->heroAndRail->computeActivityHealth($upcomingTasks, $timeline['entries']);
        $kpis = $this->heroAndRail->buildHeroKpis(
            $record,
            $viewConfig,
            $relations,
            $upcomingTasks,
            $timeline['counts']['all']
        );

        return [
            'module_name'        => $moduleName,
            'record_id'          => $recordId,
            'hero'               => $this->heroAndRail->buildHeroSummary(
                $record,
                $viewConfig,
                $owner,
                $parentLinks,
                $health,
                $kpis
            ),
            'portfolio_groups'   => $groups,
            'quick_create_pills' => $quickCreatePills,
            'right_rail'         => [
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
            ],
            'timeline'           => $timeline,
            'can_post_comment'   => $guard->canView($context, 'module', 'comments')
                && $guard->canAction($context, 'create', 'comments'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $relations
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function classifyPortfolioGroups(string $parentMod, int $parentId, array $relations): array
    {
        $buckets = [
            'sales'        => ['title' => 'Sales & Offer', 'icon' => 'bi bi-bag-check', 'tabs' => []],
            'operations'   => ['title' => 'Delivery & Support', 'icon' => 'bi bi-layers', 'tabs' => []],
            'finance_docs' => ['title' => 'Finance & Documents', 'icon' => 'bi bi-receipt', 'tabs' => []],
        ];
        $quickCreate = [];

        foreach ($relations as $rel) {
            $tMod = (string) ($rel['target_module'] ?? '');
            if ($this->isExcludedFromPortfolio($tMod)) {
                continue;
            }
            $enriched = $this->enrichRelationUrls($parentMod, $parentId, $rel);
            if ((int) ($enriched['total_count'] ?? 0) === 0) {
                $pill = $this->buildQuickCreatePill($parentId, $enriched);
                if ($pill !== null) {
                    $quickCreate[] = $pill;
                }
                continue;
            }
            $buckets[$this->resolveBucketKey($tMod)]['tabs'][] = $enriched;
        }

        return [$this->finalizePortfolioBuckets($buckets), $quickCreate];
    }

    private function isExcludedFromPortfolio(string $targetMod): bool
    {
        return $targetMod === 'calendar'
            || in_array($targetMod, Relation360HeroAndRailBuilder::STAKEHOLDER_MODULES, true);
    }

    private function resolveBucketKey(string $targetMod): string
    {
        if (in_array($targetMod, self::SALES_MODULES, true)) {
            return 'sales';
        }

        return in_array($targetMod, self::FINANCE_DOC_MODULES, true) ? 'finance_docs' : 'operations';
    }

    /**
     * @param array<string, mixed> $rel
     * @return array<string, mixed>
     */
    private function enrichRelationUrls(string $parentMod, int $parentId, array $rel): array
    {
        $tMod = (string) ($rel['target_module'] ?? '');
        $fk = (string) ($rel['target_field_key'] ?? '');
        $route = rtrim((string) ($rel['route_url'] ?? ('/' . $tMod)), '/');
        $fkSuffix = $fk !== '' ? ('&' . rawurlencode($fk) . '=' . $parentId) : '';
        $rel['create_url'] = $route . '/create?modal=1' . $fkSuffix;
        $rel['list_url'] = $route . ($fk !== '' ? ('?' . rawurlencode($fk) . '=' . $parentId) : '');
        $rel['parent_module'] = $parentMod;

        return $rel;
    }

    /**
     * @param array<string, mixed> $rel
     * @return array<string, mixed>|null
     */
    private function buildQuickCreatePill(int $parentId, array $rel): ?array
    {
        if (empty($rel['can_create'])) {
            return null;
        }

        return [
            'label'         => (string) $rel['label'],
            'icon_class'    => (string) $rel['icon_class'],
            'target_module' => (string) $rel['target_module'],
            'create_url'    => (string) $rel['create_url'],
            'prefill_field' => (string) ($rel['target_field_key'] ?? ''),
            'prefill_value' => $parentId,
        ];
    }

    /**
     * @param array<string, array{title: string, icon: string, tabs: list<array<string, mixed>>}> $buckets
     * @return list<array<string, mixed>>
     */
    private function finalizePortfolioBuckets(array $buckets): array
    {
        $groups = [];
        foreach ($buckets as $key => $bucket) {
            if ($bucket['tabs'] !== []) {
                $groups[] = [
                    'key'         => $key,
                    'title'       => $bucket['title'],
                    'icon'        => $bucket['icon'],
                    'total_items' => array_sum(array_column($bucket['tabs'], 'total_count')),
                    'tabs'        => $bucket['tabs'],
                ];
            }
        }

        return $groups;
    }

    /** @return array<string, mixed> */
    public function emptyWorkspace(string $moduleName, int $recordId): array
    {
        return [
            'module_name'        => $moduleName,
            'record_id'          => $recordId,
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
