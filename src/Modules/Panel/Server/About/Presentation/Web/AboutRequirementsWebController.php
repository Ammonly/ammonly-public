<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\About\Application\Service\RemoteTierDiagnosticsClientInterface;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsServiceInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * About Requirements and Security Audit Web Controller.
 *
 * Full-page HTML controller serving dedicated system environment diagnostics and security audit
 * with seamless multi-tier remote inspection, client caching, and live benchmark execution.
 *
 * @package App\Modules\Panel\Server\About\Presentation\Web
 */
readonly class AboutRequirementsWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';

    /**
     * AboutRequirementsWebController constructor.
     *
     * @param SystemDiagnosticsServiceInterface         $diagnosticsService System diagnostics inspector.
     * @param TwigEnvironment                           $twig               Twig template environment.
     * @param Psr17Factory                              $psr17Factory       PSR-17 response factory.
     * @param RemoteTierDiagnosticsClientInterface|null $remoteDiagnostics  Remote multi-tier diagnostics client.
     * @param PermissionGuard|null                      $permissionGuard    Centralized CBAC guard.
     */
    public function __construct(
        private SystemDiagnosticsServiceInterface     $diagnosticsService,
        private TwigEnvironment                       $twig,
        private Psr17Factory                          $psr17Factory,
        private ?RemoteTierDiagnosticsClientInterface $remoteDiagnostics = null,
        private ?PermissionGuard                      $permissionGuard = null,
    ) {
    }

    /**
     * Renders the dedicated system requirements and diagnostics overview page.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @return ResponseInterface PSR-7 HTML response.
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorize($request);
        if ($denied !== null) {
            return $denied;
        }

        $queryParams  = $request->getQueryParams();
        $tab          = isset($queryParams['tab']) && is_string($queryParams['tab'])
            ? trim($queryParams['tab'])
            : 'overview';
        $isPost       = strtoupper($request->getMethod()) === 'POST';
        $forceRefresh = $isPost && (!empty($queryParams['force_refresh']) || !empty($queryParams['refresh']));

        $rawTier = $queryParams['tier'] ?? $queryParams['level']
            ?? \App\Core\Engine\Application\Service\SystemLevelResolver::resolveEffectiveLevel(null);
        $activeTier = AppTier::tryFromProfile((string) $rawTier) ?? AppTier::controlPlane();

        if ($this->remoteDiagnostics !== null) {
            $report = $this->remoteDiagnostics->fetchDiagnostics($activeTier, null, $forceRefresh);
        } else {
            $report = $this->diagnosticsService->runDiagnostics(null, $forceRefresh);
            $report['meta'] = [
                'tier'          => $activeTier->value,
                'tier_name'     => $activeTier->displayName(),
                'is_remote'     => false,
                'cached'        => false,
                'cached_at'     => date('Y-m-d H:i:s'),
                'target_url'    => 'Local Instance (Direct Kernel)',
                'server_status' => 'local',
            ];
        }

        $meta = $report['meta'] ?? [];

        return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
            $this->twig,
            $this->psr17Factory
        ))->renderStandaloneWorkspace($request, 'about_requirements', 'about/requirements.twig', [
            'summary'          => $report['summary'],
            'categories'       => $report['categories'],
            'meta'             => $meta,
            'active_tab'       => $tab,
            'active_tier'      => $activeTier->value,
            'active_tier_name' => $activeTier->displayName(),
            'active_tier_icon' => $activeTier->iconClass(),
            'current_level'    => $activeTier->value,
            'is_remote'        => !empty($meta['is_remote']),
            'server_status'    => $meta['server_status'] ?? 'online',
            'target_url'       => $meta['target_url'] ?? '',
            'last_refresh'     => $meta['cached_at'] ?? date('Y-m-d H:i:s'),
            'is_cached'        => !empty($meta['cached']),
            'page_title'       => 'Requirements & Security Audit',
        ], null, 'tree', self::HTML_CONTENT_TYPE);
    }

    /**
     * Renders the dedicated security audit section.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @return ResponseInterface PSR-7 HTML response.
     */
    public function securityAudit(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = array_merge($request->getQueryParams(), ['tab' => 'security']);
        return $this->index($request->withQueryParams($queryParams));
    }

    private function authorize(ServerRequestInterface $request): ?ResponseInterface
    {
        $ctx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated()) {
            return $this->errorHtmlResponse('Authentication required.', 401);
        }

        if (
            $this->permissionGuard === null
            || $ctx->actorTierId !== AppTier::controlPlane()->tierId()
            || (!$this->permissionGuard->canView($ctx, 'about_requirements')
                && !$this->permissionGuard->canView($ctx, 'about_licenses'))
        ) {
            return $this->errorHtmlResponse('Access denied: insufficient permissions.', 403);
        }

        return null;
    }

    private function errorHtmlResponse(string $message, int $status): ResponseInterface
    {
        $tpl = $status === 403 && $this->twig->getLoader()->exists('layouts/error.twig') ? 'layouts/error.twig' : null;
        $body = $tpl !== null
            ? $this->twig->render($tpl, [
                'statusCode' => 403, 'errorTitle' => 'Access Denied',
                'errorMessage' => $message, 'pageTitle' => 'Access Denied',
            ])
            : '<div class="alert alert-danger" role="alert">'
                . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($body);

        return $response;
    }
}
