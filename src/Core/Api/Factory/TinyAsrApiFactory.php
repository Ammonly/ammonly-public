<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Asr\Application\Service\TinyAsrManagementService;
use App\Core\Asr\Application\Service\TinyAsrPackStorageService;
use App\Core\Asr\Application\Service\TinyAsrTierDistributionService;
use App\Core\Asr\Infrastructure\Repository\SqlTinyAsrIntegrationRepository;
use App\Core\Asr\Presentation\Api\TinyAsrAdminApiController;
use App\Core\Asr\Presentation\Api\TinyAsrPackAndSyncApiController;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use ReflectionObject;
use UnexpectedValueException;
use Yiisoft\Session\SessionInterface;

/**
 * Factory assembling TinyASR API controllers while keeping Presentation isolated from PDO.
 *
 * @package App\Core\Api\Factory
 */
final readonly class TinyAsrApiFactory
{
    public static function createAdminController(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        ?string $rootDir = null,
        ?TierApiClientInterface $tierClient = null,
    ): ?TinyAsrAdminApiController {
        $service = self::createManagementService($engineApi, null, $rootDir, $tierClient);
        if ($service === null || $guard === null) {
            return null;
        }

        return new TinyAsrAdminApiController($service, $factory, $guard);
    }

    public static function createPackAndSyncController(
        ResponseFactoryInterface $factory,
        ?SessionInterface $session = null,
        ?CentralEngineApiController $engineApi = null,
        ?PDO $pdo = null,
        ?string $rootDir = null,
    ): ?TinyAsrPackAndSyncApiController {
        $service = self::createManagementService($engineApi, $pdo, $rootDir);

        return $service !== null
            ? new TinyAsrPackAndSyncApiController($service, $factory, $session)
            : null;
    }

    public static function createManagementService(
        ?CentralEngineApiController $engineApi = null,
        ?PDO $explicitPdo = null,
        ?string $rootDir = null,
        ?TierApiClientInterface $tierClient = null,
    ): ?TinyAsrManagementService {
        $pdo = $explicitPdo
            ?? self::extractPdo($engineApi)
            ?? FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null) {
            return null;
        }
        $resolvedRoot = $rootDir ?? dirname(__DIR__, 4);
        $repo = new SqlTinyAsrIntegrationRepository($pdo);
        $storage = new TinyAsrPackStorageService($resolvedRoot);
        $distributor = new TinyAsrTierDistributionService($repo, $storage, $tierClient);

        return new TinyAsrManagementService($repo, $storage, $distributor);
    }

    private static function extractPdo(?CentralEngineApiController $engineApi): ?PDO
    {
        if ($engineApi === null) {
            return null;
        }
        $ref = new ReflectionObject($engineApi);
        $isInit = $ref->hasProperty('crudService') && $ref->getProperty('crudService')->isInitialized($engineApi);

        try {
            return $isInit ? $engineApi->getPdo() : null;
        } catch (UnexpectedValueException) {
            return null;
        }
    }
}
