<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGateway;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Enforces authenticated tier boundaries and CBAC module permissions before remote or cross-tier Engine gateway calls.
 */
final readonly class RemoteCrudAccessGuard
{
    public static function guardModuleAndLevel(
        UniversalCrudService $crudService,
        string $moduleNameOrId,
        ?string $rawLevel,
        PermissionContext $context
    ): ?string {
        $resolvedModuleName = $moduleNameOrId;
        if (ctype_digit($moduleNameOrId)) {
            $resolvedModule = $crudService->getMetadataRepository()->findModuleById((int) $moduleNameOrId);
            $resolvedModuleName = $resolvedModule->name;
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($resolvedModuleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($rawLevel, $context);

        return self::normalizeEffectiveModuleLevel($resolvedModuleName, $rawLevel, $safeLevel);
    }

    public static function normalizeEffectiveModuleLevel(
        string $moduleName,
        ?string $rawLevel,
        ?string $safeLevel,
        ?AppTier $activeTier = null
    ): ?string {
        if (SqlModuleCatalogReader::isControlPlaneOnlyModule($moduleName)) {
            return AppTier::panel()->value;
        }
        if (
            ($rawLevel === null || trim($rawLevel) === '')
            && BootstrapModuleCatalogConfig::hasCapability($moduleName, 'menu_navigation')
        ) {
            $resolvedTier = $activeTier ?? (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolveTier();

            return !$resolvedTier->isPanel()
                ? $resolvedTier->value
                : (SystemLevelResolver::resolveSessionLevel() ?? AppTier::panel()->value);
        }

        return $safeLevel;
    }

    public static function authorizeOperation(
        UniversalCrudService $crudService,
        string $moduleNameOrId,
        PermissionContext $context,
        string $operation
    ): void {
        if (!$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($moduleNameOrId);
        }

        $guard = $crudService->getGuard();
        $meta = $crudService->getMetadataRepository();

        try {
            $module = ctype_digit($moduleNameOrId)
                ? $meta->findModuleById((int) $moduleNameOrId)
                : $meta->findModule($moduleNameOrId);

            if ($operation === 'read') {
                $guard->assertReadAccess($module, $context);
                return;
            }
            if ($operation === 'delete') {
                $guard->assertDeleteAccess($module, $context);
                return;
            }
            $writeAction = $operation === 'create' ? 'create' : 'update';
            $guard->assertWriteAccess($module, $context, null, [], 'user', $writeAction);
        } catch (ModuleNotFoundException) {
            $actionKey = $operation === 'update' ? 'edit' : $operation;
            $allowed = $operation === 'read'
                ? $guard->canView($context, 'module', $moduleNameOrId)
                : $guard->canAction($context, $actionKey, $moduleNameOrId);
            if (!$allowed) {
                throw PermissionDeniedException::superuserRequired($moduleNameOrId);
            }
        }
    }

    public static function resolveRemoteInstance(
        ?InstanceContextManagerInterface $instanceContextManager,
        ?RemoteInstanceEngineGatewayInterface $remoteGateway,
        ?string $level = null,
        bool $requireExplicitGatewayForManager = true
    ): ?UserInstance {
        if ($instanceContextManager?->isRemote()) {
            $active = $instanceContextManager->getActiveInstance();
            if ($active !== null && (!$requireExplicitGatewayForManager || $remoteGateway !== null)) {
                return $active;
            }
        }

        return SystemLevelResolver::resolveCrossTierInstance($level);
    }

    public static function resolveGateway(
        ?RemoteInstanceEngineGatewayInterface $remoteGateway
    ): RemoteInstanceEngineGatewayInterface {
        return $remoteGateway ?? new RemoteInstanceEngineGateway(new RemoteInstanceApiClient());
    }

    public static function isEngineCreateAllowed(
        UniversalCrudService $crudService,
        string $module,
        ?string $level,
        PermissionContext $ctx,
        bool $isRemote
    ): bool {
        if (!$ctx->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($module);
        }
        $meta = $crudService->getMetadataRepository();
        try {
            $lookup = SystemLevelResolver::resolveModuleLookupName($module, $level, $meta);
            $resolved = ctype_digit($lookup) ? $meta->findModuleById((int) $lookup) : $meta->findModule($lookup);
            $crudService->getGuard()->assertWriteAccess($resolved, $ctx, null, [], 'user', 'create');

            return $resolved->supportsEngineCreate();
        } catch (ModuleNotFoundException $e) {
            if (!$isRemote) {
                throw $e;
            }

            return (new \App\Core\Engine\Domain\Model\ModuleMetadata(
                0, 'crud', $module, $module, '', '', '', '1.0.0', true, '', '', '', 'id'
            ))->supportsEngineCreate();
        }
    }
}
