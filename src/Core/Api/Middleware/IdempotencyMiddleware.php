<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Idempotency Key Middleware (IETF Draft / OWASP ASVS V13).
 *
 * Prevents duplicate state-modifying operations (POST) caused by network retries or concurrent races.
 * Acquires an atomic in-flight lock (`409 Conflict` on concurrent duplicate), scopes cached responses
 * by tier/actor/method/path/payload hash, and always rewinds response body streams after capture.
 *
 * @package App\Core\Api\Middleware
 */
final readonly class IdempotencyMiddleware implements MiddlewareInterface
{
    use ApiResponseTrait;

    /** @var string Idempotency header key name. */
    public const string HEADER_NAME = 'Idempotency-Key';

    private const int INFLIGHT_LOCK_TTL_SECONDS = 60;

    /** @var list<string> Sensitive headers excluded from idempotency cache replay. */
    private const array STRIPPED_HEADERS = [
        'content-type',
        'set-cookie',
        'x-csrf-token',
        'www-authenticate',
        'authorization',
    ];

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?CacheInterface $cache = null,
        private int $ttlSeconds = 86400
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $idempotencyKey = trim($request->getHeaderLine(self::HEADER_NAME));
        if (strtoupper($request->getMethod()) !== 'POST' || $this->cache === null || $idempotencyKey === '') {
            return $handler->handle($request);
        }

        if (preg_match('/^[a-zA-Z0-9_\-]{8,64}$/', $idempotencyKey) !== 1) {
            return $this->jsonError(
                $this->responseFactory,
                'Invalid Idempotency-Key format. Must be 8-64 alphanumeric characters.',
                400
            );
        }

        return $this->handleIdempotentRequest($request, $handler, $idempotencyKey);
    }

    private function handleIdempotentRequest(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        string $idempotencyKey
    ): ResponseInterface {
        $cacheKey = $this->buildScopedCacheKey($request, $idempotencyKey);
        $lockKey = $cacheKey . '_inflight';
        $payloadHash = $this->computePayloadHash($request);

        $precheck = $this->checkCacheAndAcquireLock($cacheKey, $lockKey, $payloadHash);
        if ($precheck instanceof ResponseInterface) {
            return $precheck;
        }

        try {
            $response = $handler->handle($request);
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $this->storeResponse($cacheKey, $payloadHash, $response);
            }

            return $response;
        } finally {
            $this->releaseInFlightLock($lockKey);
        }
    }

    private function checkCacheAndAcquireLock(
        string $cacheKey,
        string $lockKey,
        string $payloadHash
    ): ?ResponseInterface {
        return $this->withKeyLock($cacheKey, function () use ($cacheKey, $lockKey, $payloadHash): ?ResponseInterface {
            try {
                /**
                 * @var array{
                 *     status: int,
                 *     headers?: array<string, list<string>>,
                 *     body: string,
                 *     payload_hash?: string
                 * }|null $cached
                 */
                $cached = $this->cache?->get($cacheKey);
                if (is_array($cached) && isset($cached['status'], $cached['body'])) {
                    return $this->resolveCachedReply($cached, $payloadHash);
                }

                $inFlight = $this->cache?->get($lockKey);
                if ($inFlight !== null) {
                    return $this->jsonError(
                        $this->responseFactory,
                        'A request with this Idempotency-Key is already in progress.',
                        409,
                        ['code' => 'IDEMPOTENCY_REQUEST_IN_PROGRESS']
                    );
                }

                $this->cache?->set($lockKey, $payloadHash, self::INFLIGHT_LOCK_TTL_SECONDS);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }

            return null;
        });
    }

    /**
     * @param array{status: int, headers?: array<string, list<string>>, body: string, payload_hash?: string} $cached
     */
    private function resolveCachedReply(array $cached, string $payloadHash): ResponseInterface
    {
        if (isset($cached['payload_hash']) && !hash_equals($cached['payload_hash'], $payloadHash)) {
            return $this->jsonError(
                $this->responseFactory,
                'Idempotency-Key cannot be reused with a different request payload.',
                422
            );
        }

        return $this->restoreCachedResponse($cached);
    }

    private function releaseInFlightLock(string $lockKey): void
    {
        try {
            $this->cache?->delete($lockKey);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /** @param callable(): ?ResponseInterface $criticalSection */
    private function withKeyLock(string $key, callable $criticalSection): ?ResponseInterface
    {
        $lockDir = sys_get_temp_dir() . '/ammonly_idempotency_locks';
        if (!\App\Shared\Infrastructure\Filesystem\SafeDirectory::ensureIfWritable($lockDir, 0700)) {
            return $criticalSection();
        }
        $handle = fopen($lockDir . '/' . hash('sha256', $key) . '.lock', 'c');
        if ($handle === false) {
            return $criticalSection();
        }

        try {
            flock($handle, LOCK_EX);

            return $criticalSection();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function buildScopedCacheKey(ServerRequestInterface $request, string $idempotencyKey): string
    {
        $tier = $this->resolveGuestTier($request);
        $rawScope = $request->getAttribute('tier_id') ?? $request->getAttribute('actor_tier_id');
        $tierScope = ($rawScope !== null && is_scalar($rawScope)) ? (string) $rawScope : (string) $tier->tierId();

        $apiKey = $request->getAttribute('api_key');
        $actorId = (int) ($request->getAttribute('user_id') ?? 0);
        $authType = (string) ($request->getAttribute('auth_type') ?? 'anon');
        $guestAnchor = $actorId <= 0 ? $this->resolveGuestAnchor($request, $tier) : '';
        $actorScope = $apiKey instanceof ApiKey
            ? 'key:' . $apiKey->id . ':' . $actorId
            : $authType . ':' . $actorId . $guestAnchor;

        $normalizedPath = (string) ($request->getAttribute('tier_normalized_path') ?? $request->getUri()->getPath());

        return 'idempotency_' . hash(
            'sha256',
            implode('|', [$tierScope, $actorScope, strtoupper($request->getMethod()), $normalizedPath, $idempotencyKey])
        );
    }

    private function resolveGuestAnchor(ServerRequestInterface $request, AppTier $tier): string
    {
        $cookies = $request->getCookieParams();
        $cartToken = (string) ($cookies[AppTier::HOST_COOKIE_PREFIX . 'ammonly_cart_id']
            ?? $cookies['ammonly_cart_id']
            ?? '');
        $sessToken = $this->resolveGuestSessionToken($cookies, $tier);
        $parts = array_values(array_filter([$cartToken, $sessToken], static fn(string $v): bool => $v !== ''));

        return ':' . ClientIpResolver::fromEnvironment()->resolve($request) . ':' . implode(':', $parts);
    }

    private function resolveGuestTier(ServerRequestInterface $request): AppTier
    {
        $rawId = $request->getAttribute('tier_id') ?? $request->getAttribute('actor_tier_id');
        $byId = (is_numeric($rawId) && (int) $rawId > 0) ? AppTier::tryFromTierId((int) $rawId) : null;
        $rawTier = $request->getAttribute('tier');
        $byAttr = null;
        if ($rawTier instanceof AppTier) {
            $byAttr = $rawTier;
        } elseif (is_string($rawTier)) {
            $byAttr = AppTier::tryFrom($rawTier);
        }

        return $byId
            ?? $byAttr
            ?? AppTier::fromPath(
                (string) ($request->getAttribute('tier_normalized_path') ?? $request->getUri()->getPath())
            );
    }

    /** @param array<string, mixed> $cookies */
    private function resolveGuestSessionToken(array $cookies, AppTier $tier): string
    {
        $sessName = $tier->sessionCookieName();
        $direct = (string) ($cookies[AppTier::HOST_COOKIE_PREFIX . $sessName] ?? $cookies[$sessName] ?? '');
        if ($direct !== '') {
            return $direct;
        }
        foreach (AppTier::cases() as $candidate) {
            $candName = $candidate->sessionCookieName();
            $candVal = (string) ($cookies[AppTier::HOST_COOKIE_PREFIX . $candName] ?? $cookies[$candName] ?? '');
            if ($candVal !== '') {
                return $candVal;
            }
        }

        return '';
    }

    private function computePayloadHash(ServerRequestInterface $request): string
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed) || is_object($parsed)) {
            return hash('sha256', (string) json_encode($parsed));
        }

        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
            $raw = (string) $stream;
            $stream->rewind();

            return hash('sha256', $raw);
        }

        return hash('sha256', '');
    }

    /**
     * @param array{status: int, headers?: array<string, list<string>>, body: string} $cached
     */
    private function restoreCachedResponse(array $cached): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($cached['status'])
            ->withHeader('X-Idempotency-Replayed', 'true')
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE);

        if (isset($cached['headers']) && is_array($cached['headers'])) {
            foreach ($cached['headers'] as $headerName => $headerValues) {
                $lower = strtolower((string) $headerName);
                if (!in_array($lower, self::STRIPPED_HEADERS, true) && is_array($headerValues)) {
                    $response = $response->withHeader($headerName, $headerValues);
                }
            }
        }

        $response->getBody()->write($cached['body']);

        return $response;
    }

    private function storeResponse(string $cacheKey, string $payloadHash, ResponseInterface $response): void
    {
        $stream = $response->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = (string) $stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $safeHeaders = [];
        foreach ($response->getHeaders() as $name => $values) {
            if (!in_array(strtolower((string) $name), self::STRIPPED_HEADERS, true)) {
                $safeHeaders[$name] = $values;
            }
        }

        try {
            $this->cache?->set($cacheKey, [
                'status'       => $response->getStatusCode(),
                'headers'      => $safeHeaders,
                'body'         => $body,
                'payload_hash' => $payloadHash,
            ], $this->ttlSeconds);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
