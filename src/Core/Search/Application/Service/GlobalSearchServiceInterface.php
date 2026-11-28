<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Search\Domain\Model\SearchQuery;
use App\Core\Search\Domain\Model\SearchResultSet;
use App\Core\Search\Domain\Model\SearchSettings;

/**
 * Global Search Application Service Contract.
 *
 * Coordinates multi-module search execution, RBAC filtering, and user search preferences.
 *
 * @package App\Core\Search\Application\Service
 */
interface GlobalSearchServiceInterface
{
    /**
     * Executes global search query across accessible CRUD modules.
     *
     * @param SearchQuery       $query   Search query criteria.
     * @param PermissionContext $context Actor security context.
     * @return SearchResultSet Aggregated search results.
     */
    public function search(SearchQuery $query, PermissionContext $context): SearchResultSet;

    /**
     * Retrieves search settings for a user.
     *
     * @param int $userId Target user ID.
     * @return SearchSettings Saved or default settings.
     */
    public function getSearchSettings(int $userId): SearchSettings;

    /**
     * Saves search settings for a user.
     *
     * @param int            $userId   Target user ID.
     * @param SearchSettings $settings New settings.
     */
    public function saveSearchSettings(int $userId, SearchSettings $settings): void;

    /**
     * Retrieves all available CRUD modules and their searchable fields for user configuration.
     *
     * @param PermissionContext $context Actor security context.
     * @return list<array<string, mixed>> List of modules with field descriptors.
     */
    public function getSearchableModules(PermissionContext $context): array;
}
