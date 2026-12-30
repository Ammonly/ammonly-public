<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier-agnostic domain contract representing a hierarchical category node in any tier's taxonomy.
 */
interface CategoryNodeInterface
{
    public function categoryId(): int;

    public function parentCategoryId(): ?int;

    public function categorySlug(): string;

    public function categoryTitle(): string;

    public function categoryDescription(): ?string;

    public function categoryDescriptionMarkup(): ?\Twig\Markup;

    public function categoryIntro(): ?string;

    public function categoryDescriptionPosition(): string;

    public function categoryHeadingTag(): string;

    public function categoryItemHeadingTag(): string;

    public function categoryDisplayOptionsJson(): ?string;

    public function categoryImageUrl(): ?string;

    public function categoryIconClass(): ?string;

    public function categoryLanguageCode(): string;

    public function categoryViewAccess(): string;

    public function categoryTemplateId(): ?int;

    public function categorySortMode(): string;

    public function categoryMetaTitle(): ?string;

    public function categoryMetaDescription(): ?string;

    public function categoryMetaRobots(): string;

    public function categoryCanonicalUrl(): ?string;

    public function categoryUpdatedAt(): ?string;

    public function leftBound(): int;

    public function rightBound(): int;

    public function showsSubcategories(): bool;

    public function matchesScope(string $requestedScope): bool;

    public function totalItemsCount(): int;

    public function totalArticlesCount(): int;

    public function effectiveSidebarPosition(string $fallback = 'none'): string;

    public function categoryLeadItemsCount(): int;

    public function categoryColumnsCount(): int;

    /** @return list<CategoryNodeInterface> */
    public function childCategories(): array;
}
