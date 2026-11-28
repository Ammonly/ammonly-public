<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Cron\Application\Contract\CronExecutionGatewayInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API-First `CronExecutionGatewayInterface` routing background CRON task lifecycle calls
 * through `TierApiClientInterface` under the tier's `local_cron_worker` account.
 *
 * @package App\Core\Cron\Application\Service
 */
final readonly class LocalCronTierApiGateway implements CronExecutionGatewayInterface
{
    private ResponseFactoryInterface $responseFactory;

    public function __construct(
        private TierApiClientInterface $apiClient,
        private AppTier $tier,
        private ApiPlane $plane = ApiPlane::User,
        ?ResponseFactoryInterface $responseFactory = null,
    ) {
        $this->responseFactory = $responseFactory ?? new Psr17Factory();
    }

    public function tasks(?ServerRequestInterface $request = null): ResponseInterface
    {
        unset($request);

        return $this->toPsrResponse($this->apiClient->get($this->tier, '/cron/tasks', [], $this->plane));
    }

    public function lock(int $jobId, ?ServerRequestInterface $request = null): ResponseInterface
    {
        unset($request);

        return $this->toPsrResponse(
            $this->apiClient->post($this->tier, '/cron/lock/' . $jobId, [], $this->plane)
        );
    }

    public function unlock(ServerRequestInterface $request, int $jobId): ResponseInterface
    {
        $payload = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];

        return $this->toPsrResponse(
            $this->apiClient->post($this->tier, '/cron/unlock/' . $jobId, $payload, $this->plane)
        );
    }

    public function unlockTimeout(ServerRequestInterface $request, int $jobId): ResponseInterface
    {
        $payload = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];

        return $this->toPsrResponse(
            $this->apiClient->post($this->tier, '/cron/unlock-timeout/' . $jobId, $payload, $this->plane)
        );
    }

    public function log(ServerRequestInterface $request): ResponseInterface
    {
        $payload = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];

        return $this->toPsrResponse(
            $this->apiClient->post($this->tier, '/cron/log', $payload, $this->plane)
        );
    }

    public function cleanupSessions(ServerRequestInterface $request): ResponseInterface
    {
        $payload = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];

        return $this->toPsrResponse(
            $this->apiClient->post($this->tier, '/cron/cleanup-sessions', $payload, $this->plane)
        );
    }

    public function cleanupLogs(ServerRequestInterface $request): ResponseInterface
    {
        $payload = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];

        return $this->toPsrResponse(
            $this->apiClient->post($this->tier, '/cron/cleanup-logs', $payload, $this->plane)
        );
    }

    private function toPsrResponse(TierApiResponse $apiResponse): ResponseInterface
    {
        $res = $this->responseFactory->createResponse($apiResponse->statusCode)
            ->withHeader('Content-Type', 'application/json');
        $body = $apiResponse->rawBody !== ''
            ? $apiResponse->rawBody
            : (string) json_encode([
                'status' => $apiResponse->isSuccessful(),
                'data'   => $apiResponse->data,
                'error'  => $apiResponse->error,
            ], JSON_UNESCAPED_SLASHES);
        $res->getBody()->write($body);

        return $res;
    }
}
