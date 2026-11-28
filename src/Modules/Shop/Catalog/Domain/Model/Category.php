<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Category entity in the storefront taxonomy tree (CMS & Shop).
 *
 * Supports Nested Set hierarchy (`level`, `lft`, `rgt`, `path`),
 * semantic heading tags (`headingTag`, `itemHeadingTag` strictly whitelisted to `h1`..`h6`),
 * description placement (`above`/`below`/`hidden`), leading articles count, grid columns count,
 * sidebar position, and full SEO metadata.
 *
 * @package App\Modules\Shop\Catalog\Domain\Model
 */
final class Category
{
    private const ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    public string $name = '';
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
        public ?string $description = null,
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
        public ?string $googleProductCategory = null
    ) {
        $this->name = $this->categoryName;
        $cleanHeading = strtolower(trim($headingTag));
        $cleanItemHeading = strtolower(trim($itemHeadingTag));
        $this->headingTag = in_array($cleanHeading, self::ALLOWED_HEADING_TAGS, true) ? $cleanHeading : 'h1';
        $this->itemHeadingTag = in_array($cleanItemHeading, self::ALLOWED_HEADING_TAGS, true)
            ? $cleanItemHeading
            : 'h2';
    }

    public function totalItemsCount(): int
    {
        return $this->productsCount + $this->servicesCount;
    }

    public function effectiveSidebarPosition(string $fallback = 'none'): string
    {
        return $this->sidebarPosition !== 'default' ? $this->sidebarPosition : $fallback;
    }
}
