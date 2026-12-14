<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Service\AccessConsoleDirectoryService;
use App\Core\Access\Application\Service\AccessManagerService;
use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Access\Infrastructure\Cache\CachedAccessRepository;
use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Access\Presentation\Api\AccessApiController;
use App\Core\Access\Presentation\Web\AccessWebController;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Search\Application\Service\GlobalSearchService;
use App\Core\Search\Application\Service\SearchFieldResolver;
use App\Core\Search\Application\Service\SearchModuleResolver;
use App\Core\Search\Application\Service\SearchQueryParser;
use App\Core\Search\Infrastructure\Repository\SqlSearchRepository;
use App\Core\Search\Presentation\Api\GlobalSearchApiController;
use App\Core\Search\Presentation\Api\SearchSettingsApiController;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Menu\Domain\Repository\MenuRepositoryInterface;
use App\Modules\Profiles\Application\Service\ProfilePermissionService;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Modules\Profiles\Infrastructure\Repository\CachedProfilePermissionRepository;
use App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use App\Modules\Profiles\Presentation\Api\ProfilePermissionApiController;
use App\Modules\Structure\Application\Service\StructureReassignmentService;
use App\Modules\Structure\Application\Service\StructureTreeBuilder;
use App\Modules\Structure\Infrastructure\Repository\SqlStructureMembershipRepository;
use App\Modules\Structure\Infrastructure\Repository\SqlStructureRepository;
use App\Modules\Structure\Presentation\Api\OwnershipApiController;
use App\Modules\Structure\Presentation\Api\StructureApiController;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Bootstrap provider for organization, access control, structure, search and profile permissions.
 */
