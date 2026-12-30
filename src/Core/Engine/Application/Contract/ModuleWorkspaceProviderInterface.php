<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Model\CmsMenuRouteNode;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Declarative contract for a module's primary workspace ("Primary Module Workspace" / `module_workspace`).
 *
 * Allows specialized modules (e.g. `dashboard`, `about_licenses`, `taxes`, `discounts`, `currencies`,
 * `line_items`, `data_mapping`, `server_instances`, `sync_monitor`, `account_lockouts`, `maps`, `webmail`)
 * to supply their interior Twig partial and domain view context while the central engine handles
 * authentication, CBAC `PermissionGuard`, `VisibilityAccessEvaluator`, `MenuRouteContext`,
 * `#1080` `ViewTemplateResolverService`, `PositionManager` (`?tp=1`), and `X-Ammonly-Surface` swaps.
 */
interface ModuleWorkspaceProviderInterface
{
    /**
     * Checks whether this provider renders the primary workspace for `$module`.
     */
    public function supports(ModuleMetadata $module): bool;

    /**
     * Returns the interior Twig template / partial rendered inside the universal workspace shell.
     */
    public function resolveWorkspaceTemplate(ModuleMetadata $module, ServerRequestInterface $request): string;

    /**
     * Builds the domain view variables passed to the workspace template (via Application Services / APIs, zero PDO).
     *
     * @return array<string, mixed>
     */
    public function buildWorkspaceContext(
        ModuleMetadata $module,
        PermissionContext $permissionContext,
        ?CmsMenuRouteNode $menuRoute,
        ServerRequestInterface $request,
    ): array;
}
