<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Pages\Domain\Model\CmsPage;

/**
 * Repository interface contract for retrieving storefront CMS, blog, and policy pages.
 *
 * @package App\Modules\Cms\Start\Pages\Domain\Repository
 */
interface CmsPageRepositoryInterface
{
    /**
     * Resolves an active page by URL slug with optional language priority.
     *
     * @param string      $slug         Unique URL identifier.
     * @param string|null $languageCode Optional ISO language code (e.g. 'pl-PL') or null.
     * @return CmsPage|null Resolved entity or null if not found/inactive.
     */
    public function findBySlug(string $slug, ?string $languageCode = null): ?CmsPage;

    /**
     * Resolves a page by its primary key ID.
     *
     * @param int $id Page ID.
     * @return CmsPage|null Resolved entity or null if not found.
     */
    public function findById(int $id): ?CmsPage;

    /**
     * Retrieves all active pages ordered by sort order and title.
     *
     * @param string|null $languageCode Optional language filter ('*' matches all).
     * @return list<CmsPage> Collection of active pages.
     */
    public function findAllActive(?string $languageCode = null): array;

    /**
     * Retrieves published articles belonging to one or more category IDs (including subtree).
     *
     * @param list<int> $categoryIds
     * @param string    $languageCode
     * @param string    $sortMode
     * @param int       $limit
     * @param int       $offset
     * @return list<CmsPage>
     */
    public function findByCategoryIds(
        array $categoryIds,
        string $languageCode = '*',
        string $sortMode = 'publish_desc',
        int $limit = 24,
        int $offset = 0
    ): array;

    /**
     * Retrieves currently featured articles within their featured_up..featured_down window.
     *
     * @param string $languageCode
     * @param int    $limit
     * @return list<CmsPage>
     */
    public function findFeaturedArticles(string $languageCode = '*', int $limit = 6): array;

    /**
     * Atomically increments the view hit counter for an article.
     *
     * @param int $pageId
     * @return void
     */
    public function incrementHits(int $pageId): void;
}
