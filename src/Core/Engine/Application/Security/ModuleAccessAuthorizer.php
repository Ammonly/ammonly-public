<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use Exception;

/**
 * Module-level authorization facade for non-CRUD API controllers.
 *
 * Resolves module metadata by machine name and delegates to PermissionGuard. Fails closed:
 * an unknown module, an unauthenticated actor or any guard error results in access denial.
 *
 * @package App\Core\Engine\Application\Security
 */
final readonly class ModuleAccessAuthorizer
{
    /**
     * ModuleAccessAuthorizer constructor.
     *
     * @param MetadataRepositoryInterface $metadata Module metadata repository.
     * @param PermissionGuard             $guard    Central access control guard.
     */
    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private PermissionGuard $guard
    ) {
    }

    /**
     * Determines whether the actor may read (or write) within the given module.
     *
     * @param string            $moduleName    Module machine name.
     * @param PermissionContext $context       Actor security context.
     * @param bool              $requiresWrite True to require write (update) permission.
     * @return bool True when access is granted.
     */
    public function isAllowed(string $moduleName, PermissionContext $context, bool $requiresWrite = false): bool
    {
        try {
            $module = $this->metadata->findModule($moduleName);
            if ($requiresWrite) {
                $this->guard->assertWriteAccess($module, $context);
            } else {
                $this->guard->assertReadAccess($module, $context);
            }
        } catch (Exception $e) {
            error_log(sprintf('[ModuleAccessAuthorizer] access denied to %s: %s', $moduleName, $e->getMessage()));
            return false;
        }

        return true;
    }
}
