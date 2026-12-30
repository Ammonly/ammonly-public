<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Workspace;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Model\CmsMenuRouteNode;
use App\Core\Engine\Application\Contract\ModuleWorkspaceProviderInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Universal `ModuleWorkspaceProviderInterface` serving modules that declare a `workspacePartial`
 * in `ModuleMetadata` without a tabular `hasList` grid (board-first configuration & operational workspaces).
 */
final readonly class MetadataDrivenModuleWorkspaceProvider implements ModuleWorkspaceProviderInterface
{
    public function supports(ModuleMetadata $module): bool
    {
        $partial = $module->workspacePartial !== null ? trim($module->workspacePartial) : '';

        return $partial !== '' && !$module->hasList;
    }

    public function resolveWorkspaceTemplate(ModuleMetadata $module, ServerRequestInterface $request): string
    {
        return trim((string) $module->workspacePartial);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildWorkspaceContext(
        ModuleMetadata $module,
        PermissionContext $permissionContext,
        ?CmsMenuRouteNode $menuRoute,
        ServerRequestInterface $request,
    ): array {
        $heading = $menuRoute?->pageHeading;

        return [
            'workspace_partial' => trim((string) $module->workspacePartial),
            'page_title'        => ($heading !== null && trim($heading) !== '') ? trim($heading) : $module->label,
        ];
    }
}
