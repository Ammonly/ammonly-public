<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;

/**
 * Universal Dynamic List Fetcher.
 *
 * Retrieves records from dynamic data providers.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UniversalDynamicListFetcher
{
    public function __construct(
        private ?DynamicDataProviderRegistry $dataProviderRegistry,
        private MetadataRepositoryInterface $metadata,
        private UniversalRecordEnricher $enricher,
        private ?UniversalRecordSecurityPolicy $securityPolicy = null,
    ) {
    }

    public function fetchDynamicList(
        ModuleMetadata $module,
        GridRequest $request,
        PermissionContext $context,
        ?int $filterId
    ): GridResult {
        $provider = $this->dataProviderRegistry?->findProvider($module->name);
        if ($provider !== null) {
            $dynamicResult = $provider->fetchList($module, $request, $context, $filterId);
            $fields = $this->metadata->findFields($module->id);
            if ($this->securityPolicy !== null && !empty($fields)) {
                $fields = $this->securityPolicy->filterVisibleFieldsByProfile($module->name, $fields, $context);
            }
            if (!empty($fields)) {
                return $this->enricher->transformRecords($dynamicResult, $fields, null, $context);
            }
            return $dynamicResult;
        }

        return new GridResult(
            rows: [],
            totalRecords: 0,
            gridRequest: $request,
            columns: []
        );
    }
}
