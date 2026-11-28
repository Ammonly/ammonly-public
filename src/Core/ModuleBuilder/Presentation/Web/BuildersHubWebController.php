<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;

/**
 * Web Controller rendering the interactive Builders Hub dashboard.
 *
 * Provides a unified overview and launchpad for all visual wizards and builders:
 * Module & Field Builder, Email Template Builder, and PDF Template Builder.
 *
 * @package App\Core\ModuleBuilder\Presentation\Web
 */
final readonly class BuildersHubWebController
{
    /**
     * @param Psr17Factory         $psr17           PSR-17 response factory.
     * @param PermissionGuard|null $permissionGuard Repository-backed central permission guard (fail-close).
     */
    public function __construct(
        private Psr17Factory $psr17,
        private ?PermissionGuard $permissionGuard = null
    ) {
    }

    /**
     * Handles GET /system/builders request.
     *
     * @param PermissionContext|null $context Optional caller permission context.
     * @return ResponseInterface Redirect or authorization response.
     */
    public function actionIndex(?PermissionContext $context = null): ResponseInterface
    {
        if ($context === null || !$context->isAuthenticated()) {
            return $this->psr17->createResponse(302)->withHeader('Location', '/auth/login');
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canTool($context, 'module_builder')) {
            return $this->psr17->createResponse(403);
        }

        return $this->psr17->createResponse(302)
            ->withHeader('Location', '/system/modules/builder/new');
    }
}
