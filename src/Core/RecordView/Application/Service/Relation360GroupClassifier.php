<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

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
        'contracts',
        'invoices',
        'cost_invoices',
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
}
