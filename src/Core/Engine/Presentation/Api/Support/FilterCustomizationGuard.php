<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\DefaultModuleFilterMaterializerInterface;
use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared fail-close authorization and cache-invalidation helper for per-user filter customizations.
 *
 * @package App\Core\Engine\Presentation\Api\Support
 */
final readonly class FilterCustomizationGuard
{
    use ApiResponseTrait;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepo,
        private Psr17Factory $psr17,
        private ?PermissionGuard $guard = null,
    ) {
    }

    public function resolveContext(ServerRequestInterface $request, ?PermissionContext $context): ?PermissionContext
    {
        if ($context !== null) {
            return $context;
        }
        $attr = $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : null;
    }

    public function authorizeModuleRead(string $moduleName, PermissionContext $ctx): ModuleMetadata
    {
        if ($this->guard === null) {
            throw new PermissionDeniedException('Access denied.');
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $ctx);
        $module = $this->metadataRepo->findModule($moduleName);
        if (
            $ctx->actorTierId !== AppTier::panel()->tierId()
            && !$module->isPanelManaged()
            && $module->tableName !== ''
            && $module->getTier()->tierId() !== $ctx->actorTierId
        ) {
            throw new PermissionDeniedException('Cross-tier module access is forbidden.');
        }
        $this->guard->assertReadAccess($module, $ctx);

        return $module;
    }

    public function resolveTargetFilterId(ModuleMetadata $module, int $filterId, PermissionContext $ctx): int
    {
        if ($filterId !== 0) {
            return $filterId;
        }
        if ($this->metadataRepo instanceof DefaultModuleFilterMaterializerInterface) {
            return $this->metadataRepo->ensureDefaultModuleFilterId($module->id, $ctx->actorUserId);
        }
        $defaultFilter = $this->metadataRepo->findFilter($module->id, null, $ctx->actorUserId);

        return ($defaultFilter->id > 0 && $defaultFilter->moduleId === $module->id) ? $defaultFilter->id : 0;
    }

    public function assertFilterAccessibleForModule(
        ModuleMetadata $module,
        int $filterId,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($filterId <= 0) {
            return $this->jsonError($this->psr17, 'Filter not found.', 404);
        }
        $resolved = $this->metadataRepo->findFilter($module->id, $filterId, $ctx->actorUserId);
        if ($resolved->id !== $filterId || $resolved->moduleId !== $module->id) {
            return $this->jsonError($this->psr17, 'Filter not found or inaccessible.', 404);
        }

        return null;
    }

    public function invalidateFilterMetadata(int $moduleId, int $filterId, int $userId): void
    {
        if ($this->metadataRepo instanceof MetadataCacheInvalidatorInterface) {
            $this->metadataRepo->invalidateFilters($moduleId, $filterId, $userId);
        }
        $this->metadataRepo->clearCache($moduleId);
    }
}
