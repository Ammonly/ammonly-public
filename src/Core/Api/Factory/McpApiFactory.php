<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Assistant\Application\Schema\TierAiAtlasCompiler;
use App\Core\Assistant\Presentation\Api\McpDiscoveryAndRpcController;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use App\Core\Search\Application\Service\GlobalSearchService;
use App\Core\Search\Application\Service\GlobalSearchServiceInterface;
use App\Core\Search\Application\Service\SearchFieldResolver;
use App\Core\Search\Application\Service\SearchModuleResolver;
use App\Core\Search\Application\Service\SearchQueryParser;
use App\Core\Search\Infrastructure\Repository\SqlSearchRepository;
use App\Core\Search\Presentation\Api\GlobalSearchApiController;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use ReflectionObject;

/**
 * Composition-root factory wiring `McpDiscoveryAndRpcController` outside Presentation route groups.
 *
 * @package App\Core\Api\Factory
 */
final readonly class McpApiFactory
{
    public static function createController(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        mixed $searchApi = null,
    ): ?McpDiscoveryAndRpcController {
        $pdo = ($engineApi !== null && self::hasCrudService($engineApi)) ? $engineApi->getPdo() : null;
        if ($guard === null || !$pdo instanceof PDO) {
            return null;
        }

        try {
            $searchService = $searchApi instanceof GlobalSearchApiController
                ? $searchApi->getSearchService()
                : self::buildFallbackSearchService($pdo, $guard);
            $atlasCompiler = new TierAiAtlasCompiler($pdo, $guard);

            return new McpDiscoveryAndRpcController($atlasCompiler, $searchService, $guard, $factory);
        } catch (Exception $e) {
            error_log('[McpApiFactory] Failed closed during wiring: ' . $e->getMessage());

            return null;
        }
    }

    private static function buildFallbackSearchService(PDO $pdo, PermissionGuard $guard): GlobalSearchServiceInterface
    {
        $resolver = new TierPrefixResolver(pdo: $pdo);
        $prefix = $resolver->resolvePrefix();
        $tierProfile = $resolver->resolveTier()->profileName();
        $metadataRepo = new SqlMetadataRepository($pdo, tablePrefix: $prefix, guard: $guard);
        $profileRepo = $guard->getProfileRepository();
        $accessRepo = new SqlAccessRepository($pdo);
        $sqlSearchRepo = new SqlSearchRepository(
            $pdo,
            new SearchQueryParser(),
            $prefix,
            $guard,
            new SecurityFilterClauseBuilder(null, null, $pdo)
        );
        $moduleResolver = new SearchModuleResolver(
            $profileRepo,
            $accessRepo,
            $pdo,
            $prefix,
            null,
            $tierProfile,
            null,
            $guard
        );

        return new GlobalSearchService(
            $metadataRepo,
            $sqlSearchRepo,
            new SqlUserPreferenceRepository($pdo, $prefix),
            new SearchFieldResolver($metadataRepo, $profileRepo, $guard),
            $moduleResolver
        );
    }

    private static function hasCrudService(CentralEngineApiController $engineApi): bool
    {
        $ref = new ReflectionObject($engineApi);

        return $ref->hasProperty('crudService') && $ref->getProperty('crudService')->isInitialized($engineApi);
    }
}
