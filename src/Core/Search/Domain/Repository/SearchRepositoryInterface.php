<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Search\Domain\Model\SearchQuery;
use App\Core\Search\Domain\Model\SearchResultGroup;

/**
 * Search Persistence Repository Interface.
 *
 * Defines contract for searching individual module records under RBAC constraints.
 *
 * @package App\Core\Search\Domain\Repository
 */
interface SearchRepositoryInterface
{
    /**
     * Executes search query across a single module.
     *
     * @param ModuleMetadata       $module  Target module metadata.
     * @param list<FieldMetadata>  $fields  Searchable fields for the module.
     * @param SearchQuery          $query   Search query object.
     * @param PermissionContext    $context Security context of actor.
     * @return SearchResultGroup Module search results group.
     */
    public function searchModule(
        ModuleMetadata    $module,
        array             $fields,
        SearchQuery       $query,
        PermissionContext $context
    ): SearchResultGroup;
}
