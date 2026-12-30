<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Model\DirectoryCardItemDto;

/**
 * Unified tier-agnostic read contract providing CMS pages, categories, menu routes,
 * featured streams, and directory cards for any tier (`p_`, `h_`, `c_`, `s_`).
 */
interface TierCmsDataProviderInterface extends CmsContentCatalogProviderInterface, MenuRouteLookupInterface
{
    public function findPageById(int $pageId): ?PageNodeInterface;

    /**
     * @param list<int> $categoryIds
     * @return list<PageNodeInterface>
     */
    public function getCategoryArticles(
        array $categoryIds,
        string $languageCode = '*',
        string $sortMode = 'publish_desc',
    ): array;

    /** @return list<PageNodeInterface> */
    public function getFeaturedArticles(string $languageCode = '*', int $limit = 9): array;

    public function recordPageView(int $pageId): void;

    /** @param array<string, mixed> $visitorContext */
    public function findMenuRouteById(int $menuItemId, array $visitorContext = []): ?MenuRouteNodeInterface;

    /**
     * Loads structured directory cards from a tier module (e.g. contacts/companies/suppliers) when configured,
     * strictly enforcing Helpdesk `company_id` isolation when `$actorCompanyId` is required.
     *
     * @param array<string, mixed> $visitorContext
     * @return list<DirectoryCardItemDto>
     */
    public function loadModuleDirectoryCards(
        string $moduleName,
        array $visitorContext = [],
        ?int $actorCompanyId = null,
    ): array;
}
