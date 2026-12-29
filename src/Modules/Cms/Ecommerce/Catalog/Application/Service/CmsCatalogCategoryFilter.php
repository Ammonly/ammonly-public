<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;

/**
 * Filters category trees for Storefront product/service catalog views (#106).
 *
 * Excludes `cms`-scoped categories as well as `both`-scoped CMS trees that hold articles
 * with zero products/services, while preserving explicit `shop`-scoped empty categories.
 */
final readonly class CmsCatalogCategoryFilter
{
    /**
     * @param list<Category> $categories
     * @return list<Category>
     */
    public static function filterTree(array $categories): array
    {
        $filtered = [];
        foreach ($categories as $category) {
            if (!self::isCatalogCategory($category)) {
                continue;
            }
            $cloned = clone $category;
            $cloned->children = self::filterTree($category->children);
            $filtered[] = $cloned;
        }

        return $filtered;
    }

    public static function isCatalogCategory(Category $category): bool
    {
        if (!$category->matchesScope('shop')) {
            return false;
        }
        $normScope = strtolower(trim($category->categoryScope));
        if ($normScope === 'shop') {
            return true;
        }

        return !($category->totalItemsCount() === 0 && $category->articlesCount > 0);
    }
}
