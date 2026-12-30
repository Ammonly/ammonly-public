<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\CategoryNodeInterface;
use App\Core\Content\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Content\Domain\Contract\PageNodeInterface;
use App\Core\Content\Domain\Model\MenuPresentationParamsDto;

/**
 * Resolves Joomla-style 4-level CMS display options inheritance (`Global -> Category -> Menu -> Article`, `#120`).
 *
 * Precedence (highest wins when non-null / not `"inherit"`):
 * 1. `Article` (`display_options_json` + article `intro_display_mode` / `info_block_position`)
 * 2. `Menu Item` (`params_json`)
 * 3. `Category` (`display_options_json` + category `lead_items_count` / `columns_count` / `show_subcategories`)
 * 4. `Global` (`ViewTemplate` `style_config`)
 */
final readonly class CmsDisplayOptionsResolver
{
    /**
     * @param array<string, mixed> $globalStyleConfig
     */
    public static function resolve(
        array $globalStyleConfig = [],
        ?CategoryNodeInterface $category = null,
        ?MenuRouteNodeInterface $menuRoute = null,
        ?PageNodeInterface $article = null,
    ): MenuPresentationParamsDto {
        $resolved = MenuPresentationParamsDto::fromMixed(null, $globalStyleConfig);

        if ($category !== null) {
            $categoryColumnsLayer = [
                'leading_count'      => $category->categoryLeadItemsCount(),
                'columns'            => $category->categoryColumnsCount(),
                'show_subcategories' => $category->showsSubcategories(),
            ];
            $catJsonLayer = MenuPresentationParamsDto::filterInheritableMap(
                MenuPresentationParamsDto::parseRawMap($category->categoryDisplayOptionsJson())
            );
            $resolved = $resolved->withOverrides(array_merge($categoryColumnsLayer, $catJsonLayer));
        }

        if ($menuRoute !== null) {
            $resolved = $resolved->withOverrides($menuRoute->routeParams());
        }

        if ($article !== null) {
            $resolved = $resolved->forArticle($article);
        }

        return $resolved;
    }
}
