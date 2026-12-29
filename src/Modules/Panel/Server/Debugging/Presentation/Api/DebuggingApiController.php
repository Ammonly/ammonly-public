<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Presentation\Api;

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
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\User\CurrentUser;

/**
 * REST API Controller managing per-tier debugging levels, log search, and diagnostic endpoints.
 *
 * Exposes /api/v1/debugging/* endpoints protected by Capability-Based Authorization.
 *
 * @package App\Modules\Panel\Server\Debugging\Presentation\Api
 */
readonly class DebuggingApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'system_debugging';
    private const string ERR_FORBIDDEN_CAPABILITIES = 'Forbidden: Insufficient capabilities.';
    private const string ERR_UNKNOWN_TIER_PREFIX = 'Unknown tier: ';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private TierDebugConfigurationServiceInterface $debugConfigService,
        private TierLogReaderServiceInterface $logReaderService,
        private TierLogDiagnosticServiceInterface $diagnosticService,
        private ?CurrentUser $currentUser = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?Psr17Factory $psr17Factory = null
    ) {
    }

    /**
     * Lists status, debug configs, and diagnostics for all tiers.
     */
    public function listTiers(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAuthorized($request, 'view')) {
            return $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN_CAPABILITIES, 403);
        }

        $configs = $this->debugConfigService->getAllConfigs();
        $diagnostics = $this->diagnosticService->getAllTierDiagnostics();

        $data = [];
        foreach (AppTier::cases() as $tier) {
            $data[$tier->value] = [
                'config' => ($configs[$tier->value] ?? null)?->toArray(),
                'diagnostic' => ($diagnostics[$tier->value] ?? null)?->toArray(),
            ];
        }

        return $this->jsonSuccess($this->responseFactory, [
            'tiers' => $data,
            'allowed_files' => $this->logReaderService->getAllowedLogFilenames(),
        ]);
    }

    /**
     * Returns configuration and diagnostics for target tier.
     */
    public function getTier(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveTier($request, $tier, 'view', self::ERR_FORBIDDEN_CAPABILITIES);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        return $this->jsonSuccess($this->responseFactory, [
            'config' => $this->debugConfigService->getConfig($resolved)->toArray(),
            'diagnostic' => $this->diagnosticService->getTierDiagnostic($resolved)->toArray(),
            'allowed_files' => $this->logReaderService->getAllowedLogFilenames(),
        ]);
    }

    /**
     * Updates debugging level and auto-expiration timer for target tier.
     */
    public function setLevel(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveTier(
            $request,
            $tier,
            'change_level',
            'Forbidden: Missing change_level capability.'
        );
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        $val = (new RequestValidationService())->validateRequest($request, SetDebugLevelRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof SetDebugLevelRequestDto) {
            return $this->jsonError(
                $this->responseFactory,
                $val->getFirstError() ?? 'Invalid debug level payload.',
                422
            );
        }

        $level = TierDebugLevel::tryFrom(strtolower(trim($val->dto->level))) ?? TierDebugLevel::OFF;
        $updated = $this->debugConfigService->setDebugLevel(
            $resolved,
            $level,
            $val->dto->enabled,
            $val->dto->durationSeconds
        );

        return $this->jsonSuccess($this->responseFactory, [
            'message' => 'Tier debugging level updated successfully.',
            'config' => $updated->toArray(),
        ]);
    }

    /**
     * Queries and paginates log entries from target tier.
     */
    public function getLogs(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveTier($request, $tier, 'view', self::ERR_FORBIDDEN_CAPABILITIES);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        try {
            $filter = LogQueryFilter::fromArray($request->getQueryParams());
            $entries = $this->logReaderService->getLogEntries($resolved, $filter);
            $dtoList = array_map(static fn($e): array => $e->toArray(), $entries);
            $total = max(count($dtoList), $this->logReaderService->countLogEntries($resolved, $filter));

            return $this->jsonSuccess($this->responseFactory, [
                'tier' => $resolved->value,
                'file' => $filter->filename,
                'count' => count($dtoList),
                'total' => $total,
                'limit' => $filter->limit,
                'offset' => $filter->offset,
                'entries' => $dtoList,
            ]);
        } catch (Exception $e) {
            error_log('[DebuggingApiController::getLogs] ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Failed to read log entries.', 400);
        }
    }

    /**
     * Truncates log file for target tier.
     */
    public function clearLogs(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveTier(
            $request,
            $tier,
            'clear_logs',
            'Forbidden: Missing clear_logs capability.'
        );
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        $val = (new RequestValidationService())->validateRequest($request, ClearDebugLogRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof ClearDebugLogRequestDto) {
            return $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid log file name.', 422);
        }

        try {
            $cleared = $this->logReaderService->clearLogFile($resolved, $val->dto->file);
            $message = sprintf('Log file "%s" cleared successfully for tier %s.', $val->dto->file, $resolved->value);
            $response = $cleared
                ? $this->jsonSuccess($this->responseFactory, ['message' => $message])
                : $this->jsonError($this->responseFactory, 'Could not truncate file or file is empty.', 400);
        } catch (Exception $e) {
            error_log('[DebuggingApiController::clearLogs] ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Failed to clear log file.', 400);
        }

        return $response;
    }

    /**
     * Downloads log file as attachment stream.
     */
    public function downloadLog(ServerRequestInterface $request, string $tier): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveTier(
            $request,
            $tier,
            'download_logs',
            'Forbidden: Missing download_logs capability.'
        );
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        $filename = (string) ($request->getQueryParams()['file'] ?? 'php_errors.log');

        try {
            return $this->streamLogAttachment($resolved, $filename);
        } catch (Exception $e) {
            error_log('[DebuggingApiController::downloadLog] ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Failed to download log file.', 400);
        }
    }

    private function authorizeAndResolveTier(
        ServerRequestInterface $request,
        string $tier,
        string $action,
        string $forbiddenMessage
    ): AppTier|ResponseInterface {
        if (!$this->isAuthorized($request, $action)) {
            return $this->jsonError($this->responseFactory, $forbiddenMessage, 403);
        }

        $appTier = AppTier::tryFrom(strtolower(trim($tier)));
        if ($appTier === null) {
            return $this->jsonError($this->responseFactory, self::ERR_UNKNOWN_TIER_PREFIX . $tier, 404);
        }

        return $appTier;
    }

    private function streamLogAttachment(AppTier $appTier, string $filename): ResponseInterface
    {
        $filePath = $this->logReaderService->getLogFilePath($appTier, $filename);
        if (!is_file($filePath)) {
            return $this->jsonError($this->responseFactory, 'File not found.', 404);
        }

        $factory = $this->psr17Factory ?? new Psr17Factory();
        $stream = $factory->createStreamFromFile($filePath, 'r');
        $downloadName = sprintf('%s_%s', $appTier->value, $filename);

        return $factory->createResponse(200)
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->withHeader('Content-Disposition', ContentDispositionHeader::attachment($downloadName))
            ->withHeader('Content-Length', (string) (filesize($filePath) ?: 0))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withBody($stream);
    }

    /**
     * Resolves capability authorization for requested action (Fail-Close).
     */
    private function isAuthorized(ServerRequestInterface $request, string $action): bool
    {
        if ($this->permissionGuard === null || ($this->currentUser !== null && $this->currentUser->isGuest())) {
            return false;
        }

        $context = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if (
            !$context instanceof PermissionContext
            || !$context->isAuthenticated()
            || $context->actorTierId !== AppTier::panel()->tierId()
        ) {
            return false;
        }

        $guard = $this->permissionGuard;

        return match ($action) {
            'view' => $guard->canView($context, self::MODULE_NAME),
            'change_level', 'clear_logs', 'download_logs' => $guard->canAction($context, $action, self::MODULE_NAME),
            default => false,
        };
    }
}
