<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Event\SystemEventDispatcher;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsServiceInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Cache\CacheInterface;
use App\Core\Format\Application\Service\UserNumberFormatService;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Bootstrap Engine Configuration Context DTO.
 *
 * Encapsulates core system and infrastructure dependencies required by BootstrapEngineFactory.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class BootstrapEngineContext
{
    /**
     * BootstrapEngineContext constructor.
     *
     * @param PDO                                        $pdo                    Active PDO connection.
     * @param string                                     $prefix                 Database table prefix.
     * @param TwigEnvironment                            $twig                   Configured Twig environment.
     * @param SystemEventDispatcher                      $eventDispatcher        System event bus.
     * @param SqlAuditRepository                         $auditRepo              SQL audit log repository.
     * @param MetadataRepositoryInterface                $metadataRepo           Metadata repository instance.
     * @param CacheInterface                             $cache                  Cache interface.
     * @param Psr17Factory                               $psr17Factory           PSR-17 Factory instance.
     * @param DynamicDataProviderRegistry|null           $dataProviderRegistry   Dynamic data provider registry.
     * @param SystemDiagnosticsServiceInterface|null     $diagnosticsService     Diagnostics service.
     * @param InstanceContextManagerInterface|null       $instanceContextManager Instance context manager.
     * @param RemoteInstanceEngineGatewayInterface|null  $remoteGateway         Remote instance gateway.
     * @param AccessRepositoryInterface|null             $accessRepo             Access repository instance.
     * @param ProfilePermissionRepositoryInterface|null  $profileRepo            Profile repository instance.
     * @param SessionInterface|null                      $session                Session interface instance.
     * @param string                                     $appProfile             Application deployment profile.
     */
    public function __construct(
        public PDO                                    $pdo,
        public string                                 $prefix,
        public TwigEnvironment                        $twig,
        public SystemEventDispatcher                  $eventDispatcher,
        public SqlAuditRepository                     $auditRepo,
        public MetadataRepositoryInterface            $metadataRepo,
        public CacheInterface                         $cache,
        public Psr17Factory                           $psr17Factory,
        public ?DynamicDataProviderRegistry           $dataProviderRegistry = null,
        public ?SystemDiagnosticsServiceInterface     $diagnosticsService = null,
        public ?InstanceContextManagerInterface       $instanceContextManager = null,
        public ?RemoteInstanceEngineGatewayInterface  $remoteGateway = null,
        public ?AccessRepositoryInterface             $accessRepo = null,
        public ?ProfilePermissionRepositoryInterface  $profileRepo = null,
        public ?SessionInterface                      $session = null,
        public string                                 $appProfile = 'user',
        public ?PDO                                   $userPdo = null,
        public ?TranslatorInterface                   $translator = null,
        public ?UserNumberFormatService               $formatService = null,
        public ?\App\Core\Engine\Application\Security\PermissionContextFactory $contextFactory = null,
        public ?\App\Core\Engine\Application\Security\PermissionGuard $permissionGuard = null,
        public ?string $basePath = null,
        public ?\App\Core\Engine\Application\Registry\UiTypeRegistry $uiTypeRegistry = null,
    ) {
    }
}
