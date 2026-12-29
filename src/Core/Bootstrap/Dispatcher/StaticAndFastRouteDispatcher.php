<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Presentation\Web\OpenApiDocController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Router\AppRouterFactory;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Seo\Presentation\Web\TierWebManifestResponder;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Presentation\Api\ServerInstancesApiController;
use App\Core\Tier\Presentation\Web\ServerInstancesWebController;
use App\Modules\Panel\Server\About\Presentation\Web\AboutLicensesWebController;
use App\Modules\Panel\Server\About\Presentation\Web\AboutRequirementsWebController;
use App\Modules\Workspace\Desk\Calendar\Presentation\Web\CalendarRsvpWebController;
use App\Modules\Panel\Logs\LogsApi\Presentation\Api\JsErrorLogApiController;
use App\Modules\Panel\System\Pdf\Presentation\Web\DocumentVerificationWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use App\Modules\Workspace\Support\Tickets\Application\Service\TicketCsatSurveyService;
use App\Modules\Workspace\Support\Tickets\Presentation\Web\Controller\TicketCsatController;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Router\Route;

/**
 * Route dispatcher for static patterns, documentation endpoints, and FastRoute matches.
 *
 * @package App\Core\Bootstrap\Dispatcher
 */
final readonly class StaticAndFastRouteDispatcher
{
    public function __construct(
        private OpenApiDocController $openApiDocController,
        private JsErrorLogApiController $jsErrorLogApiController,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private Psr17Factory $psr17Factory,
        private ?DocumentVerificationWebController $documentVerificationWebController = null,
        private ?CalendarRsvpWebController $calendarRsvpWebController = null,
        private ?AboutRequirementsWebController $aboutRequirementsWebController = null,
        private ?ServerInstancesWebController $userInstancesWebController = null,
        private ?ServerInstancesApiController $userInstancesApiController = null,
        private ?TwigEnvironment $twig = null,
        private ?AboutLicensesWebController $aboutLicensesWebController = null,
        private ?PDO $pdo = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?string $appProfile = null,
        private ?ContainerInterface $container = null,
        private ?CsrfMiddleware $csrfMiddleware = null,
    ) {
    }

    /** Dispatches FastRoute route name or generic Route action if handled. */
    public function dispatchFastRouteMatch(
        string $routeName,
        ServerRequestInterface $request,
        ?Route $matchedRoute = null,
    ): ?ResponseInterface {
        return match ($routeName) {
            'api_doc_ui', 'api_doc_ui_slash'           => $this->dispatchOpenApi($request, null, false),
            'api_doc_tier_ui', 'api_doc_tier_ui_slash' => $this->dispatchOpenApi(
                $request, $this->resolveStringAttribute($request, 'tierName'), false
            ),
            'openapi_spec'                             => $this->dispatchOpenApi($request, null, true),
            'openapi_tier_spec', 'openapi_tier_root_spec', 'openapi_tier_root_spec_slash'
                => $this->dispatchOpenApi(
                    $request, $this->resolveStringAttribute($request, 'tierName'), true
                ),
            'js_error_log'               => $this->dispatchJsErrorLogRoute($request, false),
            'csp_violation_log'          => $this->dispatchJsErrorLogRoute($request, true),
            'api_admin_server_instances' => $this->dispatchUserInstancesApiRoute($request),
            'web_document_verify'        => $this->dispatchDocumentVerifyRoute($request),
            'web_calendar_rsvp'          => $this->dispatchCalendarRsvpRoute($request),
            'web_calendar_rsvp_download' => $this->dispatchCalendarRsvpDownloadRoute($request),
            'web_ticket_csat_survey'     => $this->dispatchTicketCsatRoute($request),
            'web_about_requirements', 'web_admin_about_requirements' => $this->dispatchAboutRequirementsRoute($request),
            'web_about_licenses', 'web_admin_about_licenses', 'web_about_libraries', 'web_admin_about_libraries'
                => $this->dispatchAboutLicensesRoute($request),
            'web_about_security', 'web_admin_about_security'         => $this->dispatchAboutSecurityRoute($request),
            'web_server_instances', 'web_admin_server_instances'     => $this->dispatchUserInstancesRoute($request),
            'web_pwa_manifest', 'web_tier_pwa_manifest'              => TierWebManifestResponder::respond(
                $request,
                $this->psr17Factory,
                $this->appProfile,
                function (AppTier $t): ?string {
                    if ($this->pdo === null) { return null; }
                    $cls = \App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver::class;
                    $tierName = $cls::getString('app_name_' . $t->value, $this->pdo, $t->prefix());
                    return $tierName !== '' ? $tierName : $cls::getString('app_name', $this->pdo, $t->prefix());
                }
            ),
            default => (new FastRouteActionInvoker(
                $this->psr17Factory, $this->authMiddleware, $this->container, $this->pdo,
                $this->twig, $this->contextFactory, $this->permissionGuard, $this->csrfMiddleware
            ))->invoke($matchedRoute, $request),
        };
    }

    /** Resolves a path against the tier-scoped FastRoute URL matcher and dispatches the matched route. */
    public function dispatchStaticRoutes(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $targetRequest = $request->getUri()->getPath() === $path
            ? $request
            : $request->withUri($request->getUri()->withPath($path));

        $matchResult = AppRouterFactory::createMatcher(null, $this->appProfile)->match($targetRequest);
        if (!$matchResult->isSuccess()) {
            return null;
        }

        foreach ($matchResult->arguments() as $argName => $argValue) {
            $targetRequest = $targetRequest->withAttribute($argName, $argValue);
        }

        $route = $matchResult->route();

        return $this->dispatchFastRouteMatch((string) $route->getData('name'), $targetRequest, $route);
    }

    private function resolveStringAttribute(ServerRequestInterface $request, string $name): ?string
    {
        $val = $request->getAttribute($name);
        return is_string($val) && $val !== '' ? $val : null;
    }

    private function dispatchOpenApi(
        ServerRequestInterface $request,
        ?string $tier,
        bool $isSpec
    ): ResponseInterface {
        $render = fn(ServerRequestInterface $req): ResponseInterface => $isSpec
            ? $this->openApiDocController->jsonSpec($tier, $req)
            : $this->openApiDocController->ui($tier, $req);
        if (OpenApiDocController::hasValidDocToken($request)) {
            return $render($request);
        }

        return $this->processAuthenticated(
            $request,
            function (ServerRequestInterface $req) use ($tier, $render): ResponseInterface {
                $denied = \App\Core\Api\Application\Security\OpenApiDocAccessGuard::authorizeSessionRequest(
                    $req, $tier, $this->contextFactory, $this->permissionGuard,
                    $this->appProfile, $this->psr17Factory
                );

                return $denied ?? $render($req);
            }
        );
    }

    private function dispatchUserInstancesApiRoute(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canAccessServerInstances($request)) {
            $res = $this->psr17Factory->createResponse(403)
                ->withHeader('Content-Type', 'application/json; charset=UTF-8');
            $res->getBody()->write((string) json_encode([
                'success' => false,
                'error'   => 'Access denied to server instances topology.',
            ], JSON_THROW_ON_ERROR));

            return $res;
        }

        $apiController = $this->resolveUserInstancesApiController();
        $ctx = $this->contextFactory?->createFromRequest($request);

        return $this->processAuthenticated(
            $request,
            static fn(ServerRequestInterface $req): ResponseInterface => $apiController->list($req, $ctx)
        );
    }

    private function canAccessServerInstances(ServerRequestInterface $request): bool
    {
        if (
            !$this->resolveActiveTier($request)->isControlPlane()
            || $this->permissionGuard === null
            || $this->contextFactory === null
        ) {
            return false;
        }

        $ctx = $this->contextFactory->createFromRequest($request);
        if (!$ctx->isAuthenticated() || $ctx->actorTierId !== AppTier::controlPlane()->tierId()) {
            return false;
        }

        return $this->permissionGuard->canView($ctx, 'server_instances')
            || $this->permissionGuard->canTool($ctx, 'server_instances')
            || $this->permissionGuard->canTool($ctx, 'system_settings');
    }

    private function guardAboutDiagnosticsRoute(ServerRequestInterface $request): ?ResponseInterface
    {
        if (!$this->resolveActiveTier($request)->isControlPlane()) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctx = $this->permissionGuard !== null ? $this->contextFactory?->createFromRequest($request) : null;
        if ($this->permissionGuard === null || $ctx === null || !$ctx->isAuthenticated()) {
            return $this->psr17Factory->createResponse(403);
        }

        $allowed = $this->permissionGuard->canView($ctx, 'about_requirements')
            || $this->permissionGuard->canView($ctx, 'about_licenses')
            || $this->permissionGuard->canView($ctx, 'about')
            || $this->permissionGuard->canView($ctx, 'settings')
            || $this->permissionGuard->canTool($ctx, 'system_settings')
            || $this->permissionGuard->canTool($ctx, 'system_console');

        return $allowed ? null : $this->psr17Factory->createResponse(403);
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        return ActiveTierRequestResolver::resolve($request, $this->appProfile);
    }

    private function resolveUserInstancesApiController(): ServerInstancesApiController
    {
        $registryRepo = new \App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository($this->pdo);

        return $this->userInstancesApiController ?? new ServerInstancesApiController(
            $this->psr17Factory,
            new TierTopologyService($this->pdo),
            new \App\Core\Tier\Application\Service\ClusterPairingService($registryRepo),
            null,
            $this->permissionGuard
        );
    }

    /**
     * @param (Closure(ServerRequestInterface): ResponseInterface)|null $handler
     */
    private function dispatchGuardedAboutRoute(ServerRequestInterface $request, ?Closure $handler): ResponseInterface
    {
        $denied = $this->guardAboutDiagnosticsRoute($request);
        if ($denied !== null) {
            return $denied;
        }
        if ($handler === null) {
            return $this->psr17Factory->createResponse(404);
        }
        $ctx = $this->contextFactory?->createFromRequest($request);
        $authedReq = $ctx !== null
            ? $request->withAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE, $ctx)
            : $request;

        return $this->processAuthenticated($authedReq, $handler);
    }

    private function dispatchAboutRequirementsRoute(ServerRequestInterface $request): ResponseInterface
    {
        $ctrl = $this->aboutRequirementsWebController;
        return $this->dispatchGuardedAboutRoute(
            $request,
            $ctrl !== null ? static fn(ServerRequestInterface $req): ResponseInterface => $ctrl->index($req) : null
        );
    }

    private function dispatchAboutLicensesRoute(ServerRequestInterface $request): ResponseInterface
    {
        $ctrl = $this->aboutLicensesWebController ?? ($this->twig !== null
            ? new AboutLicensesWebController($this->twig, $this->psr17Factory, permissionGuard: $this->permissionGuard)
            : null);
        return $this->dispatchGuardedAboutRoute(
            $request,
            $ctrl !== null ? static fn(ServerRequestInterface $req): ResponseInterface => $ctrl->index($req) : null
        );
    }

    private function dispatchAboutSecurityRoute(ServerRequestInterface $request): ResponseInterface
    {
        $ctrl = $this->aboutRequirementsWebController;
        return $this->dispatchGuardedAboutRoute(
            $request,
            $ctrl !== null
                ? static fn(ServerRequestInterface $req): ResponseInterface => $ctrl->securityAudit($req)
                : null
        );
    }

    private function dispatchUserInstancesRoute(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canAccessServerInstances($request)) {
            return $this->psr17Factory->createResponse(403);
        }

        $controller = $this->userInstancesWebController ?? ($this->twig !== null
            ? new ServerInstancesWebController(
                new TierTopologyService($this->pdo), $this->twig, $this->psr17Factory,
                $this->permissionGuard, $this->contextFactory
            )
            : null);
        if ($controller === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->processAuthenticated(
            $request,
            static fn(ServerRequestInterface $req): ResponseInterface => $controller->index($req)
        );
    }

    private function dispatchJsErrorLogRoute(ServerRequestInterface $request, bool $isCsp = false): ?ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return null;
        }
        $scope = $isCsp ? 'api_csp_violation_log' : 'api_js_error_log';
        $limited = WebRouteRateLimiter::checkOrReject($request, $this->psr17Factory, $scope, 30, 60, true);

        return $limited ?? ($isCsp
            ? $this->jsErrorLogApiController->logCsp($request)
            : $this->jsErrorLogApiController->log($request));
    }

    private function dispatchDocumentVerifyRoute(ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->documentVerificationWebController === null) {
            return null;
        }
        $rateLimited = WebRouteRateLimiter::checkOrReject($request, $this->psr17Factory, 'web_document_verify', 30);

        return $rateLimited
            ?? $this->documentVerificationWebController->verify($this->resolveStringAttribute($request, 'code') ?? '');
    }

    private function dispatchCalendarRsvpRoute(ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->calendarRsvpWebController === null) {
            return null;
        }
        $rateLimited = WebRouteRateLimiter::checkOrReject($request, $this->psr17Factory, 'web_calendar_rsvp', 30);

        return $rateLimited ?? $this->calendarRsvpWebController->handle($request);
    }

    private function dispatchCalendarRsvpDownloadRoute(ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->calendarRsvpWebController === null) {
            return null;
        }
        $limited = WebRouteRateLimiter::checkOrReject($request, $this->psr17Factory, 'web_calendar_rsvp_download', 30);

        return $limited ?? $this->calendarRsvpWebController->downloadIcs($request);
    }

    private function dispatchTicketCsatRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->pdo === null || $this->twig === null) {
            return $this->psr17Factory->createResponse(404);
        }
        $isPost = $request->getMethod() === 'POST';
        $scope = $isPost ? 'web_ticket_csat' : 'web_ticket_csat_view';
        $rateLimited = WebRouteRateLimiter::checkOrReject($request, $this->psr17Factory, $scope, $isPost ? 15 : 30);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        $ctrl = new TicketCsatController(new TicketCsatSurveyService($this->pdo), $this->twig, $this->psr17Factory);

        return $ctrl->handle($request, $this->resolveStringAttribute($request, 'token') ?? '');
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $callback */
    private function processAuthenticated(ServerRequestInterface $request, Closure $callback): ResponseInterface
    {
        return $this->authMiddleware->process(
            $request,
            new class($callback) implements RequestHandlerInterface {
                /** @param Closure(ServerRequestInterface): ResponseInterface $fn */
                public function __construct(private Closure $fn) {}
                public function handle(ServerRequestInterface $req): ResponseInterface { return ($this->fn)($req); }
            }
        );
    }
}
