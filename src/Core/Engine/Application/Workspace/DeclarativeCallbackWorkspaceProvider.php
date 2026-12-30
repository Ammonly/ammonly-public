<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Workspace;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Model\CmsMenuRouteNode;
use App\Core\Engine\Application\Contract\ModuleWorkspaceProviderInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use Closure;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Declarative adapter binding one or more module names to an interior Twig template and Application-Service
 * context factory (`ModuleWorkspaceProviderInterface`).
 */
final readonly class DeclarativeCallbackWorkspaceProvider implements ModuleWorkspaceProviderInterface
{
    /** @var list<string> */
    private array $supportedModules;

    /**
     * @param list<string> $moduleNames
     * @param string|Closure(ModuleMetadata, ServerRequestInterface): string $templateOrResolver
     * @param Closure|null $contextBuilder
     */
    public function __construct(
        array $moduleNames,
        private string|Closure $templateOrResolver,
        private ?Closure $contextBuilder = null,
    ) {
        $this->supportedModules = array_values(array_unique(array_filter(
            array_map(static fn(string $m): string => strtolower(trim($m)), $moduleNames),
            static fn(string $m): bool => $m !== ''
        )));
    }

    public function supports(ModuleMetadata $module): bool
    {
        return in_array(strtolower(trim($module->name)), $this->supportedModules, true);
    }

    public function resolveWorkspaceTemplate(ModuleMetadata $module, ServerRequestInterface $request): string
    {
        return $this->templateOrResolver instanceof Closure
            ? ($this->templateOrResolver)($module, $request)
            : $this->templateOrResolver;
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
        if ($this->contextBuilder === null) {
            return [];
        }

        return ($this->contextBuilder)($module, $permissionContext, $menuRoute, $request);
    }
}
