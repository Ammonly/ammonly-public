<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Workspace;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Contract\ModuleWorkspaceProviderInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use Closure;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Registry of declarative `ModuleWorkspaceProviderInterface` implementations.
 */
final class ModuleWorkspaceRegistry
{
    /** @var list<ModuleWorkspaceProviderInterface> */
    private array $providers = [];

    /**
     * @param iterable<ModuleWorkspaceProviderInterface> $providers
     */
    public function __construct(iterable $providers = [])
    {
        foreach ($providers as $provider) {
            $this->register($provider);
        }
    }

    public function register(ModuleWorkspaceProviderInterface $provider): void
    {
        $this->providers[] = $provider;
    }

    /**
     * Registers a declarative module workspace callback binding (`DeclarativeCallbackWorkspaceProvider`).
     *
     * @param list<string> $moduleNames
     * @param string|Closure(ModuleMetadata, ServerRequestInterface): string $templateOrResolver
     */
    public function registerCallback(
        array $moduleNames,
        string|Closure $templateOrResolver,
        ?Closure $contextBuilder = null,
    ): void {
        $this->register(new DeclarativeCallbackWorkspaceProvider($moduleNames, $templateOrResolver, $contextBuilder));
    }

    public function resolveForModule(ModuleMetadata $module): ?ModuleWorkspaceProviderInterface
    {
        return array_find(
            $this->providers,
            static fn(ModuleWorkspaceProviderInterface $provider): bool => $provider->supports($module)
        );
    }
}
