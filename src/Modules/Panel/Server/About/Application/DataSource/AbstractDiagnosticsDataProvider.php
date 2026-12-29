<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\DataSource;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\DataSource\DynamicDataProviderInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsServiceInterface;

/**
 * Base Abstract Diagnostics Data Provider.
 *
 * Provides shared filtering, sorting, and pagination for array-based in-memory DataGrid sources.
 *
 * @package App\Modules\Panel\Server\About\Application\DataSource
 */
abstract readonly class AbstractDiagnosticsDataProvider extends AbstractInMemoryDataProvider
{
    /**
     * AbstractDiagnosticsDataProvider constructor.
     *
     * @param SystemDiagnosticsServiceInterface $diagnosticsService Diagnostics service.
     */
    public function __construct(
        protected SystemDiagnosticsServiceInterface $diagnosticsService
    ) {
    }
}
