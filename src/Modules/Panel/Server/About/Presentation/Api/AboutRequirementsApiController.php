<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\About\Application\Service\RemoteTierDiagnosticsClientInterface;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsServiceInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * About System Requirements REST API Controller.
 *
 * Exposes /api/v1/about/requirements JSON endpoint for live system environment diagnostics
 * and cross-tier inspection telemetry restricted to authorized Panel actors.
 *
 * @package App\Modules\Panel\Server\About\Presentation\Api
 */
final readonly class AboutRequirementsApiController
{
    use ApiResponseTrait;

    private const string CATEGORY_PATTERN = '/^[a-z0-9_]{1,32}$/';

    /**
     * AboutRequirementsApiController constructor.
     *
     * @param ResponseFactoryInterface                  $responseFactory    PSR-7 Response factory.
     * @param SystemDiagnosticsServiceInterface         $diagnosticsService System diagnostics inspection service.
     * @param RemoteTierDiagnosticsClientInterface|null $remoteDiagnostics  Remote multi-tier diagnostics client.
     * @param PermissionGuard|null                      $permissionGuard    Centralized capability guard.
     * @param PermissionContextFactory|null             $contextFactory     Permission context factory.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private SystemDiagnosticsServiceInterface $diagnosticsService,
        private ?RemoteTierDiagnosticsClientInterface $remoteDiagnostics = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Handles API request to fetch system requirements and live diagnostic benchmark results.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @param PermissionContext|null $context Optional resolved permission context.
     * @return ResponseInterface PSR-7 JSON response.
     */
    public function index(ServerRequestInterface $request, ?PermissionContext $context = null): ResponseInterface
    {
        if (!$this->isAuthorized($request, $context)) {
            return $this->jsonError(
                $this->responseFactory,
                'Access denied: insufficient permissions to view system requirements.',
                403
            );
        }

        $queryParams = $request->getQueryParams();
        $category = isset($queryParams['category']) && is_string($queryParams['category'])
            ? trim($queryParams['category'])
            : null;
        if ($category === '') {
            $category = null;
        }
        if ($category !== null && preg_match(self::CATEGORY_PATTERN, $category) !== 1) {
            return $this->jsonError($this->responseFactory, 'Invalid diagnostic category identifier.', 422);
        }

        $isPost = strtoupper($request->getMethod()) === 'POST';
        $forceRefresh = $isPost && (!empty($queryParams['force_refresh']) || !empty($queryParams['refresh']));
        $rawTier = $queryParams['tier'] ?? $queryParams['level'] ?? SystemLevelResolver::resolveSessionLevel();

        if ($rawTier !== null && $this->remoteDiagnostics !== null) {
            $tier = AppTier::tryFromProfile((string) $rawTier) ?? AppTier::panel();
            $report = $this->remoteDiagnostics->fetchDiagnostics($tier, $category, $forceRefresh);
        } else {
            $report = $this->diagnosticsService->runDiagnostics($category, $forceRefresh);
        }

        return $this->jsonSuccess($this->responseFactory, $report, 200);
    }

    private function isAuthorized(ServerRequestInterface $request, ?PermissionContext $context): bool
    {
        $issuerTier = $request->getAttribute('issuer_tier');
        $isVerifiedPanelTransport = $request->getAttribute('tier_signature_verified') === true
            || $request->getAttribute('internal_subrequest') === true;
        if (
            $isVerifiedPanelTransport
            && ($issuerTier === AppTier::panel() || $issuerTier === AppTier::panel()->value)
        ) {
            return true;
        }

        $reqTier = $request->getAttribute('request_tier') ?? $request->getAttribute('tier');
        $ctx = $this->resolvePermissionContext($request, $context);

        return !($reqTier instanceof AppTier && $reqTier !== AppTier::panel())
            && $ctx->isAuthenticated()
            && $this->permissionGuard !== null
            && $ctx->actorTierId === AppTier::panel()->tierId()
            && $this->permissionGuard->canView($ctx, 'about_requirements');
    }

    private function resolvePermissionContext(
        ServerRequestInterface $request,
        ?PermissionContext $context
    ): PermissionContext {
        if ($context !== null) {
            return $context;
        }

        $attrContext = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($attrContext instanceof PermissionContext) {
            return $attrContext;
        }

        return ($this->contextFactory ?? new PermissionContextFactory())->createFromRequest($request);
    }
}
