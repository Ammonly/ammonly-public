<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\ActorApiCompilerService;
use App\Core\Api\Application\Compiler\ApiManifestInvalidationService;
use App\Core\Api\Application\Compiler\OpenApiSpecFilterService;
use App\Core\Api\Application\Compiler\TierApiCompilerService;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Panel\Identity\SystemApi\Application\Service\ApiAccountProvisioningService;
use App\Modules\Panel\Identity\SystemApi\Infrastructure\Repository\SqlApiAccountAdminRepository;
use App\Modules\Panel\Identity\SystemApi\Infrastructure\Repository\SqlSecurityConfigVersionRepository;
use App\Modules\Panel\Identity\SystemApi\Presentation\Api\SystemApiAuditAndRollbackController;
use App\Modules\Panel\Identity\SystemApi\Presentation\Api\SystemApiInspectorController;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;

/**
 * Bootstrap composition provider assembling SystemApiInspectorController at the DI root.
 *
 * @package App\Core\Bootstrap\Provider
 */
final readonly class SystemApiInspectorBootstrapProvider
{
    public static function create(
        ResponseFactoryInterface $responseFactory,
        PDO $pdo,
        PermissionGuard $permissionGuard,
    ): SystemApiInspectorController {
        $accountRepo = new SqlApiAccountAdminRepository($pdo);
        $versionRepo = new SqlSecurityConfigVersionRepository($pdo);
        $tierCompiler = new TierApiCompilerService($pdo);
        $actorCompiler = new ActorApiCompilerService($tierCompiler, $permissionGuard);

        return new SystemApiInspectorController(
            $responseFactory,
            $accountRepo,
            new ApiAccountProvisioningService($accountRepo, $versionRepo, null, $permissionGuard),
            $actorCompiler,
            new ApiManifestInvalidationService($tierCompiler, $actorCompiler),
            new OpenApiSpecFilterService(),
            $permissionGuard
        );
    }

    public static function createAuditAndRollback(
        ResponseFactoryInterface $responseFactory,
        PDO $pdo,
        PermissionGuard $permissionGuard,
    ): SystemApiAuditAndRollbackController {
        $accountRepo = new SqlApiAccountAdminRepository($pdo);
        $versionRepo = new SqlSecurityConfigVersionRepository($pdo);
        $tierCompiler = new TierApiCompilerService($pdo);
        $actorCompiler = new ActorApiCompilerService($tierCompiler, $permissionGuard);

        return new SystemApiAuditAndRollbackController(
            $responseFactory,
            $accountRepo,
            $versionRepo,
            new ApiAccountProvisioningService($accountRepo, $versionRepo, null, $permissionGuard),
            new ApiManifestInvalidationService($tierCompiler, $actorCompiler),
            $permissionGuard
        );
    }
}
