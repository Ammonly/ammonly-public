<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Application\Service\WidgetMapPointFormatter;
use App\Core\Grid\Widget\Application\Service\WidgetMapQueryService;
use App\Core\Grid\Widget\Application\Service\WidgetMapSourceResolver;
use PDO;

/**
 * Widget Map Data Service.
 *
 * Resolves geographic coordinates and builds point datasets for interactive Gridstack map widgets.
 * Supports direct address fields and foreign-key relational address sources (e.g. tickets -> company address).
 *
 * @package App\Core\Grid\Widget\Application
 */
final readonly class WidgetMapDataService implements WidgetMapDataServiceInterface
{
    private WidgetMapPointFormatter $formatter;
    private WidgetMapSourceResolver $sourceResolver;
    private WidgetMapQueryService $queryService;

    /**
     * WidgetMapDataService constructor.
     *
     * @param PDO                          $pdo                Database connection.
     * @param MetadataRepositoryInterface  $metadataRepository Metadata repository.
     * @param UniversalFilterClauseBuilder $filterBuilder      Filter clause builder.
     * @param PermissionGuard|null         $guard              Security permission guard.
     * @param WidgetMapSourceResolver|null $sourceResolver     Custom source resolver.
     * @param WidgetMapPointFormatter|null $formatter          Custom point formatter.
     * @param WidgetMapQueryService|null   $queryService       Custom query service.
     */
    public function __construct(
        PDO                          $pdo,
        MetadataRepositoryInterface  $metadataRepository,
        UniversalFilterClauseBuilder $filterBuilder = new UniversalFilterClauseBuilder(),
        ?PermissionGuard             $guard = null,
        ?WidgetMapSourceResolver     $sourceResolver = null,
        ?WidgetMapPointFormatter     $formatter = null,
        ?WidgetMapQueryService       $queryService = null,
    ) {
        $this->formatter = $formatter ?? new WidgetMapPointFormatter();
        $this->sourceResolver = $sourceResolver ?? new WidgetMapSourceResolver(
            $metadataRepository,
            $guard
        );
        $this->queryService = $queryService ?? new WidgetMapQueryService(
            $pdo,
            $metadataRepository,
            $filterBuilder,
            $this->formatter,
            $guard
        );
    }

    /** {@inheritdoc} */
    public function resolveGeoSources(string $moduleName, PermissionContext $context): array
    {
        return $this->sourceResolver->resolveGeoSources($moduleName, $context);
    }

    /** {@inheritdoc} */
    public function computeMapData(array $params, PermissionContext $context): array
    {
        $moduleName = (string) ($params['source_module'] ?? $params['module'] ?? '');
        if ($moduleName === '') {
            return $this->formatter->buildEmptyMapResult('');
        }

        try {
            return $this->queryService->dispatchMapQuery($moduleName, $params, $context);
        } catch (\Exception $e) {
            \error_log('[WidgetMapDataService] Failed to compute map data: ' . $e->getMessage());
            return $this->formatter->buildEmptyMapResult($moduleName);
        }
    }
}
