<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\CategoryNodeInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;

/**
 * Category entity in the storefront taxonomy tree (CMS & Shop).
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Domain\Model
 */
final class Category implements CategoryNodeInterface
{
    private const ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    public string $name = '';
    public ?string $description = null;
    public string $headingTag;
    public string $itemHeadingTag;

    /**
     * @param list<Category> $children
     */
    public function __construct(
        public int $id,
        public string $categoryName,
        public string $slug,
        public ?int $parentId = null,
        ?string $description = null,
        public ?string $imageUrl = null,
        public int $sortOrder = 0,
        public bool $isActive = true,
        public array $children = [],
        public int $productsCount = 0,
        public int $servicesCount = 0,
        public int $level = 1,
        public int $lft = 0,
        public int $rgt = 0,
        public ?string $path = null,
        public string $languageCode = '*',
        public ?string $associationKey = null,
        public ?int $templateId = null,
        public string $viewAccess = 'guest',
        public ?string $metaTitle = null,
        public ?string $metaDescription = null,
        string $headingTag = 'h1',
        string $itemHeadingTag = 'h2',
        public string $descriptionPosition = 'above',
        public int $leadItemsCount = 0,
        public int $columnsCount = 2,
        public bool $showSubcategories = true,
        public string $sidebarPosition = 'default',
        public ?string $imageAlt = null,
        public string $metaRobots = 'index, follow',
        public ?string $canonicalUrl = null,
        public string $categoryScope = 'both',
        public string $defaultSortMode = 'manual_order',
        public ?int $owner = null,
        public ?string $coOwners = null,
        public int $specialAccess = 1,
        public ?string $googleProductCategory = null,
        public int $articlesCount = 0,
        public ?string $updatedAt = null,
        public ?string $iconClass = null,
        public ?string $intro = null,
        public ?string $displayOptionsJson = null,
    ) {
        $this->name = $this->categoryName;
        $this->description = self::sanitizeDescriptionPreservingMore($description);
        $cleanHeading = strtolower(trim($headingTag));
        $cleanItemHeading = strtolower(trim($itemHeadingTag));
        $this->headingTag = in_array($cleanHeading, self::ALLOWED_HEADING_TAGS, true) ? $cleanHeading : 'h1';
        $this->itemHeadingTag = in_array($cleanItemHeading, self::ALLOWED_HEADING_TAGS, true)
            ? $cleanItemHeading
            : 'h2';
        $rawIcon = trim((string) $iconClass);
        $this->iconClass = ($rawIcon !== '' && preg_match('/^(?:bi\s+)?(bi-[a-z0-9-]+)$/i', $rawIcon, $m) === 1)
            ? ('bi ' . strtolower($m[1]))
            : null;
    }

    public function totalItemsCount(): int
    {
        return $this->productsCount + $this->servicesCount;
    }

    public function totalArticlesCount(): int
    {
        return $this->articlesCount;
    }

    public function matchesScope(string $requestedScope): bool
    {
        $req = strtolower(trim($requestedScope));
        $own = strtolower(trim($this->categoryScope));
        if ($req === '' || $req === 'all' || $req === 'both' || $own === '' || $own === 'both') {
            return true;
        }

        return $own === $req;
    }

    public function effectiveSidebarPosition(string $fallback = 'none'): string
    {
        return $this->sidebarPosition !== 'default' ? $this->sidebarPosition : $fallback;
    }

    public function categoryLeadItemsCount(): int { return $this->leadItemsCount; }
    public function categoryColumnsCount(): int { return $this->columnsCount; }

    public function categoryId(): int { return $this->id; }
    public function parentCategoryId(): ?int { return $this->parentId; }
    public function categorySlug(): string { return $this->slug; }
    public function categoryTitle(): string { return $this->categoryName; }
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

    /** @return list<CategoryNodeInterface> */
    public function childCategories(): array
    {
        return $this->children;
    }

    private static function sanitizeDescriptionPreservingMore(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $parts = preg_split('/<!--\s*more\s*-->/i', $raw, 2) ?: [$raw];

        return implode('<!-- more -->', array_map(HtmlSanitizerService::sanitizeRichText(...), $parts));
    }
}
