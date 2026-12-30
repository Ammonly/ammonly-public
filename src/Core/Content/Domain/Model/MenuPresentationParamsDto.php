<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\PageNodeInterface;

/**
 * Immutable Value Object representing resolved CMS display & presentation options across the
 * 4-level cascade (`Global -> Category -> Menu -> Article`, `#115`–`#120`).
 */
final class MenuPresentationParamsDto
{
    public const array ALLOWED_CARD_STYLES = ['editorial', 'compact', 'bento', 'vcard'];
    public const array ALLOWED_SEARCH_SCOPES = ['all', 'blog', 'knowledge_base', 'catalog'];
    public const array ALLOWED_EXCERPT_FALLBACKS = ['none', 'content_slice'];
    public const array ALLOWED_INFO_POSITIONS = ['above', 'below', 'both', 'hidden'];
    public const array ALLOWED_INTRO_MODES = ['both', 'list_only', 'article_only', 'hidden'];
    public const string DEFAULT_ARTICLE_ICON = 'bi bi-file-earmark-code';

    public readonly int $leadingCount;
    public readonly int $introCount;
    public readonly int $linksCount;
    public readonly int $columns;
    public readonly ?int $subcategoryColumns;
    public readonly string $cardStyle;
    public readonly string $searchScope;

    public bool $showIcon = true;
    public bool $showCover = true;
    public bool $showModifiedDate = false;
    public bool $showHits = true;
    public bool $showCategory = false;
    public int $categoryArticlesCount = 4;
    public int $introLength = 160;
    public string $excerptFallback = 'none';
    public string $defaultArticleIcon = self::DEFAULT_ARTICLE_ICON;
    public string $infoBlockPosition = 'above';
    public string $introDisplayMode = 'both';

    public function __construct(
        int $leadingCount = 0,
        int $introCount = 8,
        int $linksCount = 4,
        int $columns = 2,
        string $cardStyle = 'editorial',
        public readonly bool $showAuthor = true,
        public readonly bool $showReadingTime = true,
        public readonly bool $showPublishDate = true,
        public readonly bool $showTags = true,
        public readonly bool $showExcerpt = true,
        public readonly bool $showSubcategories = true,
        public readonly bool $showSearchBar = true,
        string $searchScope = 'all',
        public readonly ?string $tagFilter = null,
        public readonly ?string $contactEmail = null,
        public readonly ?string $contactPhone = null,
        public readonly ?string $contactAddress = null,
        public readonly ?string $openingHours = null,
        public readonly ?string $departmentRole = null,
        public readonly ?string $companyTaxId = null,
        public readonly bool $showContactForm = true,
        public readonly bool $enableVcard = true,
        ?int $subcategoryColumns = null,
    ) {
        $this->leadingCount = max(0, min(5, $leadingCount));
        $this->introCount = max(1, min(48, $introCount));
        $this->linksCount = max(0, min(20, $linksCount));
        $this->columns = max(1, min(4, $columns));
        $this->subcategoryColumns = $subcategoryColumns !== null ? max(1, min(4, $subcategoryColumns)) : null;
        $normStyle = strtolower(trim($cardStyle));
        $this->cardStyle = in_array($normStyle, self::ALLOWED_CARD_STYLES, true) ? $normStyle : 'editorial';
        $normScope = strtolower(trim($searchScope));
        $this->searchScope = in_array($normScope, self::ALLOWED_SEARCH_SCOPES, true) ? $normScope : 'all';
    }

    /**
     * @param array<string, mixed>|string|null $rawParams
     * @param array<string, mixed>             $styleConfigFallback
     */
    public static function fromMixed(
        array|string|null $rawParams,
        array $styleConfigFallback = [],
        ?int $categoryLeadFallback = null,
        ?int $categoryColumnsFallback = null,
    ): self {
        $base = self::fromNormalizedMap($styleConfigFallback);
        if ($categoryLeadFallback !== null || $categoryColumnsFallback !== null) {
            $base = $base->withOverrides(array_filter([
                'leading_count' => $categoryLeadFallback,
                'columns'       => $categoryColumnsFallback !== null && $categoryColumnsFallback > 0
                    ? $categoryColumnsFallback
                    : null,
            ], static fn(mixed $v): bool => $v !== null));
        }

        return $base->withOverrides($rawParams);
    }

