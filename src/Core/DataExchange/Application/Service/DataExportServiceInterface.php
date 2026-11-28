<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ExportConfigDto;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;

/**
 * Service contract managing streaming export of module records to CSV or XLSX.
 *
 * @package App\Core\DataExchange\Application\Service
 */
interface DataExportServiceInterface
{
    /**
     * Exports records for the requested module according to ExportConfigDto.
     *
     * @param string            $moduleName  Target module machine name.
     * @param ExportConfigDto   $config      Export configuration DTO.
     * @param PermissionContext $context     Active user security context.
     * @param GridRequest|null  $gridRequest Active grid request for filtered scope.
     * @return array{
     *     file_path: string,
     *     file_name: string,
     *     mime_type: string,
     *     total_rows: int,
     *     size_bytes: int
     * }
     */
    public function export(
        string $moduleName,
        ExportConfigDto $config,
        PermissionContext $context,
        ?GridRequest $gridRequest = null
    ): array;
}
