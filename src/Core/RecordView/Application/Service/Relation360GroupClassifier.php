<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;

/**
 * Classifies hydrated 360° relation descriptors into domain portfolio buckets
 * (`sales`, `operations`, `finance_docs`) and 0-count quick-create action pills.
 */
final readonly class Relation360GroupClassifier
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
        'reviews',
    ];

    private const array FINANCE_DOC_MODULES = [
        'proforma_invoices',
        'invoices',
        'cost_invoices',
        'invoice_payments',
        'bank_accounts',
        'contracts',
        'documents',
    ];

    /**
     * @param list<array<string, mixed>> $relations
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    public function classifyPortfolioGroups(string $parentMod, int $parentId, array $relations): array
    {
        $buckets = [
            'sales'        => ['title' => 'Sales & Offer', 'icon' => 'bi bi-bag-check', 'tabs' => []],
            'operations'   => ['title' => 'Delivery & Support', 'icon' => 'bi bi-layers', 'tabs' => []],
            'finance_docs' => ['title' => 'Finance & Documents', 'icon' => 'bi bi-receipt', 'tabs' => []],
        ];
        $quickCreate = [];

        $defaultLimit = max(3, min(25, RuntimeSettingResolver::getInt('record_360_relation_default_limit')));
        $allowedLimits = array_values(array_unique([3, 5, 10, 15, 25, $defaultLimit]));
        sort($allowedLimits);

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
            $pool = is_array($enriched['all_items'] ?? null) ? $enriched['all_items'] : ($enriched['items'] ?? []);
            $enriched['paged_items'] = array_slice($pool, 0, max(10, $defaultLimit));
            $enriched['items'] = array_slice($pool, 0, $defaultLimit);
            $enriched['page_limit'] = $defaultLimit;
            $enriched['allowed_limits'] = $allowedLimits;
            $buckets[$this->resolveBucketKey($tMod)]['tabs'][] = $enriched;
        }

        return [$this->finalizePortfolioBuckets($buckets), $quickCreate];
    }

    /**
     * Builds unified right-column 1:1 Module Relation Blocks (including `calendar`, `emails`, `comments`,
     * `contacts`, and 0-count full modules with `+` create), excluding only user-hidden blocks.
     *
     * @param list<array<string, mixed>> $relations
     * @param array<string, mixed>       $effectiveConfig
     * @return list<array<string, mixed>>
     */
    public function buildModuleRelationBlocks(
        string $parentMod,
        int $parentId,
        array $relations,
        array $effectiveConfig = [],
    ): array {
        $pinnedOrder = is_array($effectiveConfig['pinned_relations'] ?? null)
            ? $effectiveConfig['pinned_relations']
            : RecordSectionBlockRegistry::DEFAULT_PINNED_RELATIONS;
        $highlightedRels = is_array($effectiveConfig['highlighted_relations'] ?? null)
            ? $effectiveConfig['highlighted_relations'] : [];
        $hiddenBlocks = is_array($effectiveConfig['hidden_blocks'] ?? null) ? $effectiveConfig['hidden_blocks'] : [];
        $seen = [];
        $blocks = [];

        foreach ($relations as $rel) {
            $tMod = strtolower(trim((string) ($rel['target_module'] ?? '')));
            $blockKey = 'relation:' . $tMod;
            if ($tMod === '' || isset($seen[$tMod]) || in_array($blockKey, $hiddenBlocks, true)) {
                continue;
            }
            $seen[$tMod] = true;
            $enriched = $this->enrichRelationUrls($parentMod, $parentId, $rel);
            $isSpotlight = in_array($tMod, $highlightedRels, true);
            $enriched['is_highlighted'] = $isSpotlight;
            $rawItems = is_array($enriched['items'] ?? null) ? $enriched['items'] : [];
            $enriched['items'] = array_slice($rawItems, 0, 5);
            $blocks[] = $enriched;
        }
        $prioritizeNonEmpty = empty($effectiveConfig['has_explicit_pinned']);
        $this->sortPinnedCards($blocks, $pinnedOrder, $highlightedRels, $prioritizeNonEmpty);

        return $blocks;
    }

    /**
     * Splits hydrated relations into standalone pinned relation cards (e.g. Orders, Deliveries, Opportunities),
     * remaining grouped `auto_portfolio` buckets, and 0-count quick-create action pills.
     *
     * @param list<array<string, mixed>> $relations
     * @param array<string, mixed>       $effectiveConfig
     * @return array{
     *     0: list<array<string, mixed>>,
     *     1: list<array<string, mixed>>,
     *     2: list<array<string, mixed>>
     * }
     */
    public function splitPinnedAndPortfolioRelations(
        string $parentMod,
        int $parentId,
        array $relations,
        array $effectiveConfig = [],
    ): array {
        $pinnedTargets = is_array($effectiveConfig['pinned_relations'] ?? null)
            ? $effectiveConfig['pinned_relations']
            : RecordSectionBlockRegistry::DEFAULT_PINNED_RELATIONS;
        $hiddenBlocks = is_array($effectiveConfig['hidden_blocks'] ?? null) ? $effectiveConfig['hidden_blocks'] : [];

        $pinnedCards = [];
        $remaining = [];
        $quickCreate = [];

        foreach ($relations as $rel) {
            $routed = $this->classifyRelationTarget($parentMod, $parentId, $rel, $effectiveConfig, $pinnedTargets);
            if ($routed['bucket'] === 'pinned') {
                $pinnedCards[] = $routed['item'];
            } elseif ($routed['bucket'] === 'remaining') {
                $remaining[] = $routed['item'];
            } elseif ($routed['bucket'] === 'pill') {
                $quickCreate[] = $routed['item'];
            }
        }

        $this->sortPinnedCards($pinnedCards, $pinnedTargets);
        [$autoGroups, $autoPills] = in_array('system:auto_portfolio', $hiddenBlocks, true)
            ? [[], []]
            : $this->classifyPortfolioGroups($parentMod, $parentId, $remaining);

        return [$pinnedCards, $autoGroups, [...$quickCreate, ...$autoPills]];
    }

    /**
     * @param array<string, mixed> $rel
     * @param array<string, mixed> $cfg
     * @param list<string>         $pinnedTargets
     * @return array{bucket: string, item: array<string, mixed>}
     */
    private function classifyRelationTarget(
        string $parentMod,
        int $parentId,
        array $rel,
        array $cfg,
        array $pinnedTargets,
    ): array {
        $hiddenBlocks = is_array($cfg['hidden_blocks'] ?? null) ? $cfg['hidden_blocks'] : [];
        $tMod = strtolower(trim((string) ($rel['target_module'] ?? '')));
        $blockKey = 'relation:' . $tMod;
        if ($this->isExcludedFromPortfolio($tMod) || in_array($blockKey, $hiddenBlocks, true)) {
            return ['bucket' => 'skip', 'item' => []];
        }
        if (!in_array($tMod, $pinnedTargets, true)) {
            return ['bucket' => 'remaining', 'item' => $rel];
        }

        $displayModes = is_array($cfg['display_modes'] ?? null) ? $cfg['display_modes'] : [];
        $emptyBehaviors = is_array($cfg['empty_behaviors'] ?? null) ? $cfg['empty_behaviors'] : [];
        $enriched = $this->enrichRelationUrls($parentMod, $parentId, $rel);
        $enriched['display_mode'] = (string) ($displayModes[$blockKey] ?? 'cards');
        $emptyMode = (string) ($emptyBehaviors[$blockKey] ?? 'pill');

        if ((int) ($enriched['total_count'] ?? 0) === 0 && $emptyMode !== 'card') {
            $pill = $this->buildQuickCreatePill($parentId, $enriched);
            $result = $pill !== null ? ['bucket' => 'pill', 'item' => $pill] : ['bucket' => 'skip', 'item' => []];
        } else {
            $result = ['bucket' => 'pinned', 'item' => $enriched];
        }

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $pinnedCards
     * @param list<string>               $pinnedTargets
     * @param list<string>               $highlightedRels
     */
    private function sortPinnedCards(
        array &$pinnedCards,
        array $pinnedTargets,
        array $highlightedRels = [],
        bool $prioritizeNonEmpty = false,
    ): void {
        usort(
            $pinnedCards,
            fn(array $a, array $b): int => $this->compareRelationBlocks(
                $a, $b, $pinnedTargets, $highlightedRels, $prioritizeNonEmpty
            )
        );
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @param list<string>         $pinnedTargets
     * @param list<string>         $highlightedRels
     */
    private function compareRelationBlocks(
        array $a,
        array $b,
        array $pinnedTargets,
        array $highlightedRels,
        bool $prioritizeNonEmpty,
    ): int {
        $nonEmptyDiff = $prioritizeNonEmpty ? $this->compareNonEmptyPriority($a, $b) : 0;
        if ($nonEmptyDiff !== 0) {
            return $nonEmptyDiff;
        }
        $modA = (string) ($a['target_module'] ?? '');
        $modB = (string) ($b['target_module'] ?? '');
        $rankA = $this->resolvePinnedRank($modA, $pinnedTargets);
        $rankB = $this->resolvePinnedRank($modB, $pinnedTargets);
        if ($rankA < 999 && $rankB < 999) {
            return $rankA <=> $rankB;
        }
        $hlDiff = $this->resolveHighlightRank($modA, $highlightedRels)
            <=> $this->resolveHighlightRank($modB, $highlightedRels);

        return $hlDiff !== 0 ? $hlDiff : ($rankA <=> $rankB);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function compareNonEmptyPriority(array $a, array $b): int
    {
        $rankA = ((int) ($a['total_count'] ?? 0) > 0) ? 0 : 1;
        $rankB = ((int) ($b['total_count'] ?? 0) > 0) ? 0 : 1;

        return $rankA <=> $rankB;
    }

    /** @param list<string> $pinnedTargets */
    private function resolvePinnedRank(string $moduleName, array $pinnedTargets): int
    {
        $pos = array_search($moduleName, $pinnedTargets, true);

        return is_int($pos) ? $pos : 999;
    }

    /** @param list<string> $highlightedRels */
    private function resolveHighlightRank(string $moduleName, array $highlightedRels): int
    {
        return in_array($moduleName, $highlightedRels, true) ? 0 : 1;
    }

    private function isExcludedFromPortfolio(string $targetMod): bool
    {
        return in_array($targetMod, RecordSectionBlockRegistry::PORTFOLIO_STREAM_MODULES, true)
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
        $isMm = strtoupper((string) ($rel['relation_type'] ?? '1:M')) === 'M:M';
        $route = rtrim((string) ($rel['route_url'] ?? ('/' . $tMod)), '/');
        $mmCreate = '&source_module=' . rawurlencode($parentMod) . '&source_id=' . $parentId;
        $fkCreate = $fk !== '' ? ('&' . rawurlencode($fk) . '=' . $parentId) : '';
        $rel['create_url'] = $route . '/create?modal=1' . ($isMm ? $mmCreate : $fkCreate);
        $rel['list_url'] = $route . ((!$isMm && $fk !== '') ? ('?' . rawurlencode($fk) . '=' . $parentId) : '');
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
}
