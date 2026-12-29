<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Application\DTO\ClearDebugLogRequestDto;
use App\Modules\Panel\Server\Debugging\Application\DTO\SetDebugLevelRequestDto;
use App\Modules\Panel\Server\Debugging\Domain\Model\LogQueryFilter;
use App\Modules\Panel\Server\Debugging\Domain\Model\TierDebugLevel;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierDebugConfigurationServiceInterface;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierLogDiagnosticServiceInterface;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierLogReaderServiceInterface;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * HTMX Controller rendering dynamic partial components for the Debugging module.
 *
 * Handles tier tab switching, live log filtering, Error ID lookup, and instant level updates.
 *
 * @package App\Modules\Panel\Server\Debugging\Presentation\Htmx
 */
readonly class DebuggingHtmxController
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
     * Swaps tier control panel and log terminal when switching tier tabs.
     */
    public function switchTier(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $context = $this->resolvePermissionContext($request);
        $guard = $this->permissionGuard;
        if ($context === null || $guard === null || !$guard->canView($context, self::MODULE_NAME)) {
            return $this->createErrorSnippet('403 Forbidden: Access denied.', 403);
        }

        $appTier = AppTier::tryFrom(strtolower(trim($tier))) ?? AppTier::panel();
        return $this->renderTierPanelResponse($appTier, $context, $guard);
    }

    /**
     * Updates debugging level via HTMX form submit.
     */
    public function changeLevel(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $context = $this->resolvePermissionContext($request);
        $guard = $this->permissionGuard;
        if ($context === null || $guard === null || !$guard->canAction($context, 'change_level', self::MODULE_NAME)) {
            return $this->createErrorSnippet('403 Forbidden: Insufficient permissions to change debug level.', 403);
        }

        $appTier = AppTier::tryFrom(strtolower(trim($tier))) ?? AppTier::panel();
        $val = (new RequestValidationService())->validateRequest($request, SetDebugLevelRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof SetDebugLevelRequestDto) {
            return $this->createErrorSnippet($val->getFirstError() ?? 'Invalid debug level payload.', 422);
        }

        $level = TierDebugLevel::tryFrom(strtolower(trim($val->dto->level))) ?? TierDebugLevel::OFF;
        $this->debugConfigService->setDebugLevel($appTier, $level, $val->dto->enabled, $val->dto->durationSeconds);

        return $this->renderTierPanelResponse(
            $appTier,
            $context,
            $guard,
            'Debug level updated successfully.'
        );
    }

    /**
     * Refreshes log entries terminal matching filters or Error ID.
     */
    public function searchLogs(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $context = $this->resolvePermissionContext($request);
        $guard = $this->permissionGuard;
        if ($context === null || $guard === null || !$guard->canView($context, self::MODULE_NAME)) {
            return $this->createErrorSnippet('403 Forbidden: Access denied.', 403);
        }

        $appTier = AppTier::tryFrom(strtolower(trim($tier))) ?? AppTier::panel();
        $params = $request->getQueryParams();
        $filter = LogQueryFilter::fromArray($params);

        try {
            $rawEntries = $this->logReaderService->getLogEntries($appTier, $filter);
            $entries = array_map(static fn($e): array => $e->toArray(), $rawEntries);
        } catch (Exception $e) {
            error_log('[DebuggingHtmxController::searchLogs] ' . $e->getMessage());
            return $this->createErrorSnippet('Error reading logs.', 400);
        }

        $html = $this->renderLogViewerHtml($appTier, $entries, $filter, $guard, $context);
        return $this->createHtmlResponse($html);
    }

    /**
     * Truncates log file and returns clean terminal.
     */
    public function clearLogs(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $context = $this->resolvePermissionContext($request);
        $guard = $this->permissionGuard;
        if ($context === null || $guard === null || !$guard->canAction($context, 'clear_logs', self::MODULE_NAME)) {
            return $this->createErrorSnippet('403 Forbidden: Insufficient permissions to clear logs.', 403);
        }

        $appTier = AppTier::tryFrom(strtolower(trim($tier))) ?? AppTier::panel();
        $val = (new RequestValidationService())->validateRequest($request, ClearDebugLogRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof ClearDebugLogRequestDto) {
            return $this->createErrorSnippet($val->getFirstError() ?? 'Invalid log file name.', 422);
        }

        try {
            $cleared = $this->logReaderService->clearLogFile($appTier, $val->dto->file);
            $response = $cleared
                ? $this->createHtmlResponse(
                    $this->renderLogViewerHtml(
                        $appTier,
                        [],
                        new LogQueryFilter(filename: $val->dto->file),
                        $guard,
                        $context,
                        'Log file has been cleared.'
                    )
                )
                : $this->createErrorSnippet('Could not clear log file or file is empty.', 400);
        } catch (\InvalidArgumentException $e) {
            $response = $this->createErrorSnippet($e->getMessage(), 400);
        }

        return $response;
    }

    private function renderTierPanelResponse(
        AppTier $appTier,
        PermissionContext $context,
        PermissionGuard $guard,
        ?string $flashMessage = null
    ): ResponseInterface {
        $config = $this->debugConfigService->getConfig($appTier);
        $diagnostic = $this->diagnosticService->getTierDiagnostic($appTier);
        $filter = new LogQueryFilter();

        $totalEntries = 0;
        try {
            $rawEntries = $this->logReaderService->getLogEntries($appTier, $filter);
            $entries = array_map(static fn($e): array => $e->toArray(), $rawEntries);
            $totalEntries = max(count($entries), $this->logReaderService->countLogEntries($appTier, $filter));
        } catch (Exception $e) {
            error_log($e->getMessage());
            $entries = [];
        }

        $levels = array_map(static fn(TierDebugLevel $l): array => [
            'value' => $l->value,
            'label' => $l->label(),
            'badge' => $l->badgeClass(),
        ], TierDebugLevel::cases());

        try {
            $html = $this->twig->render('debugging/partials/tier_panel.twig', [
                'active_tier' => $appTier->value,
                'active_tier_name' => $appTier->displayName(),
                'active_config' => $config->toArray(),
                'active_diagnostic' => $diagnostic->toArray(),
                'entries' => $entries,
                'total_entries' => $totalEntries,
                'filter' => [
                    'file' => $filter->filename,
                    'search' => '',
                    'level' => '',
                    'error_id' => '',
                    'session' => '',
                    'ip' => '',
                    'user' => '',
                    'limit' => $filter->limit,
                    'offset' => 0,
                ],
                'levels' => $levels,
                'allowed_files' => $this->logReaderService->getAllowedLogFilenames(),
                'can_change_level' => $guard->canAction($context, 'change_level', self::MODULE_NAME),
                'can_clear_logs' => $guard->canAction($context, 'clear_logs', self::MODULE_NAME),
                'can_download_logs' => $guard->canAction($context, 'download_logs', self::MODULE_NAME),
                'flash_message' => $flashMessage,
            ]);
        } catch (Exception $e) {
            error_log('[DebuggingHtmxController] tier panel render failed: ' . $e->getMessage());
            return $this->createErrorSnippet('Error rendering tier panel.', 500);
        }

        return $this->createHtmlResponse($html);
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     */
    private function renderLogViewerHtml(
        AppTier $appTier,
        array $entries,
        LogQueryFilter $filter,
        PermissionGuard $guard,
        PermissionContext $context,
        ?string $flashMessage = null
    ): string {
        try {
            $diagnostic = $this->diagnosticService->getTierDiagnostic($appTier);
            $totalEntries = max(count($entries), $this->logReaderService->countLogEntries($appTier, $filter));

            return $this->twig->render('debugging/partials/log_viewer.twig', [
                'active_tier' => $appTier->value,
                'active_diagnostic' => $diagnostic->toArray(),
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
                'allowed_files' => $this->logReaderService->getAllowedLogFilenames(),
                'can_clear_logs' => $guard->canAction($context, 'clear_logs', self::MODULE_NAME),
                'can_download_logs' => $guard->canAction($context, 'download_logs', self::MODULE_NAME),
                'flash_message' => $flashMessage,
            ]);
        } catch (Exception $e) {
            error_log('[DebuggingHtmxController::renderLogViewerHtml] ' . $e->getMessage());
            return '<div class="alert alert-danger m-2">Error rendering logs.</div>';
        }
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        if ($this->currentUser !== null && $this->currentUser->isGuest()) {
            return null;
        }
        $context = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if (
            $context instanceof PermissionContext
            && $context->isAuthenticated()
            && $context->actorTierId === AppTier::panel()->tierId()
        ) {
            return $context;
        }

        return null;
    }

    private function createHtmlResponse(string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }

    private function createErrorSnippet(string $message, int $status = 400): ResponseInterface
    {
        $safeMsg = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<div class="alert alert-danger py-2 px-3 m-2 font-monospace small">' . $safeMsg . '</div>';

        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }
}
