<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\PageNodeInterface;
use App\Core\Content\Domain\Model\DirectoryCardItemDto;
use App\Core\Content\Domain\Model\MenuPresentationParamsDto;

/**
 * Tier-agnostic Editorial Blog, Tag Taxonomy, Chronological Archive, Directory Card,
 * and RFC-6350 vCard Enricher usable across all 4 tiers (`p_`, `h_`, `c_`, `s_`).
 */
final readonly class BlogEditorialEnricher
{
    private const int WORDS_PER_MINUTE = 200;

    public static function estimateReadingMinutes(string $htmlContent): int
    {
        $plain = trim(strip_tags($htmlContent));
        if ($plain === '') {
            return 1;
        }
        $words = preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);
        $count = is_array($words) ? count($words) : 0;

        return max(1, (int) ceil($count / self::WORDS_PER_MINUTE));
    }

    public static function slugifyTag(string $tag): string
    {
        $lower = mb_strtolower(trim($tag), 'UTF-8');
        if (function_exists('transliterator_transliterate')) {
            $ascii = (string) transliterator_transliterate('Any-Latin; Latin-ASCII', $lower);
        } else {
            $conv = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $lower);
            $ascii = is_string($conv) && $conv !== '' ? $conv : $lower;
        }
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii));

        return trim($slug, '-') ?: 'tag';
    }

    /**
     * Splits a category/featured article stream into `Leading`, `Intro`, and `Links` slices
     * with deterministic pagination metadata.
     *
     * @param list<PageNodeInterface> $articles
     * @return array{
     *     leading_items: list<PageNodeInterface>,
     *     intro_items: list<PageNodeInterface>,
     *     link_items: list<PageNodeInterface>,
     *     page_items: list<PageNodeInterface>,
     *     reading_minutes: array<int, int>,
     *     pagination: array{
     *         page: int, per_page: int, total_items: int, total_pages: int, has_prev: bool, has_next: bool
     *     }
     * }
     */
    public function paginateBlogCollection(
        array $articles,
        MenuPresentationParamsDto $params,
        int $currentPage = 1,
    ): array {
        $filtered = $params->tagFilter !== null
            ? $this->filterByTag($articles, $params->tagFilter)
            : array_values($articles);
        $total = count($filtered);
        $leadCap = $params->leadingCount;
        $introCap = $params->introCount;
        $linksCap = $params->linksCount;
        $firstPageSize = max(1, $leadCap + $introCap + $linksCap);
        $nextPageSize = max(1, $introCap + $linksCap);

        $totalPages = $total <= $firstPageSize
            ? 1
            : 1 + (int) ceil(($total - $firstPageSize) / $nextPageSize);
        $page = max(1, min($currentPage, $totalPages));

        if ($page === 1) {
            $slice = array_slice($filtered, 0, $firstPageSize);
            $leading = array_slice($slice, 0, $leadCap);
            $intro = array_slice($slice, $leadCap, $introCap);
            $links = $linksCap > 0 ? array_slice($slice, $leadCap + $introCap, $linksCap) : [];
        } else {
            $offset = $firstPageSize + (($page - 2) * $nextPageSize);
            $slice = array_slice($filtered, $offset, $nextPageSize);
            $leading = [];
            $intro = array_slice($slice, 0, $introCap);
            $links = $linksCap > 0 ? array_slice($slice, $introCap, $linksCap) : [];
        }

        $readingMap = [];
        foreach ($slice as $art) {
            $readingMap[$art->pageId()] = self::estimateReadingMinutes($art->pageContent());
        }

        return [
            'leading_items'   => $leading,
            'intro_items'     => $intro,
            'link_items'      => $links,
            'page_items'      => $slice,
            'reading_minutes' => $readingMap,
            'pagination'      => [
                'page'        => $page,
                'per_page'    => $page === 1 ? $firstPageSize : $nextPageSize,
                'total_items' => $total,
                'total_pages' => $totalPages,
                'has_prev'    => $page > 1,
                'has_next'    => $page < $totalPages,
            ],
        ];
    }

    /**
     * Resolves Previous / Next article within the same category and top Related articles by shared tags/category.
     *
     * @param list<PageNodeInterface> $accessiblePool
     * @return array{
     *     prev_article: ?PageNodeInterface,
     *     next_article: ?PageNodeInterface,
     *     related_articles: list<PageNodeInterface>,
     *     reading_time_minutes: int
     * }
     */
    public function resolveAdjacentAndRelated(
        PageNodeInterface $current,
        array $accessiblePool,
        int $relatedLimit = 3,
    ): array {
        $sameCat = array_values(array_filter(
            $accessiblePool,
            static fn(PageNodeInterface $p): bool => $current->pageCategoryId() !== null
                && $p->pageCategoryId() === $current->pageCategoryId()
        ));
        $prev = null;
        $next = null;
        foreach ($sameCat as $idx => $item) {
            if ($item->pageId() === $current->pageId()) {
                $prev = $sameCat[$idx - 1] ?? null;
                $next = $sameCat[$idx + 1] ?? null;
                break;
            }
        }

        $currentTags = array_map(static fn(string $t): string => mb_strtolower($t, 'UTF-8'), $current->pageTags());
        $scored = [];
        foreach ($accessiblePool as $cand) {
            if ($cand->pageId() === $current->pageId()) {
                continue;
            }
            $candTags = array_map(static fn(string $t): string => mb_strtolower($t, 'UTF-8'), $cand->pageTags());
            $sharedTags = count(array_intersect($currentTags, $candTags));
            $sameCategoryScore = ($current->pageCategoryId() !== null
                && $cand->pageCategoryId() === $current->pageCategoryId()) ? 1 : 0;
            $score = ($sharedTags * 3) + $sameCategoryScore;
            if ($score > 0) {
                $scored[] = ['score' => $score, 'page' => $cand];
            }
        }
        usort($scored, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        $related = array_map(
            static fn(array $entry): PageNodeInterface => $entry['page'],
            array_slice($scored, 0, max(1, $relatedLimit))
        );

        return [
            'prev_article'         => $prev,
            'next_article'         => $next,
            'related_articles'     => $related,
            'reading_time_minutes' => self::estimateReadingMinutes($current->pageContent()),
        ];
    }

    /**
     * Builds the `List All Tags` frequency index and filters matching articles when `$activeTag` is given.
     *
     * @param list<PageNodeInterface> $accessiblePages
     * @return array{
     *     active_tag: ?string,
     *     tag_cloud: list<array{label: string, slug: string, count: int}>,
     *     matched_articles: list<PageNodeInterface>
     * }
     */
    public function filterAndAggregateTags(array $accessiblePages, ?string $activeTag = null): array
    {
        $counts = [];
        $labels = [];
        foreach ($accessiblePages as $page) {
            foreach ($page->pageTags() as $tag) {
                $slug = self::slugifyTag($tag);
                $counts[$slug] = ($counts[$slug] ?? 0) + 1;
                $labels[$slug] ??= $tag;
            }
        }
        arsort($counts);
        $cloud = [];
        foreach ($counts as $slug => $cnt) {
            $cloud[] = ['label' => $labels[$slug], 'slug' => $slug, 'count' => $cnt];
        }

        $cleanActive = $activeTag !== null && trim($activeTag) !== '' ? trim($activeTag) : null;
        $matched = $cleanActive !== null ? $this->filterByTag($accessiblePages, $cleanActive) : [];
        $resolvedLabel = $cleanActive !== null ? ($labels[self::slugifyTag($cleanActive)] ?? $cleanActive) : null;

        return [
            'active_tag'       => $resolvedLabel,
            'tag_cloud'        => $cloud,
            'matched_articles' => $matched,
        ];
    }

    /**
     * Groups articles chronologically by `Year-Month` with optional year/month filtering.
     *
     * @param list<PageNodeInterface> $accessiblePages
     * @return array{
     *     periods: list<array{year: int, month: int, key: string, count: int}>,
     *     groups: list<array{key: string, year: int, month: int, items: list<PageNodeInterface>}>
     * }
     */
    public function groupArchiveByYearMonth(
        array $accessiblePages,
        ?int $filterYear = null,
        ?int $filterMonth = null,
    ): array {
        $periodCounts = [];
        $buckets = [];
        foreach ($accessiblePages as $page) {
            $rawDate = $page->pagePublishUp() ?? $page->pageCreatedAt() ?? '';
            $ts = $rawDate !== '' ? strtotime($rawDate) : false;
            if ($ts === false) {
                continue;
            }
            $yr = (int) date('Y', $ts);
            $mo = (int) date('n', $ts);
            $key = sprintf('%04d-%02d', $yr, $mo);
            $prevCnt = $periodCounts[$key]['count'] ?? 0;
            $periodCounts[$key] = ['year' => $yr, 'month' => $mo, 'key' => $key, 'count' => $prevCnt + 1];
            if (($filterYear === null || $filterYear === $yr) && ($filterMonth === null || $filterMonth === $mo)) {
                $buckets[$key]['year'] = $yr;
                $buckets[$key]['month'] = $mo;
                $buckets[$key]['key'] = $key;
                $buckets[$key]['items'][] = $page;
            }
        }
        krsort($periodCounts);
        krsort($buckets);

        return [
            'periods' => array_values($periodCounts),
            'groups'  => array_values($buckets),
        ];
    }

    /**
     * Converts CMS pages (with optional JSON metadata in `layout_config_json`) into `DirectoryCardItemDto` items.
     *
     * @param list<PageNodeInterface> $pages
     * @param array<int, string>      $articleUrls
     * @return list<DirectoryCardItemDto>
     */
    public function mapPagesToDirectoryCards(array $pages, array $articleUrls = []): array
    {
        $cards = [];
        foreach ($pages as $page) {
            $cards[] = self::mapSinglePageToDirectoryCard($page, $articleUrls[$page->pageId()] ?? null);
        }

        return $cards;
    }

    private static function mapSinglePageToDirectoryCard(
        PageNodeInterface $page,
        ?string $detailUrl,
    ): DirectoryCardItemDto {
        $row = $page->toAccessRow();
        $rawCfg = $row['layout_config_json'] ?? null;
        $decoded = is_string($rawCfg) && trim($rawCfg) !== '' ? json_decode($rawCfg, true) : null;
        $cfgMap = is_array($decoded) ? $decoded : [];
        $str = static fn(array $m, string $k): ?string => isset($m[$k]) && is_string($m[$k]) ? $m[$k] : null;

        return new DirectoryCardItemDto(
            id: $page->pageId(),
            title: $page->pageTitle(),
            subtitle: $str($row, 'subtitle'),
            roleOrDepartment: $str($cfgMap, 'role') ?? $page->pageAuthorName(),
            description: $page->pageExcerpt() ?? mb_substr(trim(strip_tags($page->pageContent())), 0, 160, 'UTF-8'),
            imageUrl: $page->pageImageUrl(),
            email: $str($cfgMap, 'email'),
            phone: $str($cfgMap, 'phone'),
            address: $str($cfgMap, 'address'),
            websiteUrl: $str($cfgMap, 'website'),
            detailUrl: $detailUrl,
            tags: $page->pageTags(),
        );
    }

    public function buildVcardPayload(
        string $displayName,
        MenuPresentationParamsDto $params,
        ?string $websiteUrl = null,
    ): string {
        $fn = self::escapeVcardValue($displayName !== '' ? $displayName : 'Contact');
        $lines = ['BEGIN:VCARD', 'VERSION:3.0', 'FN:' . $fn];
        if ($params->departmentRole !== null) {
            $lines[] = 'TITLE:' . self::escapeVcardValue($params->departmentRole);
        }
        if ($params->contactPhone !== null) {
            $lines[] = 'TEL;TYPE=WORK,VOICE:' . self::escapeVcardValue($params->contactPhone);
        }
        if ($params->contactEmail !== null) {
            $lines[] = 'EMAIL;TYPE=PREF,INTERNET:' . self::escapeVcardValue($params->contactEmail);
        }
        if ($params->contactAddress !== null) {
            $lines[] = 'ADR;TYPE=WORK:;;' . self::escapeVcardValue($params->contactAddress) . ';;;;';
        }
        if ($websiteUrl !== null && trim($websiteUrl) !== '') {
            $lines[] = 'URL:' . self::escapeVcardValue($websiteUrl);
        }
        $lines[] = 'END:VCARD';

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * @param list<PageNodeInterface> $pages
     * @return list<PageNodeInterface>
     */
    private function filterByTag(array $pages, string $tagOrSlug): array
    {
        $needleSlug = self::slugifyTag($tagOrSlug);
        $needleLower = mb_strtolower(trim($tagOrSlug), 'UTF-8');

        return array_values(array_filter($pages, static function (PageNodeInterface $page) use (
            $needleSlug,
            $needleLower
        ): bool {
            foreach ($page->pageTags() as $tag) {
                if (mb_strtolower($tag, 'UTF-8') === $needleLower || self::slugifyTag($tag) === $needleSlug) {
                    return true;
                }
            }
            return false;
        }));
    }

    private static function escapeVcardValue(string $raw): string
    {
        $noCtl = (string) preg_replace('/[\x00-\x1F]+/', ' ', trim($raw));

        return strtr($noCtl, ['\\' => '\\\\', ';' => '\;', ',' => '\,']);
    }
}
