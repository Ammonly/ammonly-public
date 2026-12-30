<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\CategoryNodeInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;

/**
 * Tier-agnostic immutable Category node (`CategoryNodeInterface`) hydrated from `<prefix>mod_categories_records`.
 */
final readonly class CmsCategoryNode implements CategoryNodeInterface
{
    public ?string $description;

    /**
     * @param list<CategoryNodeInterface> $children
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $slug,
        public ?int $parentId = null,
        ?string $description = null,
        public ?string $imageUrl = null,
        public string $languageCode = '*',
        public string $viewAccess = 'guest',
        public ?int $templateId = null,
        public string $defaultSortMode = 'publish_desc',
        public ?string $metaTitle = null,
        public ?string $metaDescription = null,
        public string $metaRobots = 'index, follow',
        public ?string $canonicalUrl = null,
        public ?string $updatedAt = null,
        public int $lft = 0,
        public int $rgt = 0,
        public bool $showSubcategories = true,
        public string $categoryScope = 'both',
        public int $articlesCount = 0,
        public string $sidebarPosition = 'default',
        public int $leadItemsCount = 0,
        public int $columnsCount = 2,
        public string $headingTag = 'h1',
        public string $itemHeadingTag = 'h2',
        public string $descriptionPosition = 'above',
        public array $children = [],
        public ?string $iconClass = null,
        public ?string $intro = null,
        public ?string $displayOptionsJson = null,
        bool $descriptionSanitized = false,
        public ?string $allowedProfileIds = null,
        public ?string $allowedAccessIds = null,
    ) {
        if ($description === null) {
            $this->description = null;
        } elseif ($descriptionSanitized) {
            $this->description = $description;
        } else {
            $this->description = self::sanitizeDescription($description);
        }
    }

    /**
     * @param array<string, mixed>        $row
     * @param list<CategoryNodeInterface> $children
     */
    public static function fromRow(array $row, array $children = [], int $articlesCount = 0): self
    {
        $pid = (int) ($row['parent_id'] ?? 0);
        $tid = (int) ($row['template_id'] ?? 0);
        $rawDesc = self::nullStr($row['description'] ?? null);

        return new self(
            id: (int) ($row['id'] ?? 0),
            name: (string) ($row['category_name'] ?? $row['name'] ?? ''),
            slug: (string) ($row['slug'] ?? ''),
            parentId: $pid > 0 ? $pid : null,
            description: $rawDesc !== null ? self::sanitizeDescription($rawDesc) : null,
            imageUrl: self::nullStr($row['image_url'] ?? null),
            languageCode: self::nullStr($row['language_code'] ?? null) ?? '*',
            viewAccess: self::nullStr($row['view_access'] ?? null) ?? 'guest',
            templateId: $tid > 0 ? $tid : null,
            defaultSortMode: self::nullStr($row['default_sort_mode'] ?? null) ?? 'publish_desc',
            metaTitle: self::nullStr($row['meta_title'] ?? null),
            metaDescription: self::nullStr($row['meta_description'] ?? null),
            metaRobots: self::nullStr($row['meta_robots'] ?? null) ?? 'index, follow',
            canonicalUrl: self::nullStr($row['canonical_url'] ?? null),
            updatedAt: self::nullStr($row['updated_at'] ?? null),
            lft: (int) ($row['lft'] ?? 0),
            rgt: (int) ($row['rgt'] ?? 0),
            showSubcategories: !isset($row['show_subcategories']) || (bool) $row['show_subcategories'],
            categoryScope: self::nullStr($row['category_scope'] ?? null) ?? 'both',
            articlesCount: $articlesCount,
            sidebarPosition: self::nullStr($row['sidebar_position'] ?? null) ?? 'default',
            leadItemsCount: max(0, (int) ($row['lead_items_count'] ?? 0)),
            columnsCount: max(1, min(4, (int) ($row['columns_count'] ?? 2))),
            headingTag: self::nullStr($row['heading_tag'] ?? null) ?? 'h1',
            itemHeadingTag: self::nullStr($row['item_heading_tag'] ?? null) ?? 'h2',
            descriptionPosition: self::nullStr($row['description_position'] ?? null) ?? 'above',
            children: $children,
            iconClass: self::nullStr($row['icon_class'] ?? null),
            intro: self::nullStr($row['intro'] ?? null),
            displayOptionsJson: self::nullStr($row['display_options_json'] ?? null),
            descriptionSanitized: true,
            allowedProfileIds: self::nullStr($row['allowed_profile_ids'] ?? null),
            allowedAccessIds: self::nullStr($row['allowed_access_ids'] ?? null),
        );
    }

    /** @param list<CategoryNodeInterface> $children */
    public function withChildren(array $children, int $articlesCount): self
    {
        return new self(
            $this->id, $this->name, $this->slug, $this->parentId, $this->description, $this->imageUrl,
            $this->languageCode, $this->viewAccess, $this->templateId, $this->defaultSortMode, $this->metaTitle,
            $this->metaDescription, $this->metaRobots, $this->canonicalUrl, $this->updatedAt, $this->lft, $this->rgt,
            $this->showSubcategories, $this->categoryScope, $articlesCount, $this->sidebarPosition,
            $this->leadItemsCount, $this->columnsCount, $this->headingTag, $this->itemHeadingTag,
            $this->descriptionPosition, $children, $this->iconClass, $this->intro, $this->displayOptionsJson, true,
            $this->allowedProfileIds, $this->allowedAccessIds
        );
    }

    public function categoryId(): int { return $this->id; }
    public function parentCategoryId(): ?int { return $this->parentId; }
    public function categorySlug(): string { return $this->slug; }
    public function categoryTitle(): string { return $this->name; }
    public function categoryName(): string { return $this->name; }
    public function categoryDescription(): ?string { return $this->description; }
    public function categoryDescriptionMarkup(): ?\Twig\Markup
    {
        return $this->description !== null && $this->description !== ''
            ? new \Twig\Markup($this->description, 'UTF-8')
            : null;
    }
    public function categoryIntro(): ?string { return $this->intro; }
    public function categoryDescriptionPosition(): string { return $this->descriptionPosition; }
    public function categoryHeadingTag(): string { return $this->headingTag; }
    public function categoryItemHeadingTag(): string { return $this->itemHeadingTag; }
    public function categoryDisplayOptionsJson(): ?string { return $this->displayOptionsJson; }
    public function categoryImageUrl(): ?string { return $this->imageUrl; }
    public function categoryIconClass(): ?string { return $this->iconClass; }
    public function categoryLanguageCode(): string { return $this->languageCode; }
    public function categoryViewAccess(): string { return $this->viewAccess; }
    public function categoryTemplateId(): ?int { return $this->templateId; }
    public function categorySortMode(): string { return $this->defaultSortMode; }
    public function categoryMetaTitle(): ?string { return $this->metaTitle; }
    public function categoryMetaDescription(): ?string { return $this->metaDescription; }
    public function categoryMetaRobots(): string { return $this->metaRobots; }
    public function categoryCanonicalUrl(): ?string { return $this->canonicalUrl; }
    public function categoryUpdatedAt(): ?string { return $this->updatedAt; }
    public function leftBound(): int { return $this->lft; }
    public function rightBound(): int { return $this->rgt; }
    public function showsSubcategories(): bool { return $this->showSubcategories; }
    public function totalItemsCount(): int { return $this->articlesCount; }
    public function totalArticlesCount(): int { return $this->articlesCount; }

    public function matchesScope(string $requestedScope): bool
    {
        return $this->categoryScope === 'both' || $this->categoryScope === $requestedScope;
    }

    public function effectiveSidebarPosition(string $fallback = 'none'): string
    {
        return $this->sidebarPosition !== 'default' ? $this->sidebarPosition : $fallback;
    }

    public function categoryLeadItemsCount(): int { return $this->leadItemsCount; }
    public function categoryColumnsCount(): int { return $this->columnsCount; }

    /** @return array<string, mixed> */
    public function toAccessRow(): array
    {
        return [
            'id'                  => $this->id,
            'view_access'         => $this->viewAccess,
            'allowed_profile_ids' => $this->allowedProfileIds,
            'allowed_access_ids'  => $this->allowedAccessIds,
        ];
    }

    /** @return list<CategoryNodeInterface> */
    public function childCategories(): array
    {
        return $this->children;
    }

    private static function sanitizeDescription(string $raw): string
    {
        $parts = preg_split('/<!--\s*more\s*-->/i', $raw, 2) ?: [$raw];

        return implode('<!-- more -->', array_map(HtmlSanitizerService::sanitizeRichText(...), $parts));
    }

    private static function nullStr(mixed $val): ?string
    {
        if (!is_scalar($val)) {
            return null;
        }
        $str = trim((string) $val);

        return $str !== '' ? $str : null;
    }
}
