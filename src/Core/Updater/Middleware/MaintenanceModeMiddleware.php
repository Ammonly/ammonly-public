<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Service\MaintenanceModeLockService;
use App\Core\Updater\Service\OfflineHtmlRenderer;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware returning HTTP 503 with `Retry-After` while an atomic platform update holds the maintenance lock.
 *
 * @package App\Core\Updater\Middleware
 */
final readonly class MaintenanceModeMiddleware implements MiddlewareInterface
{
    public const string SELF_TEST_ATTRIBUTE = 'updater_self_test_probe';

    public function __construct(
        private MaintenanceModeLockService $lockService,
        private ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (
            $request->getAttribute(self::SELF_TEST_ATTRIBUTE) === true
            || !$this->lockService->isActive()
            || $this->isIsolatedUpdateFinalizeRequest($request)
        ) {
            return $handler->handle($request);
        }

        $lockData = $this->lockService->readLockData();
        $retryAfter = (string) max(5, (int) ($lockData['retry_after'] ?? 15));
        $targetVersion = (string) ($lockData['target_version'] ?? 'unknown');

        $isJson = str_starts_with($request->getUri()->getPath(), '/api/')
            || str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json')
            || $request->hasHeader('HX-Request');

        if ($isJson) {
            $msg = 'System maintenance update is currently in progress. Please retry shortly.';

            return (new ApiJsonResponder($this->responseFactory))->payload([
                'success'     => false,
                'status'      => false,
                'http_status' => 503,
                'error_code'  => 'SYSTEM_UPDATING',
                'message'     => $msg,
                'error'       => [
                    'code'           => 'SYSTEM_UPDATING',
                    'message'        => $msg,
                    'target_version' => $targetVersion,
                    'retry_after'    => (int) $retryAfter,
                ],
            ], 503)
                ->withHeader('Content-Type', 'application/json; charset=UTF-8')
                ->withHeader('Retry-After', $retryAfter)
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        $response = $this->responseFactory->createResponse(503)
            ->withHeader('Retry-After', $retryAfter)
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        $html = OfflineHtmlRenderer::renderSystemUpdating($targetVersion, (int) $retryAfter);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    private function isIsolatedUpdateFinalizeRequest(ServerRequestInterface $request): bool
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return false;
        }
        $path = rtrim($request->getUri()->getPath(), '/');

        return $path === '/api/v1/system/updates/finalize'
            || $path === '/panel/api/v1/system/updates/finalize';
    }
}
