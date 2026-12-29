<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Presentation\Htmx\DataExchangeHtmxController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route dispatcher for data import and export operations.
 *
 * @package App\Core\Bootstrap\Dispatcher
 */
final readonly class DataExchangeRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string ROUTE_PATTERN = '#^/(?:htmx/)?engine/([a-zA-Z0-9_-]+)/' .
        '(export-modal|export-download|import-modal|import-upload|import-start|import-progress(?:/\d+)?)$#';

    /**
     * DataExchangeRouteDispatcher constructor.
     *
     * @param DataExchangeHtmxController|null  $controller     Data exchange HTMX controller.
     * @param PermissionContextFactory         $contextFactory Permission context factory.
     * @param Psr17Factory                     $psr17Factory   PSR-17 response factory.
     * @param AuthenticatedOnlyMiddleware|null $authMiddleware Optional authentication gate.
     * @param CsrfMiddleware|null              $csrfMiddleware Optional CSRF guard for state-changing requests.
     */
    public function __construct(
        private ?DataExchangeHtmxController $controller,
        private PermissionContextFactory $contextFactory,
        private Psr17Factory $psr17Factory,
        private ?AuthenticatedOnlyMiddleware $authMiddleware = null,
        private ?CsrfMiddleware $csrfMiddleware = null
    ) {
    }

    /**
     * Checks if this dispatcher can handle the given path.
     */
    public function canDispatch(string $path): bool
    {
        return (bool) preg_match(self::ROUTE_PATTERN, $path);
    }

    /**
     * Dispatches the request and returns the HTTP response.
     */
    public function dispatch(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $earlyResponse = $this->resolveGuardError($path, $method);
        if ($earlyResponse !== null) {
            return $earlyResponse;
        }

        $effectiveHandler = $this->buildRequestHandler($path, $method);

        return $this->authMiddleware !== null
            ? $this->authMiddleware->process($request, $effectiveHandler)
            : $effectiveHandler->handle($request);
    }

    private function resolveGuardError(string $path, string $method): ?ResponseInterface
    {
        $isPostOnlyImport = preg_match(
            '#^/(?:htmx/)?engine/([a-zA-Z0-9_-]+)/(import-upload|import-start)$#',
            $path
        ) === 1;
        $isMutating = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        return match (true) {
            $this->controller === null => $this->psr17Factory->createResponse(404),
            $isPostOnlyImport && $method !== 'POST' =>
                $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST'),
            $isMutating && $this->csrfMiddleware === null => $this->psr17Factory->createResponse(403),
            default => null,
        };
    }

    private function buildRequestHandler(string $path, string $method): RequestHandlerInterface
    {
        $coreHandler = new class($this, $path) implements RequestHandlerInterface {
            public function __construct(
                private DataExchangeRouteDispatcher $dispatcher,
                private string $path
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->dispatcher->executeAction($this->path, $req);
            }
        };

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) || $this->csrfMiddleware === null) {
            return $coreHandler;
        }

        return new class($this->csrfMiddleware, $coreHandler) implements RequestHandlerInterface {
            public function __construct(
                private CsrfMiddleware $csrf,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->csrf->process($req, $this->next);
            }
        };
    }

    public function executeAction(string $path, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->controller === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctx = $this->contextFactory->createFromRequest($request);

        return match (true) {
            (bool) preg_match('#^/(?:htmx/)?engine/([a-zA-Z0-9_-]+)/export-modal$#', $path, $m)
                => $this->controller->actionExportModal($request, $m[1], $ctx),
            (bool) preg_match('#^/(?:htmx/)?engine/([a-zA-Z0-9_-]+)/export-download$#', $path, $m)
                => $this->controller->actionExportDownload($request, $m[1], $ctx),
            (bool) preg_match('#^/(?:htmx/)?engine/([a-zA-Z0-9_-]+)/import-modal$#', $path, $m)
                => $this->controller->actionImportModal($m[1], $ctx),
            (bool) preg_match('#^/(?:htmx/)?engine/([a-zA-Z0-9_-]+)/import-upload$#', $path, $m)
                => $this->controller->actionUploadAndAnalyze($request, $m[1], $ctx),
            (bool) preg_match('#^/(?:htmx/)?engine/([a-zA-Z0-9_-]+)/import-start$#', $path, $m)
                => $this->controller->actionStartImport($request, $m[1], $ctx),
            (bool) preg_match('#^/(?:htmx/)?engine/([a-zA-Z0-9_-]+)/import-progress/(\d+)$#', $path, $m)
                => $this->controller->actionImportProgress($m[1], (int) $m[2], $ctx),
            default => $this->psr17Factory->createResponse(404),
        };
    }
}
