<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Modules\Panel\System\Menu\Application\Service\MenuManagementService;
use App\Modules\Panel\System\Menu\Application\Service\MenuManagementServiceInterface;
use App\Modules\Panel\System\Menu\Application\Service\MenuPresentationApplicationService;
use App\Modules\Panel\System\Menu\Application\Service\MenuRecordsQueryService;
use App\Modules\Panel\System\Menu\Application\Service\MenuTreeBuilderInterface;
use App\Modules\Panel\System\Menu\Application\Service\MenuTreeBuilderService;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuManagementRepositoryInterface;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuRecordsQueryRepositoryInterface;
use App\Modules\Panel\System\Menu\Infrastructure\Repository\SqlMenuManagementRepository;
use App\Modules\Panel\System\Menu\Infrastructure\Repository\SqlMenuRecordsQueryRepository;
use App\Modules\Panel\System\Menu\Infrastructure\Repository\SqlMenuRepository;
use App\Modules\Panel\System\Menu\Presentation\Api\MenuApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\Session\SessionInterface;

/**
 * MenuModuleServiceProvider.
 *
 * Configures and registers menu navigation repository, management service, and REST API controller.
 *
 * @package App\Modules\Panel\System\Menu\Config
 */
final class MenuModuleServiceProvider implements ServiceProviderInterface
{
    /** @var list<string> */
    public const array PROVIDER_PROFILES = ['panel', 'workspace', 'cms'];

    /**
     * @return array<string, mixed> Definitions mapping for PSR-11 container.
     */
    public function getDefinitions(): array
    {
        return [
            SqlMenuRepository::class => static fn(PDO $pdo): SqlMenuRepository => new SqlMenuRepository($pdo),

            SqlMenuRecordsQueryRepository::class => static fn(
                PDO $pdo,
            ): SqlMenuRecordsQueryRepository => new SqlMenuRecordsQueryRepository($pdo),

            MenuRecordsQueryRepositoryInterface::class => static fn(
                SqlMenuRecordsQueryRepository $repo,
            ): MenuRecordsQueryRepositoryInterface => $repo,

            MenuRecordsQueryService::class => static fn(
                MenuRecordsQueryRepositoryInterface $repo,
            ): MenuRecordsQueryService => new MenuRecordsQueryService($repo),

            SqlMenuManagementRepository::class => static fn(
                PDO $pdo,
            ): SqlMenuManagementRepository => new SqlMenuManagementRepository($pdo),

            MenuManagementRepositoryInterface::class => static fn(
                SqlMenuManagementRepository $repo,
            ): MenuManagementRepositoryInterface => $repo,

            MenuManagementService::class => static fn(
                MenuManagementRepositoryInterface $repo,
            ): MenuManagementService => new MenuManagementService($repo),

            MenuManagementServiceInterface::class => static fn(
                MenuManagementService $service,
            ): MenuManagementServiceInterface => $service,

            MenuTreeBuilderService::class => static fn(
                ContainerInterface $c,
                SqlMenuRepository $menuRepo,
            ): MenuTreeBuilderService => self::createTreeBuilder($c, $menuRepo),

            MenuTreeBuilderInterface::class => static fn(
                MenuTreeBuilderService $builder,
            ): MenuTreeBuilderInterface => $builder,

            MenuApiController::class => static fn(
                ContainerInterface $c,
                Psr17Factory $psr17,
                SqlMenuRepository $menuRepo,
                PDO $pdo,
                TwigEnvironment $twig,
                MenuManagementServiceInterface $managementService,
                MenuTreeBuilderInterface $treeBuilder
            ): MenuApiController => self::createApiController(
                $c,
                $psr17,
                $menuRepo,
                $pdo,
                $twig,
                $managementService,
                $treeBuilder
            ),
        ];
    }

    /**
     * @return array<string, mixed> Service extensions mapping.
     */
    public function getExtensions(): array
    {
        return [];
    }

    private static function createTreeBuilder(
        ContainerInterface $c,
        SqlMenuRepository $menuRepo,
    ): MenuTreeBuilderService {
        return new MenuTreeBuilderService(
            menuRepository: $menuRepo,
            metadataRepo: self::resolveOptional($c, MetadataRepositoryInterface::class),
            profileRepo: self::resolveOptional($c, ProfilePermissionRepositoryInterface::class),
            session: self::resolveOptional($c, SessionInterface::class),
            permissionGuard: self::resolveOptional($c, PermissionGuard::class),
        );
    }

    private static function createApiController(
        ContainerInterface $c,
        Psr17Factory $psr17,
        SqlMenuRepository $menuRepo,
        PDO $pdo,
        TwigEnvironment $twig,
        MenuManagementServiceInterface $managementService,
        MenuTreeBuilderInterface $treeBuilder,
    ): MenuApiController {
        $prefix = (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $queryRepo = new SqlMenuRecordsQueryRepository($pdo, $prefix);
        $runtime = new MenuPresentationApplicationService(
            menuRepository: $menuRepo,
            connection: $pdo,
            tablePrefix: $prefix,
            metadataSource: self::resolveOptional($c, MetadataRepositoryInterface::class),
            options: [
                'profileRepo'         => self::resolveOptional($c, ProfilePermissionRepositoryInterface::class),
                'treeBuilder'         => $treeBuilder,
                'managementService'   => $managementService,
                'permissionGuard'     => self::resolveOptional($c, PermissionGuard::class),
                'session'             => self::resolveOptional($c, SessionInterface::class),
                'recordsQueryService' => new MenuRecordsQueryService($queryRepo),
            ]
        );

        return new MenuApiController(
            responseFactory: $psr17,
            menuRepository: $runtime,
            pdo: $pdo,
            twig: $twig,
            tablePrefix: $prefix,
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T|null
     */
    private static function resolveOptional(ContainerInterface $c, string $id): ?object
    {
        /** @var T|null */
        return $c->has($id) ? $c->get($id) : null;
    }
}
