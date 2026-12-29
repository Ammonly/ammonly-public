<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Presentation\Web\CentralEngineWebController;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route dispatcher executing authenticated CentralEngine web actions.
 *
 * @package App\Core\Bootstrap\Dispatcher
 */
final readonly class CentralEngineRouteDispatcher
{
    /**
     * CentralEngineRouteDispatcher constructor.
     */
    public function __construct(
        private CentralEngineWebController $centralEngineWebController,
        private PermissionContextFactory $contextFactory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private ?PDO $pdo = null
    ) {
    }

    /**
     * Executes matched CentralEngine web action wrapped with authentication middleware.
     *
     * @param ServerRequestInterface $request    PSR-7 request.
     * @param string                 $moduleName Target module name.
     * @param string                 $action     Action slug (create, detail, edit, index).
     * @param int|null               $recordId   Optional record primary key.
     * @return ResponseInterface Action response.
     */
    public function executeAction(
        ServerRequestInterface $request,
        string $moduleName,
        string $action,
        ?int $recordId
    ): ResponseInterface {
        $activeTier = $this->resolveActiveTier($request);
        $isSystemRoute = str_starts_with($moduleName, 'system_')
            || str_starts_with($request->getUri()->getPath(), '/system/');
        $blockedOnActive = ($isSystemRoute && !TierAccessPolicy::canManageSystemMetadata($activeTier))
            || !$this->isModuleAllowedForTier($moduleName, $activeTier);
        if ($blockedOnActive) {
            return (new Psr17Factory())->createResponse(403);
        }

        return $this->authMiddleware->process(
            $request,
            new class(
                $this->centralEngineWebController,
                $moduleName,
                $action,
                $recordId,
                $this->contextFactory,
                $this->pdo
            )
                implements RequestHandlerInterface {
                public function __construct(
                    private CentralEngineWebController $controller,
                    private string $moduleName,
                    private string $action,
                    private ?int $recordId,
                    private PermissionContextFactory $contextFactory,
                    private ?PDO $pdo = null
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $ctx = $this->contextFactory->createFromRequest($req);
                    $actorTier = AppTier::tryFromTierId($ctx->actorTierId);
                    if ($actorTier === null) {
                        return (new Psr17Factory())->createResponse(403);
                    }
                    $guard = new EngineModuleTierGuard($this->pdo);
                    $isSys = str_starts_with($this->moduleName, 'system_')
                        || str_starts_with($req->getUri()->getPath(), '/system/');
                    $blocked = ($isSys && !TierAccessPolicy::canManageSystemMetadata($actorTier))
                        || !$guard->isModuleAllowedForTier($this->moduleName, $actorTier);
                    if ($blocked) {
                        return (new Psr17Factory())->createResponse(403);
                    }

                    return match ($this->action) {
                        'create' => $this->controller->actionCreate($req, $this->moduleName, $ctx),
                        'detail' => $this->controller->actionDetail(
                            $req,
                            $this->moduleName,
                            $this->recordId ?? 0,
                            $ctx
                        ),
                        'edit'   => $this->controller->actionEdit($req, $this->moduleName, $this->recordId ?? 0, $ctx),
                        default  => $this->controller->actionIndex($req, $this->moduleName, $ctx),
                    };
                }
            }
        );
    }

    private function isModuleAllowedForTier(string $moduleName, AppTier $activeTier): bool
    {
        return (new EngineModuleTierGuard($this->pdo))->isModuleAllowedForTier($moduleName, $activeTier);
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        return ActiveTierRequestResolver::resolve($request);
    }
}
