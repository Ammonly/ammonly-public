<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Domain\Model\LogQueryFilter;
use App\Modules\Panel\Server\Debugging\Domain\Model\TierDebugLevel;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierDebugConfigurationServiceInterface;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierLogDiagnosticServiceInterface;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierLogReaderServiceInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Web controller rendering the interactive Debugging & Log Inspection dashboard.
 *
 * @package App\Modules\Panel\Server\Debugging\Presentation\Web
 */
readonly class DebuggingWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'system_debugging';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private TierDebugConfigurationServiceInterface $debugConfigService,
        private TierLogReaderServiceInterface $logReaderService,
        private TierLogDiagnosticServiceInterface $diagnosticService,
        private ?CurrentUser $currentUser = null,
        private ?PermissionGuard $permissionGuard = null
    ) {
    }

    /**
     * Renders main interactive debugging dashboard.
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolvePermissionContext($request);
        $guard = $this->permissionGuard;

        if ($context === null || $guard === null || !$guard->canView($context, self::MODULE_NAME)) {
            return $this->createForbiddenResponse();
        }

        $params = $request->getQueryParams();
        $tierParam = (string) (
            $params['tier'] ?? $params['level']
            ?? \App\Core\Engine\Application\Service\SystemLevelResolver::resolveEffectiveLevel(null)
        );
        $activeTier = AppTier::tryFromProfile(strtolower(trim($tierParam))) ?? AppTier::controlPlane();

        $filter = LogQueryFilter::fromArray($params);
        $activeConfig = $this->debugConfigService->getConfig($activeTier);
        $activeDiagnostic = $this->diagnosticService->getTierDiagnostic($activeTier);

        $entries = [];
        $totalEntries = 0;
        try {
            $rawEntries = $this->logReaderService->getLogEntries($activeTier, $filter);
            $entries = array_map(static fn($e): array => $e->toArray(), $rawEntries);
            $totalEntries = max(count($entries), $this->logReaderService->countLogEntries($activeTier, $filter));
        } catch (Exception $e) {
            error_log($e->getMessage());
            $entries = [];
        }

        $levels = array_map(static fn(TierDebugLevel $l): array => [
            'value' => $l->value,
            'label' => $l->label(),
            'badge' => $l->badgeClass(),
        ], TierDebugLevel::cases());

        $canChangeLevel = $guard->canAction($context, 'change_level', self::MODULE_NAME);
        $canClearLogs = $guard->canAction($context, 'clear_logs', self::MODULE_NAME);
        $canDownloadLogs = $guard->canAction($context, 'download_logs', self::MODULE_NAME);

        try {
            return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
                $this->twig,
                $this->responseFactory
            ))->renderStandaloneWorkspace($request, self::MODULE_NAME, 'debugging/index.twig', [
                'page_title' => 'Debugging & Logs',
                'active_tier' => $activeTier->value,
                'active_tier_name' => $activeTier->displayName(),
                'current_level' => $activeTier->value,
                'active_config' => $activeConfig->toArray(),
                'active_diagnostic' => $activeDiagnostic->toArray(),
                'entries' => $entries,
                'total_entries' => $totalEntries,
                'filter' => [
                    'file' => $filter->filename,
                    'search' => $filter->search ?? '',
                    'level' => $filter->level ?? '',
                    'error_id' => $filter->errorId ?? '',
                    'session' => $filter->session ?? '',
                    'ip' => $filter->ip ?? '',
                    'user' => $filter->user ?? '',
                    'limit' => $filter->limit,
                    'offset' => $filter->offset,
                ],
                'levels' => $levels,
                'allowed_files' => $this->logReaderService->getAllowedLogFilenames(),
                'can_change_level' => $canChangeLevel,
                'can_clear_logs' => $canClearLogs,
                'can_download_logs' => $canDownloadLogs,
            ], $context);
        } catch (Exception $e) {
            error_log('[DebuggingWebController::index] ' . $e->getMessage());
            $html = '<div class="alert alert-danger m-4">Error rendering debugging module.</div>';
        }

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $context = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($context instanceof PermissionContext) {
            return $context;
        }

        if ($this->currentUser !== null && !$this->currentUser->isGuest()) {
            return PermissionContext::fromSession([
                'id' => (int) $this->currentUser->getId(),
            ], '127.0.0.1');
        }

        return null;
    }

    private function createForbiddenResponse(): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(403);
        $response->getBody()->write(
            '<div class="alert alert-danger m-4">403 Forbidden: Access denied to the Debugging module.</div>'
        );

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }
}
