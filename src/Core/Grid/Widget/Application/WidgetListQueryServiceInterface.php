<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Widget List Query Service Interface.
 *
 * Contract for fetching records and column metadata for mini-list grid widgets.
 *
 * @package App\Core\Grid\Widget\Application
 */
interface WidgetListQueryServiceInterface
{
    /**
     * Executes query and returns records with metadata for widget list rendering.
     *
     * @param array<string, mixed> $params  Widget parameters.
     * @param PermissionContext   $context Security context.
     * @return array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     columns: list<FieldMetadata>,
     *     module_name: string,
     *     route_url: string
     * }
     */
    public function fetchListWidgetData(array $params, PermissionContext $context): array;
}