final readonly class PlatformOrganizationBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory,
        private SessionInterface $session,
        private SqlUserRepository $userRepository,
    ) {
    }

    /**
     * Initializes structure and access management services.
     *
     * @return array{
     *     access_repo: AccessRepositoryInterface,
     *     structure_repo: SqlStructureRepository,
     *     ownership_api: OwnershipApiController,
     *     structure_api: StructureApiController,
     *     access_api: AccessApiController,
     *     access_web: AccessWebController,
     *     access_definition_api: \App\Core\Access\Presentation\Api\AccessDefinitionApiController
     * }
     */
    public function initializeStructureAndAccess(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        InstanceContextManager $instanceContextManager,
        CacheInterface $cache,
        ?AccessRepositoryInterface $accessRepo
    ): array {
        $tierResolver = new TierPrefixResolver();
        $tierCtx = defined('AMMONLY_APP_PROFILE') ? (string) AMMONLY_APP_PROFILE : $sec->activeProfile->name;
        $activeTier = $tierResolver->resolveTier($tierCtx);
        $structurePrefix = ($prefix !== '' && ($prefix !== AppTier::panel()->prefix() || $activeTier->isControlPlane()))
            ? $prefix
            : $activeTier->prefix();
        $membershipRepo = new SqlStructureMembershipRepository($pdo, $structurePrefix);
        $structureRepo = new SqlStructureRepository($pdo, $membershipRepo, $structurePrefix);
        $structureTreeBuilder = new StructureTreeBuilder($structureRepo);
        $reassignService = new StructureReassignmentService($pdo, $structureRepo, $membershipRepo, $structurePrefix);

        $effectiveAccessRepo = $accessRepo ?? new CachedAccessRepository(new SqlAccessRepository($pdo), $cache);
        $guard = $this->resolvePermissionGuard(
            isset($sec->permissionGuard) ? $sec->permissionGuard : null,
            $effectiveAccessRepo,
            new CachedProfilePermissionRepository(new SqlProfilePermissionRepository($pdo)),
            $pdo
        );

        $ownershipApiController = new OwnershipApiController(
            $this->psr17Factory,
            $this->userRepository,
            $structureRepo,
            $guard
        );
        $structureApiController = new StructureApiController(
            $this->psr17Factory,
            $membershipRepo,
            $structureTreeBuilder,
            $reassignService,
            $structureRepo,
            $guard
        );

        $accessManager = new AccessManagerService($effectiveAccessRepo, $pdo);
        $accessContextFactory = new PermissionContextFactory($this->session, $pdo);
        $accessApiController = new AccessApiController(
            $accessManager,
            $accessContextFactory,
            $this->psr17Factory,
            $guard
        );
        $accessDefService = new \App\Core\Access\Application\Service\AccessDefinitionService(
            $pdo,
            cacheInvalidator: static function () use ($effectiveAccessRepo, $cache): void {
                if ($effectiveAccessRepo instanceof CachedAccessRepository) {
                    $effectiveAccessRepo->invalidateCache();
                } else {
                    $cache->psr()->clear();
                }
            }
        );
        $accessDefApi = new \App\Core\Access\Presentation\Api\AccessDefinitionApiController(
            $accessDefService,
            $accessContextFactory,
            $this->psr17Factory,
            $guard
        );
        $accessWebController = new AccessWebController(
            $accessManager,
            $instanceContextManager,
            new AccessConsoleDirectoryService($structureRepo, $this->userRepository),
            $accessContextFactory,
            $sec->twig,
            $this->psr17Factory,
            $guard
        );

        return [
            'access_repo'           => $effectiveAccessRepo,
            'structure_repo'        => $structureRepo,
            'ownership_api'         => $ownershipApiController,
            'structure_api'         => $structureApiController,
            'access_api'            => $accessApiController,
            'access_web'            => $accessWebController,
            'access_definition_api' => $accessDefApi,
        ];
    }

    /**
     * Initializes global search and profile permissions services.
     *
     * @param array{
     *     menu_repo?: ?MenuRepositoryInterface,
     *     app_profile?: string,
     *     instance_context_manager?: ?InstanceContextManagerInterface,
     *     permission_guard?: ?PermissionGuard
     * } $options Additional contextual options for global search.
     * @return array{
     *     search_service: GlobalSearchService,
     *     profile_api: ProfilePermissionApiController,
     *     search_api: GlobalSearchApiController,
     *     search_settings_api: SearchSettingsApiController
     * }
     */
    public function initializeSearchAndProfilePermissions(
        ?PDO $pdo,
        string $prefix,
        MetadataRepositoryInterface $metadataRepo,
        SqlUserPreferenceRepository $userPreferenceRepo,
        ?ProfilePermissionRepositoryInterface $profileRepo,
        AccessRepositoryInterface $accessRepo,
        array $options = []
    ): array {
        $menuRepo = $options['menu_repo'] ?? null;
        $appProfile = (string) ($options['app_profile'] ?? 'admin');
        $instanceContextManager = $options['instance_context_manager'] ?? null;

        $effectiveProfileRepo = $profileRepo ?? new CachedProfilePermissionRepository(
            new SqlProfilePermissionRepository($pdo)
        );
        $profilePermissionService = new ProfilePermissionService($effectiveProfileRepo, $metadataRepo, $pdo);
        $profileContextFactory = new PermissionContextFactory($this->session, $pdo);
        $providedGuard = ($options['permission_guard'] ?? null) instanceof PermissionGuard
            ? $options['permission_guard']
            : null;
        $permissionGuard = $this->resolvePermissionGuard($providedGuard, $accessRepo, $effectiveProfileRepo, $pdo);
        $profileApiController = new ProfilePermissionApiController(
            $profilePermissionService,
            $profileContextFactory,
            $this->psr17Factory,
            $permissionGuard
        );

        $searchQueryParser = new SearchQueryParser();
        $securityFilterBuilder = new SecurityFilterClauseBuilder(null, null, $pdo);
        $sqlSearchRepo = new SqlSearchRepository(
            $pdo,
            $searchQueryParser,
            $prefix,
            $permissionGuard,
            $securityFilterBuilder
        );
        $searchModuleResolver = new SearchModuleResolver(
            $effectiveProfileRepo,
            $accessRepo,
            $pdo,
            $prefix,
            $menuRepo,
            $appProfile,
            $instanceContextManager,
            $permissionGuard
        );
        $searchFieldResolver = new SearchFieldResolver($metadataRepo, $effectiveProfileRepo, $permissionGuard);
        $globalSearchService = new GlobalSearchService(
            $metadataRepo,
            $sqlSearchRepo,
            $userPreferenceRepo,
            $searchFieldResolver,
            $searchModuleResolver
        );

        return [
            'search_service'      => $globalSearchService,
            'profile_api'         => $profileApiController,
            'search_api'          => new GlobalSearchApiController(
                $globalSearchService,
                $profileContextFactory,
                $this->psr17Factory
            ),
            'search_settings_api' => new SearchSettingsApiController(
                $globalSearchService,
                $profileContextFactory,
                $this->psr17Factory,
                null,
                $permissionGuard
            ),
        ];
    }

    private function resolvePermissionGuard(
        ?PermissionGuard $provided,
        AccessRepositoryInterface $accessRepo,
        ProfilePermissionRepositoryInterface $profileRepo,
        ?PDO $pdo
    ): PermissionGuard {
        if ($provided !== null) {
            return $provided;
        }

        $sharingPolicy = $pdo !== null
            ? \App\Core\Sharing\Application\Service\SharingFieldPolicyService::fromPdo($pdo)
            : null;

        return new PermissionGuard(
            accessRepo: $accessRepo,
            profileRepo: $profileRepo,
            sharingPolicyService: $sharingPolicy,
        );
    }
}
