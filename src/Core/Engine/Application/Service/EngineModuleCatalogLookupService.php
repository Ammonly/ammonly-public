<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;

/**
 * Resolves module catalog identity and cross-tier authorization rules for Engine API endpoints
 * (avatars, inline tags) so Presentation controllers stay decoupled from metadata repositories.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class EngineModuleCatalogLookupService
{
    public function __construct(
        private ?MetadataRepositoryInterface $metadataRepository = null,
    ) {
    }

    public static function fromSource(?object $source): self
    {
        if ($source instanceof self) {
            return $source;
        }

        return new self($source instanceof MetadataRepositoryInterface ? $source : null);
    }

    public function resolveModuleName(?string $explicitModuleName, ?int $moduleId, string $fallback = 'users'): ?string
    {
        if ($explicitModuleName !== null && $explicitModuleName !== '') {
            return $explicitModuleName;
        }
        if ($moduleId === null || $this->metadataRepository === null) {
            return $fallback;
        }
        $resolved = null;
        try {
            $resolved = $this->metadataRepository->findModuleById($moduleId)->name;
        } catch (ModuleNotFoundException) {
            $resolved = null;
        }

        return $resolved;
    }

    public function isModuleAuthorizedForMode(
        int $moduleId,
        PermissionContext $ctx,
        ?PermissionGuard $guard,
        string $mode,
    ): bool {
        if ($guard === null || $moduleId <= 0) {
            return false;
        }
        if ($this->metadataRepository === null) {
            return true;
        }
        $authorized = false;
        try {
            $module = $this->metadataRepository->findModuleById($moduleId);
            CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $ctx);
            $authorized = $guard->canView($ctx, 'module', $module->name)
                && ($mode !== 'edit' || $guard->canAction($ctx, 'edit', $module->name));
        } catch (ModuleNotFoundException | PermissionDeniedException) {
            $authorized = false;
        }

        return $authorized;
    }
}
