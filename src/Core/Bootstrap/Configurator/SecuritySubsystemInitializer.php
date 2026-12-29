<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Service\YiiCapabilityAccessChecker;
use App\Core\Access\Infrastructure\Cache\CachedAccessRepository;
use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Bootstrap\Provider\UserAndAuthBootstrapProvider;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Event\RecordEventListenerRegistry;
use App\Core\Translation\Middleware\LocaleDetectionMiddleware;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\CachedProfilePermissionRepository;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use App\Modules\Workspace\Start\Users\Presentation\Api\LocaleApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Initializes translation, user authentication, profile, and access repositories for application bootstrap.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class SecuritySubsystemInitializer
{
    public function __construct(
        private Psr17Factory $psr17Factory,
        private SessionInterface $session
    ) {
    }

    /**
     * Initializes security subsystem and returns resolved context components.
     *
     * @param string                          $basePath Root application path.
     * @param PDO                             $pdo      Active database connection.
     * @param string                          $prefix   Table prefix.
     * @param SecurityAndTemplateConfigurator $sec      Security configurator.
     * @param array<string, mixed>            $context  Context resources.
     * @return array<string, mixed>
     */
    public function initialize(
        string $basePath,
        PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        array $context
    ): array {
        $tierResolver = $context['tierResolver']
            ?? new \App\Core\Tier\Application\Service\TierPrefixResolver();
        $tierContext = defined('AMMONLY_APP_PROFILE')
            ? (string) AMMONLY_APP_PROFILE
            : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $activeTier = $tierResolver->resolveTier($tierContext);

        $contextCache = ($context['cache'] ?? null) instanceof \Yiisoft\Cache\CacheInterface
            ? $context['cache']
            : null;
        if ($sec->cache !== null && $sec->cache === $contextCache) {
            $accessRepo = $sec->accessRepo;
            $profileRepo = $sec->profileRepo;
            $permissionGuard = $sec->permissionGuard;
        } else {
            $tierPrefix = \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($prefix)?->prefix();
            $accessRepo = new CachedAccessRepository(
                new SqlAccessRepository($pdo, tablePrefix: $tierPrefix),
                $contextCache
            );
            $profileRepo = new CachedProfilePermissionRepository(
                new SqlProfilePermissionRepository($pdo, tablePrefix: $tierPrefix),
                null,
                $contextCache
            );
            $permissionGuard = new PermissionGuard(
                accessRepo: $accessRepo,
                profileRepo: $profileRepo,
                sharingPolicyService: \App\Core\Sharing\Application\Service\SharingFieldPolicyService::fromPdo($pdo),
            );
        }
        $permissionContextFactory = new PermissionContextFactory($this->session, $pdo, $activeTier->value);
        $accessChecker = new YiiCapabilityAccessChecker($permissionGuard, $permissionContextFactory, $this->session);

        $i18n = new TranslationAndMenuConfigurator(
            $basePath,
            $pdo,
            $prefix,
            $sec->twig,
            $this->psr17Factory,
            [
                'metadataRepo'             => $context['metadataRepo'],
                'instanceContextManager'   => $context['instanceContextManager'],
                'appProfile'               => $activeTier->value,
                'permissionGuard'          => $permissionGuard,
                'permissionContextFactory' => $permissionContextFactory,
                'profileRepo'              => $profileRepo,
                'session'                  => $this->session,
            ]
        );

        $extRegistry = ($context['extensionRegistry'] ?? null) instanceof RecordEventListenerRegistry
            ? $context['extensionRegistry']
            : null;
        $userAuthProvider = new UserAndAuthBootstrapProvider(
            $this->psr17Factory,
            $this->session,
            $tierResolver,
            $extRegistry
        );
        [
            $authApiController,
            $mfaApiController,
            $authController,
            $eventDispatcher,
            $auditRepo,
            $currentUser,
            $userRepository
        ] = $userAuthProvider->initialize($pdo, $prefix, $sec, $accessChecker);

        $localeDetectionMiddleware = new LocaleDetectionMiddleware(
            $i18n->localeContext,
            $i18n->translator,
            $this->session
        );

        $localeApiController = new LocaleApiController(
            $i18n->localeContext,
            $i18n->translator,
            $this->session,
            $currentUser,
            $userRepository,
            $this->psr17Factory
        );

        return [
            'i18n'                      => $i18n,
            'authController'            => $authController,
            'authApiController'         => $authApiController,
            'mfaApiController'          => $mfaApiController,
            'localeApiController'       => $localeApiController,
            'localeDetectionMiddleware' => $localeDetectionMiddleware,
            'accessRepo'                => $accessRepo,
            'profileRepo'               => $profileRepo,
            'accessChecker'             => $accessChecker,
            'auditRepo'                 => $auditRepo,
            'eventDispatcher'           => $eventDispatcher,
            'currentUser'               => $currentUser,
            'userRepository'            => $userRepository,
        ];
    }
}