    /**
     * Overlays a partial map or JSON string where `null`, `""`, `"inherit"`, or `"use_global"` keeps current values.
     *
     * @param array<string, mixed>|string|null $overrides
     */
    public function withOverrides(array|string|null $overrides): self
    {
        $map = self::filterInheritableMap(self::parseRawMap($overrides));
        if ($map === []) {
            return $this;
        }

        return self::fromNormalizedMap(array_merge($this->toArray(), $map));
    }

    /**
     * Resolves article-level overrides (`article > menu > category > global`) for list cards or detail views.
     */
    public function forArticle(PageNodeInterface $article): self
    {
        $artMap = self::filterInheritableMap(self::parseRawMap($article->pageDisplayOptionsJson()));
        if (!isset($artMap['intro_display_mode'])) {
            $artMap['intro_display_mode'] = $article->pageIntroDisplayMode();
        }
        if (!isset($artMap['info_block_position'])) {
            $artMap['info_block_position'] = $article->pageInfoBlockPosition();
        }

        return $this->withOverrides($artMap);
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'leading_count'           => $this->leadingCount,
            'intro_count'             => $this->introCount,
            'links_count'             => $this->linksCount,
            'columns'                 => $this->columns,
            ...($this->subcategoryColumns !== null ? ['subcategory_columns' => $this->subcategoryColumns] : []),
            'category_articles_count' => $this->categoryArticlesCount,
            'intro_length'            => $this->introLength,
            'card_style'              => $this->cardStyle,
            'show_icon'               => $this->showIcon,
            'show_cover'              => $this->showCover,
            'show_author'             => $this->showAuthor,
            'show_reading_time'       => $this->showReadingTime,
            'show_publish_date'       => $this->showPublishDate,
            'show_modified_date'      => $this->showModifiedDate,
            'show_hits'               => $this->showHits,
            'show_category'           => $this->showCategory,
            'show_tags'               => $this->showTags,
            'show_excerpt'            => $this->showExcerpt,
            'show_subcategories'      => $this->showSubcategories,
            'show_search_bar'         => $this->showSearchBar,
            'excerpt_fallback'        => $this->excerptFallback,
            'default_article_icon'    => $this->defaultArticleIcon,
            'info_block_position'     => $this->infoBlockPosition,
            'intro_display_mode'      => $this->introDisplayMode,
            'search_scope'            => $this->searchScope,
            'tag_filter'              => $this->tagFilter,
            'contact_email'           => $this->contactEmail,
            'contact_phone'           => $this->contactPhone,
            'contact_address'         => $this->contactAddress,
            'opening_hours'           => $this->openingHours,
            'department_role'         => $this->departmentRole,
            'company_tax_id'          => $this->companyTaxId,
            'show_contact_form'       => $this->showContactForm,
            'enable_vcard'            => $this->enableVcard,
        ];
    }

    /** @return array<string, mixed> */
    public static function parseRawMap(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function filterInheritableMap(array $raw): array
    {
        $filtered = [];
        foreach ($raw as $key => $val) {
            if (!is_string($key) || $val === null) {
                continue;
            }
            if (is_string($val)) {
                $norm = strtolower(trim($val));
                if ($norm === '' || $norm === 'inherit' || $norm === 'use_global' || $norm === 'default') {
                    continue;
                }
            }
            $filtered[$key] = $val;
        }

        return $filtered;
    }

    /** @param array<string, mixed> $map */
    private static function fromNormalizedMap(array $map): self
    {
        $cols = self::intVal($map, 'columns', 2);
        $instance = new self(
            leadingCount: self::intVal($map, 'leading_count', 0),
            introCount: self::intVal($map, 'intro_count', 8),
            linksCount: self::intVal($map, 'links_count', 4),
            columns: $cols > 0 ? $cols : 2,
            cardStyle: self::strVal($map, 'card_style') ?? 'editorial',
            showAuthor: self::boolVal($map, 'show_author', true),
            showReadingTime: self::boolVal($map, 'show_reading_time', true),
            showPublishDate: self::boolVal($map, 'show_publish_date', true),
            showTags: self::boolVal($map, 'show_tags', true),
            showExcerpt: self::boolVal($map, 'show_excerpt', true),
            showSubcategories: self::boolVal($map, 'show_subcategories', true),
            showSearchBar: self::boolVal($map, 'show_search_bar', true),
            searchScope: self::strVal($map, 'search_scope') ?? 'all',
            tagFilter: self::strVal($map, 'tag_filter'),
            contactEmail: self::strVal($map, 'contact_email'),
            contactPhone: self::strVal($map, 'contact_phone'),
            contactAddress: self::strVal($map, 'contact_address'),
            openingHours: self::strVal($map, 'opening_hours'),
            departmentRole: self::strVal($map, 'department_role'),
            companyTaxId: self::strVal($map, 'company_tax_id'),
            showContactForm: self::boolVal($map, 'show_contact_form', true),
            enableVcard: self::boolVal($map, 'enable_vcard', true),
            subcategoryColumns: self::nullableIntVal($map, 'subcategory_columns'),
        );
        $instance->showIcon = self::boolVal($map, 'show_icon', true);
        $instance->showCover = self::boolVal($map, 'show_cover', true);
        $instance->showModifiedDate = self::boolVal($map, 'show_modified_date', false);
        $instance->showHits = self::boolVal($map, 'show_hits', true);
        $instance->showCategory = self::boolVal($map, 'show_category', false);
        $instance->categoryArticlesCount = max(0, min(20, self::intVal($map, 'category_articles_count', 4)));
        $instance->introLength = max(40, min(600, self::intVal($map, 'intro_length', 160)));
        $instance->excerptFallback = self::choiceVal(
            $map, 'excerpt_fallback', self::ALLOWED_EXCERPT_FALLBACKS, 'none'
        );
        $icon = self::sanitizeIconClass(self::strVal($map, 'default_article_icon'));
        $instance->defaultArticleIcon = $icon !== '' ? $icon : self::DEFAULT_ARTICLE_ICON;
        $instance->infoBlockPosition = self::choiceVal(
            $map, 'info_block_position', self::ALLOWED_INFO_POSITIONS, 'above'
        );
        $instance->introDisplayMode = self::choiceVal(
            $map, 'intro_display_mode', self::ALLOWED_INTRO_MODES, 'both'
        );

        return $instance;
    }

    /** @param array<string, mixed> $map @param list<string> $allowed */
    private static function choiceVal(array $map, string $key, array $allowed, string $default): string
    {
        $raw = strtolower(trim((string) ($map[$key] ?? '')));

        return in_array($raw, $allowed, true) ? $raw : $default;
    }

    /** @param array<string, mixed> $map */
    private static function nullableIntVal(array $map, string $key): ?int
    {
        if (!array_key_exists($key, $map) || $map[$key] === null || $map[$key] === '') {
            return null;
        }

        return is_numeric($map[$key]) ? (int) $map[$key] : null;
    }

    /** @param array<string, mixed> $map */
    private static function intVal(array $map, string $key, int $default): int
    {
        if (!array_key_exists($key, $map) || $map[$key] === null || $map[$key] === '') {
            return $default;
        }

        return is_numeric($map[$key]) ? (int) $map[$key] : $default;
    }

    /** @param array<string, mixed> $map */
    private static function boolVal(array $map, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $map) || $map[$key] === null || $map[$key] === '') {
            return $default;
        }
        if (is_bool($map[$key])) {
            return $map[$key];
        }
        $str = strtolower(trim((string) $map[$key]));

        return !in_array($str, ['0', 'false', 'no', 'off'], true);
    }

    /** @param array<string, mixed> $map */
    private static function strVal(array $map, string $key): ?string
    {
        if (!isset($map[$key]) || !is_scalar($map[$key])) {
            return null;
        }
        $clean = trim(strip_tags((string) $map[$key]));

        return $clean !== '' ? mb_substr($clean, 0, 255, 'UTF-8') : null;
    }

    public static function sanitizeIconClass(?string $rawIcon): string
    {
        $clean = trim((string) $rawIcon);
        if ($clean === '' || preg_match('/^(?:bi\s+)?(bi-[a-z0-9-]+)$/i', $clean, $m) !== 1) {
            return '';
        }

        return 'bi ' . strtolower($m[1]);
    }
}
