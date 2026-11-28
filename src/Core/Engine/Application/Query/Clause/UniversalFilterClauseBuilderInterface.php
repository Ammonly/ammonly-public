<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;

/**
 * Contract for building SQL WHERE clauses, advanced filter rules, and parameter bindings.
 *
 * @package App\Core\Engine\Application\Query\Clause
 */
interface UniversalFilterClauseBuilderInterface
{
    /**
     * Builds the WHERE clause and parameter bindings for the query.
     *
     * @param ModuleMetadata $module Module metadata.
     * @param array<int, FieldMetadata> $fields Module field definitions.
     * @param FilterMetadata $filter Active filter with predefined conditions.
     * @param GridRequest $gridRequest Pagination and filter params.
     * @param PermissionContext $context Security context.
     * @param bool $applyOwner Whether to apply owner scope.
     * @return array{string, array<string, mixed>} WHERE SQL and params.
     */
    public function buildWhere(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
    ): array;
}
