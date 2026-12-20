<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\SecurityAuditLogger;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Yii\RateLimiter\Counter;
use Yiisoft\Yii\RateLimiter\Storage\SimpleCacheStorage;
use Yiisoft\Yii\RateLimiter\Storage\StorageInterface;
use Yiisoft\Yii\RateLimiter\Time\TimerInterface;

/**
 * Rate Limiter Middleware.
 *
 * Protects application endpoints from brute-force and denial-of-service attacks
 * using Yiisoft RateLimiter Counter and SimpleCacheStorage.
 *
 * @package App\Core\Security\Middleware
 */
final readonly class RateLimiterMiddleware implements MiddlewareInterface
{
    use ApiResponseTrait;

    private Counter $counter;
    private StorageInterface $storage;
    private int $periodInSeconds;
    private ?TimerInterface $timer;

    /**
     * RateLimiterMiddleware constructor.
     *
     * @param ResponseFactoryInterface  $responseFactory PSR-17 response factory.
     * @param StorageInterface          $storage         Rate limiter cache storage.
     * @param int                       $limit           Maximum number of requests in the period.
     * @param int                       $periodInSeconds Time window period in seconds.
     * @param SecurityAuditLogger|null  $securityLogger  Optional security audit logger.
     * @param string                    $keyPrefix       Cache key prefix for bucket isolation.
     * @param TimerInterface|null       $timer           Optional clock (defaults to microtime; injectable for tests).
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        StorageInterface $storage,
        private int $limit = 120,
        int $periodInSeconds = 60,
        private ?SecurityAuditLogger $securityLogger = null,
        private string $keyPrefix = 'rl_',
        ?TimerInterface $timer = null,
    ) {
        $this->storage = $storage;
        $this->periodInSeconds = max(1, $periodInSeconds);
        $this->timer = $timer;
        $this->counter = new Counter($storage, $this->limit, $this->periodInSeconds, timer: $timer);
    }

    /**
     * Creates a standard RateLimiterMiddleware with SimpleCacheStorage.
     *
     * @param ResponseFactoryInterface $responseFactory PSR-17 response factory.
     * @param mixed                    $cache           PSR-16 SimpleCache instance.
     * @param int                      $limit           Max requests allowed.
     * @param int                      $periodSeconds   Window in seconds.
     * @param SecurityAuditLogger|null $securityLogger  Optional security audit logger.
     * @param string                   $keyPrefix       Cache key prefix for bucket isolation.
     * @param TimerInterface|null      $timer           Optional clock (defaults to microtime).
     * @return self New instance.
     */
    public static function createWithCache(
        ResponseFactoryInterface $responseFactory,
        mixed $cache,
        int $limit = 120,
        int $periodSeconds = 60,
        ?SecurityAuditLogger $securityLogger = null,
        string $keyPrefix = 'rl_',
        ?TimerInterface $timer = null
    ): self {
        $storage = new SimpleCacheStorage($cache);

        return new self($responseFactory, $storage, $limit, $periodSeconds, $securityLogger, $keyPrefix, $timer);
    }

    /**
     * Processes an incoming server request and enforces rate limit.
     *
     * @param ServerRequestInterface  $request Server request.
     * @param RequestHandlerInterface $handler Request handler.
     * @return ResponseInterface PSR-7 response.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $clientIp = $this->resolveClientIp($request);
        $rawKey = $this->keyPrefix !== '' ? $this->keyPrefix . $clientIp : $clientIp;
        $counterKey = str_replace(['{', '}', '(', ')', '/', '\\', '@', ':'], '_', $rawKey);
        $state = $this->counter->hit($counterKey);

        if ($state->isLimitReached()) {
            $this->logExceedanceOncePerWindow($counterKey, $clientIp, $request);

            return $this->createRateLimitExceededResponse($state->getResetTime());
        }

        $response = $handler->handle($request);
        $resetTime = $state->getResetTime();
        $remaining = $state->getRemaining();
        $now = $this->currentTimestampSeconds();

        return $response
            ->withHeader('X-RateLimit-Limit', (string) $this->limit)
            ->withHeader('X-RateLimit-Remaining', (string) $remaining)
            ->withHeader('X-RateLimit-Reset', (string) $resetTime)
            ->withHeader('RateLimit-Limit', (string) $this->limit)
            ->withHeader('RateLimit-Remaining', (string) $remaining)
            ->withHeader('RateLimit-Reset', (string) max(0, $resetTime - $now));
    }

    /**
     * Resolves the client IP address from server request securely via ClientIpResolver (CIDR + hop-walk).
     */
    private function resolveClientIp(ServerRequestInterface $request): string
    {
        return ClientIpResolver::fromEnvironment()->resolve($request);
    }

    /**
     * Emits at most one audit record per rate-limit window per tier, bucket, and client IP.
     */
    private function logExceedanceOncePerWindow(
        string $counterKey,
        string $clientIp,
        ServerRequestInterface $request
    ): void {
        if ($this->securityLogger === null) {
            return;
        }
        $now = $this->currentTimestampSeconds();
        $tierPrefix = (new TierPrefixResolver())->resolvePrefix();
        $dedupKey = 'rl_logged_' . $tierPrefix . $counterKey;
        $existing = $this->storage->get($dedupKey);
        if ($existing !== null && $existing > (float) $now) {
            return;
        }
        $nextExpiry = (float) ($now + $this->periodInSeconds);
        $saved = $existing === null
            ? $this->storage->saveIfNotExists($dedupKey, $nextExpiry, $this->periodInSeconds)
            : $this->storage->saveCompareAndSwap($dedupKey, $existing, $nextExpiry, $this->periodInSeconds);
        if ($saved) {
            $reqId = $request->getHeaderLine('X-Request-ID');
            $this->securityLogger->logRateLimitExceeded(
                $clientIp,
                (string) $request->getUri(),
                $reqId !== '' ? $reqId : null
            );
        }
    }

    private function currentTimestampSeconds(): int
    {
        return $this->timer !== null
            ? (int) floor($this->timer->nowInMilliseconds() / 1000.0)
            : time();
    }

    /**
     * Generates a 429 Too Many Requests response with standard JSON payload.
     */
    private function createRateLimitExceededResponse(int $resetTime): ResponseInterface
    {
        $response = $this->jsonError(
            $this->responseFactory,
            'Rate limit exceeded. Please try again later.',
            429
        );

        return $response
            ->withHeader('Retry-After', (string) max(1, $resetTime - $this->currentTimestampSeconds()))
            ->withHeader('X-RateLimit-Remaining', '0')
            ->withHeader('X-RateLimit-Reset', (string) $resetTime);
    }
}
